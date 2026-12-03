<?php

namespace Tests\Feature;

use App\Models\Email;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PanelArchivePostgresTest extends TestCase
{
    use DatabaseMigrations;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires independent PostgreSQL snapshots.');
        }
    }

    public function test_a_delivery_committed_while_reading_the_first_page_appears_on_the_next_read(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $box = Email::create(['email' => 'archive@example.test']);
        $fields = ['email_id' => $box->id, 'recipient' => $box->email, 'from' => 'sender@example.test'];
        $existing = Message::create($fields + ['received_at' => now()->subMinute()]);
        $writer = DB::build(['name' => 'archive-delivery'] + DB::connection()->getConfig());
        try {
            $writer->beginTransaction();
            $incoming = $writer->table('messages')->insertGetId($fields + ['received_at' => now()]);
            // Publish after the archive has read its rows, before it caches their snapshot.
            Message::retrieved(function (Message $letter) use ($writer, $existing) {
                if ($letter->is($existing) && $writer->transactionLevel() > 0) {
                    $writer->commit();
                }
            });

            $this->getJson('/admin/archive')->assertOk()->assertJsonPath('messages.total', 1)
                ->assertJsonCount(1, 'messages.data')->assertJsonPath('messages.data.0.id', $existing->id);
            $this->getJson('/admin/archive')->assertOk()->assertJsonPath('messages.total', 2)
                ->assertJsonCount(2, 'messages.data')->assertJsonPath('messages.data.0.id', $incoming)
                ->assertJsonPath('messages.data.1.id', $existing->id);
        } finally {
            if ($writer->transactionLevel()) {
                $writer->rollBack();
            }
            DB::purge($writer->getName());
        }
    }
}
