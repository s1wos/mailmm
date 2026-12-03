<?php

namespace Tests\Feature;

use App\Events\MailboxFolderChanged;
use App\Events\NewMessageReceived;
use App\Models\Email;
use App\Models\MailboxForwardingRule;
use App\Models\Message;
use App\Models\User;
use App\Services\RemoteMailImage;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MailboxTrashTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $owner = User::factory()->create();
        $owner->mailbox()->create(['email' => $owner->email]);

        return $owner;
    }

    private function letter(Email $box, array $fields = []): Message
    {
        return $box->messages()->create($fields + ['recipient' => $box->email,
            'from' => 'sender@example.test', 'received_at' => now()]);
    }

    private function useSession(string $id): void
    {
        Auth::forgetGuards();
        app('session')->driver()->flush();
        $this->withCredentials()->withCookie(config('session.cookie'), $id);
    }

    private function login(User $owner): string
    {
        $this->useSession(Str::random(40));

        return $this->postJson('/admin/login', ['email' => $owner->email, 'password' => 'password'])
            ->assertOk()->getCookie(config('session.cookie'))->getValue();
    }

    public function test_two_owner_sessions_move_and_restore_the_same_content_across_both_surfaces(): void
    {
        $this->freezeTime();
        ParallelTesting::resolveTokenUsing(fn () => 'trash_'.getmypid());
        Storage::fake('local')->put('letters/report', $bytes = "original\0bytes\xff");
        config(['cache.stores.file' => ['driver' => 'array'], 'forwarding.auto_enabled' => true,
            'forwarding.auto_enabled_at' => now()->subDay()->toISOString()]);
        $owner = $this->owner();
        $box = $owner->mailbox;
        MailboxForwardingRule::create(['email_id' => $box->id, 'status' => 'active', 'version' => 1,
            'destination' => 'reader@example.test', 'activated_at' => now()->subDay()]);
        // Keep a tie in received_at across pages to exercise the ID tie breaker.
        foreach (range(1, 34) as $n) {
            $this->letter($box, ['subject' => "Letter $n"]);
        }
        $message = $this->letter($box, ['subject' => 'Report', 'body_html' => '<img src="https://example.test/p.gif">',
            'attachments' => [['path' => 'letters/report', 'filename' => 'report.bin', 'size' => strlen($bytes), 'mime' => 'application/octet-stream']]]);
        $id = $message->id;
        $path = "/api/messages/$id/trash";
        $main = $this->login($owner);
        $this->travel(2)->seconds();
        $panel = $this->login($owner);
        $this->assertNotSame($main, $panel);
        $this->useSession($main);
        $page = $this->getJson('/api/messages')->assertOk()->assertJsonCount(30, 'data')
            ->assertJsonPath('data.0.id', $id);
        $originalPage = $page->json('data');
        $cursor = $page->json('meta.next_cursor');
        $this->getJson('/api/messages?cursor='.$cursor)->assertOk()->assertJsonCount(5, 'data');
        $detail = $this->getJson("/api/messages/$id")->assertOk()->assertJsonPath('data.can_manage_trash', true);
        $received = $detail->json('data.received_at');
        $revision = $detail->json('data.reset_revision');
        $this->assertSame($page->json('meta.reset_revision'), $revision);

        Event::fake([MailboxFolderChanged::class, NewMessageReceived::class]);
        $moved = $this->putJson($path, ['expected_reset_revision' => $revision])->assertOk()
            ->assertJsonPath('folder', 'trash')->assertJsonPath('message_id', $id)->json('reset_revision');
        $this->useSession($panel);
        $this->getJson('/admin/session?folder=1')->assertOk()->assertJsonPath('user.id', $owner->id)
            ->assertJsonPath('mailbox_id', $box->id)->assertJsonPath('reset_revision', $moved)
            ->assertJsonMissingPath('messages')->assertJsonMissingPath('letter');
        $this->getJson('/admin')->assertOk()->assertJsonPath('messages.total', 34)->assertJsonPath('reset_revision', $moved);
        $this->getJson('/admin?folder=trash')->assertOk()->assertJsonPath('messages.total', 1)
            ->assertJsonPath('messages.data.0.id', $id)->assertJsonPath('can_manage_trash', true);
        $trash = $this->getJson("/admin/messages/$id?folder=trash")->assertOk()
            ->assertJsonPath('folder', 'trash')->assertJsonPath('reset_revision', $moved)->assertJsonPath('backUrl', '/admin?folder=trash');
        $this->get($trash->json('letter.attachments.0.url'))->assertDownload('report.bin')->assertStreamedContent($bytes);
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
        $this->mock(RemoteMailImage::class)->shouldReceive('fetch')->once()->with('https://example.test/p.gif')
            ->andReturn(['mime' => 'image/gif', 'bytes' => $gif]);
        $image = HTMLDocument::createFromString('<!doctype html>'.$trash->json('letter.html_preview'))->querySelector('img')->getAttribute('src');
        $this->get($image)->assertOk()->assertContent($gif);

        $this->actingAs(User::factory()->create(['is_admin' => true]))->getJson('/admin/archive')->assertOk()
            ->assertJsonPath('messages.total', 35)->assertJsonPath('messages.data.0.id', $id);
        $this->useSession($panel);
        $restored = $this->deleteJson($path, ['expected_reset_revision' => $moved])->assertOk()
            ->assertJsonPath('folder', 'inbox')->json('reset_revision');
        $this->useSession($main);
        $this->travel(2)->seconds();
        $this->assertSame($originalPage, $this->getJson('/api/messages')->assertOk()
            ->assertJsonPath('meta.reset_revision', $restored)->json('data'));
        $this->getJson("/api/messages/$id")->assertOk()->assertJsonPath('data.received_at', $received);
        $this->get("/api/messages/$id/attachments/0")->assertDownload('report.bin')->assertStreamedContent($bytes);
        $this->get($image)->assertOk()->assertContent($gif);
        Event::assertDispatchedTimes(MailboxFolderChanged::class, 2);
        Event::assertNotDispatched(NewMessageReceived::class);
        $this->assertDatabaseEmpty('mail_forwards');
    }

    public function test_panel_inbox_and_session_report_publications_even_when_no_folder_move_occurred(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner)->getJson('/admin')->assertOk()
            ->assertJsonPath('revision', 0)->assertJsonPath('reset_revision', 0);
        $this->letter($owner->mailbox);
        foreach (['/admin/session?folder=1', '/admin'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonPath('mailbox_id', $owner->mailbox->id)
                ->assertJsonPath('revision', 1)->assertJsonPath('reset_revision', 0);
        }
    }

    public function test_replays_preserve_timestamp_and_stale_opposite_requests_cannot_change_state(): void
    {
        $owner = $this->owner();
        $message = $this->letter($owner->mailbox);
        $path = "/api/messages/$message->id/trash";
        $state = DB::table('mailbox_inbox_states')->where('email_id', $message->email_id);
        $state->delete();
        $this->actingAs($owner);
        Event::fake([MailboxFolderChanged::class]);
        $this->putJson($path)->assertUnprocessable()->assertJsonValidationErrors('expected_reset_revision');
        $first = ['expected_reset_revision' => 0];
        $moved = $this->putJson($path, $first)->assertOk()->json('reset_revision');
        $this->assertGreaterThan(0, $moved);
        $this->assertEquals($moved, $state->value('revision'));
        $mark = DB::table('mailbox_message_trash')->sole();
        $this->travel(2)->seconds();
        $this->putJson($path, $first)->assertOk()->assertJsonPath('reset_revision', $moved);
        $this->assertEquals($mark, DB::table('mailbox_message_trash')->sole());
        $this->deleteJson($path, $first)->assertConflict()->assertJsonPath('reset_revision', $moved);
        $restored = $this->deleteJson($path, ['expected_reset_revision' => $moved])->assertOk()->json('reset_revision');
        $this->assertSame($moved + 1, $restored);
        $this->deleteJson($path, $first)->assertOk()->assertJsonPath('reset_revision', $restored);
        $this->putJson($path, $first)->assertConflict()->assertJsonPath('folder', 'inbox');
        $this->assertEquals($restored, $state->value('revision'));
        Event::assertDispatchedTimes(MailboxFolderChanged::class, 2);
        $this->assertDatabaseEmpty('mailbox_message_trash');
    }

    public function test_only_the_current_active_owner_can_change_retained_published_mail(): void
    {
        $owner = $this->owner();
        $message = $this->letter($owner->mailbox);
        $path = "/api/messages/$message->id/trash";
        $expected = ['expected_reset_revision' => 0];
        $other = $this->owner();
        $guest = Email::create(['email' => 'guest@example.test', 'expires_at' => now()->addDay()]);
        $temporary = $this->letter($guest);
        $this->withSession(['email_id' => $guest->id])->putJson("/api/messages/$temporary->id/trash", $expected)->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        foreach (['PUT', 'DELETE'] as $method) {
            $this->actingAs($admin)->json($method, $path, $expected)->assertForbidden();
            $this->actingAs($other)->json($method, $path, $expected)->assertNotFound();
        }
        $this->actingAs($owner);
        foreach ([['is_pending' => true], ['received_at' => now()->subDays(Message::RETENTION_DAYS)]] as $fields) {
            $unavailable = $this->letter($owner->mailbox, $fields);
            $this->putJson("/api/messages/$unavailable->id/trash", $expected)->assertNotFound();
        }
        $revision = $this->putJson($path, $expected)->assertOk()->json('reset_revision');
        $owner->mailbox->update(['closed_at' => now()]);
        $this->deleteJson($path, ['expected_reset_revision' => $revision])->assertNotFound();
        $this->assertDatabaseHas('mailbox_message_trash', ['owner_user_id' => $owner->id, 'message_id' => $message->id]);
    }

    public function test_expired_trash_cannot_be_read_or_restored_and_pruning_removes_its_mark(): void
    {
        $this->freezeTime();
        $owner = $this->owner();
        $message = $this->letter($owner->mailbox);
        $path = "/api/messages/$message->id";
        $this->actingAs($owner);
        $revision = $this->putJson($path.'/trash', ['expected_reset_revision' => 0])->assertOk()->json('reset_revision');
        $this->travel(Message::RETENTION_DAYS)->days();
        $this->getJson($path)->assertNotFound();
        $this->getJson('/admin?folder=trash')->assertOk()->assertJsonPath('messages.total', 0);
        $this->deleteJson($path.'/trash', ['expected_reset_revision' => $revision])->assertNotFound();
        $this->artisan('mail:prune')->assertSuccessful();
        $this->assertDatabaseMissing('messages', ['id' => $message->id]);
        $this->assertDatabaseEmpty('mailbox_message_trash');
    }

    public function test_migrating_existing_messages_keeps_the_count_and_receive_order(): void
    {
        $migration = require collect(glob(database_path('migrations/*mailbox_message_trash*.php')))->sole();
        $migration->down();
        $this->freezeTime();
        $owner = $this->owner();
        $first = $this->letter($owner->mailbox);
        $second = $this->letter($owner->mailbox);
        $old = $this->letter($owner->mailbox, ['received_at' => now()->subDay()]);
        $migration->up();
        $this->assertDatabaseEmpty('mailbox_message_trash');
        $expected = [$second->id, $first->id, $old->id];
        $this->actingAs($owner);
        $this->assertSame($expected, $this->getJson('/admin')->assertOk()->assertJsonPath('messages.total', 3)->json('messages.data.*.id'));
        $this->assertSame($expected, $this->getJson('/api/messages')->assertOk()->json('data.*.id'));
        $this->getJson('/admin?folder=trash')->assertOk()->assertJsonPath('messages.total', 0);
    }

    public function test_old_http_delta_and_page_continuations_require_a_fresh_snapshot_after_a_move(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $box = $owner->mailbox;
        $before = $this->getJson('/api/messages')->assertOk()->headers->get('X-Inbox-Snapshot');
        $oldest = $this->letter($box, ['received_at' => now()->subDay()]);
        foreach (range(1, 32) as $n) {
            $this->letter($box, ['subject' => "Message $n"]);
        }
        $delta = $this->getJson('/api/messages', ['X-Inbox-Since' => $before])->assertOk()->assertJsonPath('meta.delta', true);
        $through = $delta->headers->get('X-Inbox-Snapshot');
        $full = $this->getJson('/api/messages')->assertOk();
        $olderPage = '/api/messages?cursor='.$full->json('meta.next_cursor');
        $deltaPage = '/api/messages?cursor='.$delta->json('meta.next_cursor');
        $this->putJson("/api/messages/$oldest->id/trash", ['expected_reset_revision' => 0])->assertOk();
        $this->getJson($olderPage, ['X-Inbox-Until' => $through])->assertConflict()->assertJsonPath('code', 'inbox_reset_required');
        $this->getJson($deltaPage, ['X-Inbox-Since' => $before, 'X-Inbox-Until' => $through])
            ->assertConflict()->assertJsonPath('code', 'inbox_reset_required');
        $this->getJson($olderPage)->assertOk()->assertJsonCount(2, 'data')->assertJsonMissing(['id' => $oldest->id]);
        $fresh = $this->getJson('/api/messages')->assertOk();
        // Oldest visible timestamp, including its sub-second part, is the final snapshot component.
        $this->assertNotSame(explode('/', $through)[4], explode('/', $fresh->headers->get('X-Inbox-Snapshot'))[4]);
    }
}
