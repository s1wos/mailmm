<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class PanelRefreshToken
{
    private const SESSION_KEY = 'panel_refresh_hash';

    private const LIFETIME_DAYS = 30;

    public static function issue(Request $request): Cookie
    {
        $user = $request->user();
        $secret = bin2hex(random_bytes(32));
        $hash = hash('sha256', $secret);
        $expires = now()->addDays(self::LIFETIME_DAYS);
        $id = DB::table('panel_refresh_tokens')->insertGetId([
            'token_hash' => $hash,
            'user_id' => $user->id,
            'password_fingerprint' => Auth::guard()->hashPasswordForCookie($user->getAuthPassword()),
            'expires_at' => $expires,
        ]);
        $request->session()->put(self::SESSION_KEY, $hash);

        return self::cookie($hash, $id.'|'.$secret, $expires->timestamp);
    }

    public static function validateSession(Request $request): void
    {
        // Ordinary session activity (including dashboard polls) can outlive a saved login.
        $hash = $request->session()->get(self::SESSION_KEY);
        if ($hash && ! DB::table('panel_refresh_tokens')->where('token_hash', $hash)->where('expires_at', '>', now())->exists()) {
            self::endSession($request);
        }
    }

    public static function endSession(Request $request, bool $logout = false): void
    {
        $guestMailbox = $request->session()->only(['email_id', 'guest_mailbox_key']);
        MailboxSocketGrant::revokeSession($request);
        if ($logout) {
            self::revoke($request);
            Auth::logout();
        } else {
            Auth::logoutCurrentDevice();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put($guestMailbox);
    }

    public static function restore(Request $request): ?Cookie
    {
        $hashes = array_keys(self::tokens($request));
        if (! $hashes) {
            return null;
        }

        return DB::transaction(function () use ($request, $hashes) {
            $token = DB::table('panel_refresh_tokens')->whereIn('token_hash', $hashes)
                ->where('expires_at', '>', now())->orderByDesc('id')->first();
            if (! $token) {
                return null;
            }
            $user = User::lockForUpdate()->find($token->user_id);
            if (! $user || ! hash_equals($token->password_fingerprint, Auth::guard()->hashPasswordForCookie($user->getAuthPassword()))
                || ! $user->canAccessPanel()) {
                return null;
            }

            // Keep the login id stable so a concurrent logout can revoke the rotated secret too.
            $secret = bin2hex(random_bytes(32));
            $hash = hash('sha256', $secret);
            $expires = now()->addDays(self::LIFETIME_DAYS);
            $rotated = DB::table('panel_refresh_tokens')->where('token_hash', $token->token_hash)
                ->where('expires_at', '>', now())->update(['token_hash' => $hash, 'expires_at' => $expires]);
            if (! $rotated) {
                return null;
            }
            MailboxSocketGrant::revokeSession($request);
            Auth::login($user);
            $request->session()->put(self::SESSION_KEY, $hash);

            return self::cookie($hash, $token->id.'|'.$secret, $expires->timestamp);
        });
    }

    public static function renew(Request $request): ?Cookie
    {
        $hash = $request->session()->get(self::SESSION_KEY);
        $value = self::tokens($request)[$hash] ?? null;
        if (! $value) {
            return null;
        }
        $expires = now()->addDays(self::LIFETIME_DAYS);
        $updated = DB::table('panel_refresh_tokens')->where('token_hash', $hash)->where('user_id', $request->user()->id)
            ->where('expires_at', '>', now())->update(['expires_at' => $expires]);

        return $updated ? self::cookie($hash, $value, $expires->timestamp) : null;
    }

    public static function revoke(Request $request): void
    {
        $ids = array_map(static fn (string $value) => (int) explode('|', $value, 2)[0], self::tokens($request));
        $hash = $request->session()->pull(self::SESSION_KEY);
        if ($ids || $hash) {
            DB::table('panel_refresh_tokens')->whereIn('id', $ids)->orWhere('token_hash', $hash)->delete();
        }
    }

    public static function revokeAll(User $user): void
    {
        DB::table('panel_refresh_tokens')->where('user_id', $user->id)->delete();
    }

    public static function expireOldCookies(Request $request, Response $response): void
    {
        $current = $request->session()->get(self::SESSION_KEY);
        foreach (array_keys(self::tokens($request)) as $hash) {
            if ($hash !== $current) {
                $response->headers->setCookie(self::cookie($hash, null, 1));
            }
        }
    }

    public static function prune(): void
    {
        DB::table('panel_refresh_tokens')->where('expires_at', '<=', now())->delete();
    }

    /** @return array<string, string> Secret hash to authenticated cookie value (login id and secret). */
    private static function tokens(Request $request): array
    {
        $tokens = [];
        foreach ($request->cookies as $name => $value) {
            if (str_starts_with($name, self::prefix()) && is_string($value) && preg_match('/\A\d+\|([a-f0-9]{64})\z/', $value, $parts)) {
                $tokens[hash('sha256', $parts[1])] = $value;
            }
        }

        return $tokens;
    }

    private static function prefix(): string
    {
        return config('session.cookie').'_refresh_';
    }

    private static function cookie(string $hash, ?string $value, int $expires): Cookie
    {
        // A delayed renewal must never overwrite the cookie for a subsequent login.
        return new Cookie(self::prefix().substr($hash, 0, 16), $value, $expires, '/admin',
            config('session.domain'), config('session.secure'), true, false, config('session.same_site'), config('session.partitioned'));
    }
}
