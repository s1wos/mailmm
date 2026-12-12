<?php

namespace App\Http\Middleware;

use App\Services\PanelRefreshToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RefreshPanelSession
{
    public function handle(Request $request, Closure $next): Response
    {
        PanelRefreshToken::validateSession($request);
        $visit = $this->isVisit($request);
        $restore = ($visit || $request->routeIs('panel.logout')) && ! $request->user();
        $cookie = $restore ? PanelRefreshToken::restore($request) : null;
        $response = $next($request);
        if ($request->routeIs('panel.logout') && $response->getStatusCode() === Response::HTTP_UNAUTHORIZED) {
            // A concurrent refresh may already have consumed this browser's secret.
            PanelRefreshToken::revoke($request);
        }
        if ($visit && ! $cookie && $request->user() && $response->isSuccessful()) {
            $cookie = PanelRefreshToken::renew($request);
        }
        if ($cookie && $request->user()) {
            $response->headers->setCookie($cookie);
        }
        if ($visit || $request->user() || $request->routeIs('panel.logout')) {
            PanelRefreshToken::expireOldCookies($request, $response);
        }

        return $response;
    }

    private function isVisit(Request $request): bool
    {
        if (! $request->isMethod('GET') || $request->prefetch() || $request->routeIs('panel.active-users')) {
            return false;
        }
        if (! $request->wantsJson() || $request->header('X-Mailmm-Action') === 'navigate') {
            return true;
        }

        return ! $request->routeIs('panel.errors') && ! $request->is('admin/messages/*/forwards')
            && ! ($request->is('admin/session') && $request->boolean('folder'))
            && $request->header('X-Mailmm-Action') !== 'background';
    }
}
