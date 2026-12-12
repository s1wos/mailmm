<?php

namespace Tests\Feature;

use App\Models\Email;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MailSchemaUpgradeTest extends TestCase
{
    use DatabaseMigrations;

    protected function migrateFreshUsing(): array
    {
        return ['--realpath' => true, '--path' => array_merge(
            glob(database_path('migrations/0001_*.php')),
            glob(database_path('migrations/2025_*.php')),
        )];
    }

    public function test_a_mailbox_created_before_publication_tracking_receives_new_messages_in_deltas(): void
    {
        $this->artisan('migrate', ['--realpath' => true, '--path' => glob(database_path('migrations/2026_11_2[0-4]_*.php'))])
            ->assertSuccessful();
        $box = Email::create(['email' => 'reader@example.test', 'expires_at' => now()->addDay()]);
        $fields = ['recipient' => $box->email, 'from' => 'sender@example.test'];
        $older = $box->messages()->create($fields + ['received_at' => now()->subHour()]);

        $this->artisan('migrate')->assertSuccessful();
        $snapshot = $this->withSession(['email_id' => $box->id])->getJson('/api/email')->assertOk()
            ->assertHeader('X-Inbox-Snapshot')->headers->get('X-Inbox-Snapshot');
        $this->getJson('/api/messages')->assertOk()->assertJsonPath('data.0.id', $older->id);
        $new = $box->messages()->create($fields + ['received_at' => now()]);
        $second = $this->getJson('/api/messages', ['X-Inbox-Since' => $snapshot])->assertOk()
            ->assertJsonPath('meta.delta', true)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $new->id);
        $this->assertNotSame($snapshot, $second->headers->get('X-Inbox-Snapshot'));
    }

    public function test_recently_ingested_legacy_mail_survives_upgrade_and_pruning(): void
    {
        ParallelTesting::resolveTokenUsing(fn () => 'upgrade_'.getmypid());
        Storage::fake('local');
        $ingested = now()->startOfSecond()->subDay();
        $recipient = 'legacy@example.test';
        $box = DB::table('emails')->insertGetId(['email' => $recipient]);
        $message = DB::table('messages')->insertGetId([
            'email_id' => $box, 'from' => 'sender@example.test', 'subject' => 'Legacy letter',
            'received_at' => $ingested->copy()->subYears(5), 'created_at' => $ingested,
        ]);
        $bytes = "legacy\0file\xff";
        $path = "emails/{$message}/contracts/2026\\report.bin";
        Storage::disk('local')->put($path, $bytes);
        DB::table('messages')->where('id', $message)->update(['attachments' => json_encode([
            ['filename' => 'contracts/2026\\report.bin', 'path' => $path, 'size' => strlen($bytes), 'mime' => 'application/octet-stream'],
        ], JSON_THROW_ON_ERROR)]);

        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('mail:prune')->assertSuccessful();

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $url = "/admin/messages/{$message}";
        $result = $this->getJson($url)->assertOk()->assertJsonPath('letter.recipient', $recipient)
            ->assertJsonPath('letter.subject', 'Legacy letter')->assertJsonPath('letter.attachments.0.url', $url.'/attachments/0');
        self::assertSame($ingested->timestamp, strtotime($result->json('letter.received_at')));
        $this->get($url.'/attachments/0')->assertDownload('report.bin')->assertStreamedContent($bytes);
        $this->get($url.'/attachments/0', ['Range' => 'bytes=1-3'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 1-3/'.strlen($bytes));
        $this->travelTo($ingested->copy()->addDays(365)->addSecond());
        $this->artisan('mail:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseMissing('messages', ['id' => $message]);
    }

    public function test_existing_permanent_mail_is_preserved_without_adopting_earlier_unassigned_mail(): void
    {
        $this->artisan('migrate', ['--realpath' => true, '--path' => array_merge(
            glob(database_path('migrations/2026_11_*.php')),
            glob(database_path('migrations/2026_12_0*.php')),
        )])->assertSuccessful();
        $owner = User::factory()->create();
        $box = $owner->mailbox()->create(['email' => $owner->email]);
        $fields = ['recipient' => $box->email, 'from' => 'sender@example.test', 'received_at' => now()->subYears(2)];
        $assigned = $box->messages()->create($fields);
        DB::table('messages')->insert($fields);
        $this->artisan('migrate')->assertSuccessful();
        $this->artisan('mail:prune')->assertSuccessful();
        $this->assertDatabaseCount('messages', 1);
        $this->actingAs($owner)->getJson('/admin')->assertJsonPath('messages.data.0.id', $assigned->id)
            ->assertJsonPath('messages.data.0.expires_at', null);
    }
}
