<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PanelRefreshToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class PanelRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->freezeSecond();
        config(['session.driver' => 'database', 'session.lifetime' => 1440]);
        $this->withCredentials();
    }

    public static function roles(): array
    {
        return ['admin' => [true], 'owner' => [false]];
    }

    #[DataProvider('roles')]
    public function test_returning_to_a_protected_page_renews_the_login_for_another_thirty_days(bool $admin): void
    {
        $user = User::factory()->create(['is_admin' => $admin]);
        if (! $admin) {
            $user->mailbox()->create(['email' => $user->email]);
        }
        $login = $this->login($user);
        $this->travel(29)->days();
        $this->browser($login);
        $visit = $this->get($admin ? '/admin/archive' : '/admin')->assertOk()
            ->assertCookie(config('session.cookie'))->assertCookie('XSRF-TOKEN');
        $this->assertNotSame($login->getCookie(config('session.cookie'))->getValue(), $visit->getCookie(config('session.cookie'))->getValue());
        $this->assertNotSame($login->getCookie('XSRF-TOKEN')->getValue(), $visit->getCookie('XSRF-TOKEN')->getValue());
        $this->assertNotSame($this->refresh($login)->getName(), $this->refresh($visit)->getName());
        $this->assertSame(now()->addDays(30)->timestamp, $this->refresh($visit)->getExpiresTime());

        $this->browser($login);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
        $this->travel(29)->days();
        $this->browser($visit);
        $this->getJson('/admin/session')->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_a_visit_during_the_short_session_moves_the_server_and_browser_deadline(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $login = $this->login($user);
        $cookie = $this->refresh($login);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/admin', $cookie->getPath());
        $this->assertSame(now()->addDays(30)->timestamp, $cookie->getExpiresTime());

        $this->travel(12)->hours();
        $this->browser($login);
        $visit = $this->getJson('/admin/session')->assertJsonPath('user.id', $user->id);
        $this->assertSame(now()->addDays(30)->timestamp, $this->refresh($visit)->getExpiresTime());
        $this->travelTo(now()->addDays(30)->subSecond());
        $this->browser($visit);
        $this->getJson('/admin')->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_the_server_rejects_an_expired_cookie_even_if_the_browser_sends_it(): void
    {
        $login = $this->login(User::factory()->create(['is_admin' => true]));
        $cookie = $this->refresh($login);
        $this->travel(30)->days();
        $this->browser();
        $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
        $this->getJson('/admin/session')->assertOk()->assertJsonPath('user', null);
    }

    public function test_the_public_inbox_and_dashboard_polls_do_not_extend_a_panel_token(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $login = $this->login($user);
        $name = $this->refresh($login)->getName();
        $this->travel(1)->hour();
        foreach (['/api/email', '/admin/active-users', '/admin/errors', '/admin/session?folder=1'] as $path) {
            $this->browser($login);
            $this->getJson($path)->assertOk()->assertCookieMissing($name);
        }
        $this->browser($login);
        $this->getJson('/admin/archive', ['X-Mailmm-Action' => 'background'])->assertOk()->assertCookieMissing($name);
        $this->browser($login);
        $this->getJson('/admin/archive', ['X-Mailmm-Action' => 'navigate'])->assertOk()->assertCookie($name);
        $this->travel(2)->days();
        $this->browser($login);
        $this->getJson('/api/email')->assertOk()->assertHeaderMissing('X-Panel-Url');
    }

    public function test_an_inactive_mailbox_cannot_be_signed_back_in_by_a_token(): void
    {
        $user = User::factory()->create();
        $mailbox = $user->mailbox()->create(['email' => $user->email]);
        $login = $this->login($user);
        $this->refresh($login);
        $mailbox->update(['closed_at' => now()]);
        $this->travel(2)->days();
        $this->browser($login);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
    }

    public function test_logout_revokes_the_current_browser_even_after_a_refresh(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $first = $this->login($user);
        $second = $this->login($user);
        $this->travel(2)->days();
        $this->browser($first);
        $visit = $this->getJson('/admin/session')->assertJsonPath('user.id', $user->id);
        $visit->assertCookieExpired($this->refresh($first)->getName());

        $this->browser($visit);
        $this->app->instance('env', 'local');
        $this->postJson('/admin/logout', headers: ['X-XSRF-TOKEN' => $this->unencryptedCookies['XSRF-TOKEN']])
            ->assertOk()->assertCookieExpired($this->refresh($visit)->getName());
        $this->travel(2)->days();
        $this->browser($visit);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
        $this->browser($second);
        $this->getJson('/admin/session')->assertJsonPath('user.id', $user->id);
    }

    #[DataProvider('roles')]
    public function test_password_change_keeps_refresh_only_for_the_current_device(bool $admin): void
    {
        $user = User::factory()->create(['is_admin' => $admin]);
        if (! $admin) {
            $user->mailbox()->create(['email' => $user->email]);
        }
        $first = $this->login($user);
        $second = $this->login($user);
        $this->browser($second);
        $changed = $this->putJson($admin ? '/admin/settings/password' : '/admin/account/password', [
            'current_password' => 'password',
            'password' => 'a-new-password',
            'password_confirmation' => 'a-new-password',
        ])->assertOk()->assertCookieExpired($this->refresh($second)->getName());
        $this->assertDatabaseCount('panel_refresh_tokens', 1);
        $this->travel(2)->days();
        foreach ([$first, $second] as $previous) {
            $this->browser($previous);
            $this->getJson('/admin/session')->assertJsonPath('user', null);
        }
        $this->browser($changed);
        $this->getJson('/admin/session')->assertJsonPath('user.id', $user->id);
    }

    public function test_admin_reset_revokes_the_owners_saved_login(): void
    {
        $owner = User::factory()->create();
        $mailbox = $owner->mailbox()->create(['email' => $owner->email]);
        $previous = $this->login($owner);
        $admin = $this->login(User::factory()->create(['is_admin' => true]));
        $this->browser($admin);
        $this->postJson("/admin/mailboxes/{$mailbox->id}/password", ['return_credentials' => '1'])->assertOk();
        $this->assertDatabaseMissing('panel_refresh_tokens', ['user_id' => $owner->id]);
        $this->travel(2)->days();
        $this->browser($previous);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
    }

    public function test_a_same_origin_logout_in_an_idle_tab_does_not_silently_sign_back_in(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $login = $this->login($user);
        $this->travel(2)->days();
        $this->app->instance('env', 'local');
        $this->browser($login);
        $this->postJson('/admin/logout')->assertStatus(419);
        $this->browser($login);
        $this->postJson('/admin/logout', headers: ['Sec-Fetch-Site' => 'same-origin', 'X-Panel-User' => $user->id])
            ->assertOk()->assertCookieExpired($this->refresh($login)->getName());
        $this->browser($login);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
    }

    public function test_polling_cannot_keep_the_short_session_authenticated_past_the_panel_deadline(): void
    {
        $login = $this->login(User::factory()->create(['is_admin' => true]));
        $responses = [$login];
        for ($i = 1; $i < 45; $i++) {
            $this->travel(16)->hours();
            $this->browser(...$responses);
            $responses[] = $this->getJson('/admin/active-users')->assertOk();
        }
        $this->travel(16)->hours();
        $this->browser(...$responses);
        $this->getJson('/admin/session')->assertOk()->assertJsonPath('user', null);
    }

    public function test_an_unauthenticated_write_cannot_discard_a_valid_refresh_cookie(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $login = $this->login($user);
        $this->travel(2)->days();
        $this->browser($login);
        $write = $this->patchJson('/admin/settings/issuance', ['guest_issuance_enabled' => false])
            ->assertUnauthorized()->assertCookieMissing($this->refresh($login)->getName());
        $this->browser($login, $write);
        $this->getJson('/admin/session')->assertJsonPath('user.id', $user->id);
    }

    public function test_an_explicit_new_login_replaces_a_previous_saved_account_in_the_same_browser(): void
    {
        $first = $this->login(User::factory()->create(['is_admin' => true]));
        $second = User::factory()->create(['is_admin' => true]);
        $this->travel(2)->days();
        $this->browser($first);
        $current = $this->postJson('/admin/login', ['email' => $second->email, 'password' => 'password'])
            ->assertOk()->assertCookieExpired($this->refresh($first)->getName());
        $this->browser($first);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
        $this->travel(2)->days();
        $this->browser($first, $current);
        $this->getJson('/admin/session')->assertJsonPath('user.id', $second->id);
    }

    public function test_a_delayed_restore_cannot_replace_a_later_explicit_login(): void
    {
        $first = $this->login(User::factory()->create(['is_admin' => true]));
        $second = User::factory()->create(['is_admin' => true]);
        $this->travel(2)->days();
        $this->browser($first);
        $delayed = $this->getJson('/admin/session')->assertOk();
        $this->browser($first);
        $current = $this->postJson('/admin/login', ['email' => $second->email, 'password' => 'password'])->assertOk();
        $this->browser($first, $current, $delayed);
        $checked = $this->getJson('/admin/session')->assertJsonPath('user.id', $second->id);
        $this->travel(2)->days();
        $this->browser($first, $current, $delayed, $checked);
        $this->getJson('/admin/session')->assertJsonPath('user.id', $second->id);
    }

    public function test_logout_while_a_restore_is_in_flight_also_revokes_the_rotated_token(): void
    {
        $user = User::factory()->create(['is_admin' => true]);
        $login = $this->login($user);
        $this->travel(2)->days();
        $this->browser($login);
        $delayed = $this->getJson('/admin/session')->assertJsonPath('user.id', $user->id);
        $this->app->instance('env', 'local');
        $this->browser($login);
        $this->postJson('/admin/logout')->assertStatus(419);
        $this->assertDatabaseCount('panel_refresh_tokens', 1);
        $this->browser($login);
        $logout = $this->postJson('/admin/logout', headers: ['Sec-Fetch-Site' => 'same-origin', 'X-Panel-User' => $user->id])
            ->assertUnauthorized();
        $this->browser($login, $logout, $delayed);
        $this->getJson('/admin/session')->assertJsonPath('user', null);
    }

    public function test_cleanup_removes_only_expired_logins(): void
    {
        $old = User::factory()->create(['is_admin' => true]);
        $this->login($old);
        $this->travel(1)->day();
        $current = User::factory()->create(['is_admin' => true]);
        $this->login($current);
        $this->travel(29)->days();
        PanelRefreshToken::prune();
        $this->assertDatabaseMissing('panel_refresh_tokens', ['user_id' => $old->id]);
        $this->assertDatabaseHas('panel_refresh_tokens', ['user_id' => $current->id]);
    }

    private function login(User $user): TestResponse
    {
        $this->browser();

        return $this->postJson('/admin/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
    }

    private function refresh(TestResponse $response): Cookie
    {
        $cookies = array_filter($response->headers->getCookies(), fn (Cookie $cookie) => $cookie->getValue() !== null
            && str_starts_with($cookie->getName(), config('session.cookie').'_refresh_') && $cookie->getExpiresTime() > 1);
        $this->assertCount(1, $cookies);

        return reset($cookies);
    }

    private function browser(TestResponse ...$responses): void
    {
        Auth::forgetGuards();
        $this->flushSession();
        $this->unencryptedCookies = [];
        foreach ($responses as $response) {
            foreach ($response->headers->getCookies() as $cookie) {
                if ($cookie->getExpiresTime() > now()->timestamp) {
                    $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
                } else {
                    unset($this->unencryptedCookies[$cookie->getName()]);
                }
            }
        }
    }
}
