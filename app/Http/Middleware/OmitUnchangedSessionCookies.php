<?php

namespace App\Http\Middleware;

use App\Services\GuestMailboxCookie;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class OmitUnchangedSessionCookies
{
    public function handle(Request $request, Closure $next): Response
    {
        self::restore($request, config('session.cookie'));
        self::restore($request, 'XSRF-TOKEN');
        $response = $next($request);
        GuestMailboxCookie::renew($request, $response);
        if (! $request->hasSession()) {
            return $response;
        }

        $names = [$request->session()->getName(), 'XSRF-TOKEN'];
        $panel = $request->user() !== null || $request->routeIs('panel.logout');
        $lifetime = (int) config('session.lifetime') * 60;
        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();
            if (! in_array($name, $names, true) || $cookie->getValue() === null) {
                continue;
            }
            $same = $response instanceof JsonResponse && $cookie->getValue() === $request->cookie($name);
            if ($same) {
                $response->headers->removeCookie($name, $cookie->getPath(), $cookie->getDomain());
            }
            if (! $panel || $lifetime <= 0 || $cookie->getExpiresTime() <= 0) {
                continue;
            }
            // At most two renewal names are live. The session handler enforces the actual idle timeout.
            $expires = (intdiv($cookie->getExpiresTime() - 1, $lifetime) + 1) * $lifetime;
            if (! $same) {
                // A new login or logout takes precedence until all older renewals have expired.
                $response->headers->setCookie($cookie->withExpires($expires));
            } else {
                $renewal = $name.'_active_'.$expires;
                if ($request->cookie($renewal) !== $cookie->getValue()) {
                    $response->headers->setCookie(new Cookie($renewal, $cookie->getValue(), $expires, $cookie->getPath(),
                        $cookie->getDomain(), $cookie->isSecure(), $cookie->isHttpOnly(), $cookie->isRaw(),
                        $cookie->getSameSite(), $cookie->isPartitioned()));
                }
            }
        }

        return $response;
    }

    public static function restore(Request $request, string $name): void
    {
        if ($request->cookie($name) !== null) {
            return;
        }
        $prefix = $name.'_active_';
        $latest = now()->timestamp;
        foreach ($request->cookies as $key => $value) {
            if (is_string($value) && str_starts_with($key, $prefix)) {
                $expiry = substr($key, strlen($prefix));
                if (ctype_digit($expiry) && (int) $expiry > $latest) {
                    $latest = (int) $expiry;
                    $request->cookies->set($name, $value);
                }
            }
        }
    }
}
