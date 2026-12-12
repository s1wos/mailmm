<?php

use App\Http\Controllers\ForwardingController;
use App\Http\Controllers\PanelController;
use App\Http\Controllers\PanelDomainController;
use App\Http\Controllers\PanelDomainMxController;
use App\Http\Controllers\PanelErrorLogController;
use App\Http\Controllers\PanelLoginController;
use App\Http\Controllers\PanelSettingsController;
use App\Http\Middleware\EnsurePanelUser;
use App\Http\Middleware\LimitRepeatedAction;
use App\Http\Middleware\RedirectAuthenticatedPanelUser;
use App\Http\Middleware\RefreshPanelSession;
use App\Http\Middleware\ThrottleOrdinaryUser;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

foreach (config('public_pages.ru') as $key => $page) {
    Route::view($page['path'], 'app', ['pageKey' => $key])->middleware('cache.headers:private;no_store');
}

Route::get('/robots.txt', static function () {
    $sitemap = rtrim(config('app.url'), '/').'/sitemap.xml';

    return response("User-agent: *\nDisallow:\nSitemap: {$sitemap}\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->withoutMiddleware('web');

Route::get('/sitemap.xml', static function () {
    return response()->view('sitemap', ['siteUrl' => rtrim(config('app.url'), '/')], 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
})->withoutMiddleware('web');

Route::prefix('api')->middleware('cache.headers:private;no_store')->group(__DIR__.'/api.php');
Route::prefix('admin')->middleware(RefreshPanelSession::class)->group(function () {
    Route::get('/session', [PanelLoginController::class, 'session']);
    Route::get('/login', [PanelLoginController::class, 'show'])->middleware(RedirectAuthenticatedPanelUser::class)->name('login');
    Route::post('/login', [PanelLoginController::class, 'login'])
        ->middleware([
            ThrottleOrdinaryUser::with(5, 1, ThrottleOrdinaryUser::PREFIXES['login']),
            LimitRepeatedAction::class.':login',
            RedirectAuthenticatedPanelUser::class,
        ]);

    Route::middleware(['auth', EnsurePanelUser::class])->group(function () {
        Route::post('/logout', [PanelLoginController::class, 'logout'])->middleware(LimitRepeatedAction::class.':logout')->name('panel.logout');
        Route::put('/account/password', [PanelSettingsController::class, 'mailboxPassword'])
            ->middleware([ThrottleOrdinaryUser::with(5, 1, ThrottleOrdinaryUser::PREFIXES['password']), 'can:change-mailbox-password'])
            ->name('panel.account.password');
        Route::get('/', [PanelController::class, 'index'])->middleware(LimitRepeatedAction::class.':panel')->name('panel.index');
        Route::get('/messages/{message}', [PanelController::class, 'show'])->whereNumber('message')->middleware(LimitRepeatedAction::class.':panel')->name('panel.message');
        Route::get('/messages/{message}/attachments/{index}', [PanelController::class, 'attachment'])
            ->whereNumber(['message', 'index'])->name('panel.attachment');
        Route::post('/messages/{message}/forwards', [ForwardingController::class, 'send'])->whereNumber('message');
        Route::get('/messages/{message}/forwards', [ForwardingController::class, 'statuses'])->whereNumber('message');
        Route::get('/messages/{message}/forwards/{forward}', [ForwardingController::class, 'status'])
            ->whereNumber('message')->whereUuid('forward');
        Route::prefix('account/forwarding')->middleware('can:change-mailbox-password')->group(function () {
            Route::put('/', [ForwardingController::class, 'register'])
                ->middleware(ThrottleOrdinaryUser::with(5, 1, ThrottleOrdinaryUser::PREFIXES['forwarding-password']));
            Route::post('/verify', [ForwardingController::class, 'verify']);
            Route::post('/resend', [ForwardingController::class, 'resend']);
            Route::delete('/', [ForwardingController::class, 'disable']);
        });

        Route::middleware('can:administer-mail')->group(function () {
            Route::get('/active-users', [PanelController::class, 'activeUsers'])->name('panel.active-users');
            Route::get('/errors', PanelErrorLogController::class)->name('panel.errors');
            Route::get('/archive', [PanelController::class, 'archive'])->name('panel.archive');
            Route::get('/temporary-mailboxes', [PanelController::class, 'temporaryMailboxes'])->name('panel.temporary-mailboxes');
            Route::get('/mailboxes', [PanelController::class, 'mailboxes'])->name('panel.mailboxes');
            Route::post('/mailboxes', [PanelController::class, 'createMailbox'])->name('panel.mailboxes.create');
            Route::post('/mailboxes/{mailbox}/password', [PanelController::class, 'resetMailboxPassword'])
                ->whereNumber('mailbox')->name('panel.mailboxes.password');
            Route::get('/settings', [PanelSettingsController::class, 'show'])->name('panel.settings');
            Route::post('/settings/domains', [PanelDomainController::class, 'store'])->name('panel.domains.store');
            Route::post('/settings/domains/{domain}/mx', PanelDomainMxController::class)
                ->whereNumber('domain')->middleware('throttle:6,1,domain-mx:')->name('panel.domains.mx');
            Route::patch('/settings/domains/{domain}', [PanelDomainController::class, 'update'])
                ->whereNumber('domain')->name('panel.domains.update');
            Route::post('/settings/domains/{domain}/checks', [PanelDomainController::class, 'check'])
                ->whereNumber('domain')->middleware(ThrottleRequests::with(10, 1, 'domain-check:'))->name('panel.domains.check');
            Route::patch('/settings/issuance', [PanelSettingsController::class, 'issuance'])->name('panel.settings.issuance');
            Route::put('/settings/password', [PanelSettingsController::class, 'password'])->name('panel.settings.password');
        });
    });
});
