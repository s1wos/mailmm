<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PruneMailboxQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_expired_content_and_log_positions_are_removed_from_the_content_store_when_the_limiter_is_separate(): void
    {
        config(['cache.default' => 'database', 'cache.limiter' => 'array']);
        $cache = Cache::store('database');
        $prefixes = ['mail-preview:', 'panel-archive:summary:', 'panel-archive:snapshot:', 'admin-error-log-position:'];
        foreach ($prefixes as $prefix) {
            $cache->put($prefix.'expired', 'remove', 1);
            $cache->put($prefix.'active', 'keep', 60);
        }
        $cache->put('other:expired', 'keep', 1);
        $this->travel(2)->seconds();
        $this->artisan('mail:prune-quota')->assertSuccessful();
        foreach ($prefixes as $prefix) {
            $this->assertDatabaseMissing('cache', ['key' => $cache->getStore()->getPrefix().$prefix.'expired']);
            self::assertSame('keep', $cache->get($prefix.'active'));
        }
        $this->assertDatabaseHas('cache', ['key' => $cache->getStore()->getPrefix().'other:expired']);
    }

    public function test_cleanup_removes_only_expired_mailbox_and_login_counters_and_timers(): void
    {
        config(['cache.limiter' => 'database', 'cache.prefix' => 'mail_mm!%:']);
        $id = $this->getJson('/api/email')->assertOk()->json('data.id');
        $this->deleteJson('/api/email', headers: ['X-Expected-Mailbox-Id' => $id])->assertNoContent();
        $this->getJson('/api/email/options')->assertOk();
        $this->postJson('/admin/login')->assertUnprocessable();
        $owner = User::factory()->create();
        $owner->mailbox()->create(['email' => $owner->email]);
        $this->actingAs($owner)->putJson('/admin/account/password')->assertUnprocessable();
        $cache = Cache::store('database');
        $cache->put('unrelated', 'untouched', 60);
        $this->travel(1)->hour();
        $prefixes = ['guest-mailbox-issue:', 'mailbox-close:', 'panel-login:', 'mailbox-action:', 'mailbox-password:'];
        foreach ($prefixes as $prefix) {
            $cache->put($prefix.'active', 3, 60);
        }
        $foreign = 'mailXmm!%:guest-mailbox-issue:outside';
        DB::table('cache')->insert(['key' => $foreign, 'value' => '1', 'expiration' => now()->timestamp - 1]);

        $this->assertDatabaseCount('cache', 16);
        $this->artisan('mail:prune-quota')->assertSuccessful();
        $this->assertDatabaseCount('cache', 7);
        foreach ($prefixes as $prefix) {
            $this->assertSame(3, $cache->get($prefix.'active'));
        }
        $this->assertDatabaseHas('cache', ['key' => 'mail_mm!%:unrelated']);
        $this->assertDatabaseHas('cache', ['key' => $foreign]);
        $this->artisan('mail:prune-quota')->assertSuccessful();
    }
}
