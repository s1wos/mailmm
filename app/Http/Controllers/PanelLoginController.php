<?php

namespace App\Http\Controllers;

use App\Http\Requests\PanelLoginRequest;
use App\Http\Responses\PanelResponse;
use App\Models\User;
use App\Services\MailboxSocketGrant;
use App\Services\PanelMessages;
use App\Services\PanelRefreshToken;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PanelLoginController extends Controller
{
    public function session(Request $request): JsonResponse
    {
        $folder = $request->boolean('folder') ? PanelMessages::folderState($request->user()) : [];

        return response()->json(['user' => PanelResponse::user($request)] + $folder);
    }

    public function show(Request $request): View|JsonResponse
    {
        return PanelResponse::screen($request, 'login');
    }

    public function login(PanelLoginRequest $request): JsonResponse|RedirectResponse
    {
        $index = route('panel.index', absolute: false);
        $credentials = $request->validated();
        $credentials['email'] = Str::lower($credentials['email']);
        if (! Auth::attemptWhen($credentials, function (User $user) use ($request) {
            if (! $user->canAccessPanel()) {
                return false;
            }
            PanelRefreshToken::revoke($request);
            MailboxSocketGrant::revokeSession($request);

            return true;
        })) {
            throw ValidationException::withMessages(['email' => 'Проверьте логин и пароль.']);
        }

        $intended = $request->session()->pull('url.intended', '');
        $path = Str::after($intended, $request->root());

        return PanelResponse::redirect($request, preg_match('~^/admin(?:/|\?|$)~', $path) ? $path : $index)
            ->withCookie(PanelRefreshToken::issue($request));
    }

    public function logout(Request $request): JsonResponse|RedirectResponse
    {
        PanelRefreshToken::endSession($request, logout: true);

        return PanelResponse::redirect($request, route('login', absolute: false));
    }
}
