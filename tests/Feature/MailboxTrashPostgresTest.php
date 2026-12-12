<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class MailboxTrashPostgresTest extends TestCase
{
    use DatabaseMigrations;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires PostgreSQL row locks and independent connections.');
        }
    }

    public function test_a_waiting_request_observes_revocation_and_can_restore_old_mail_after_pruning(): void
    {
        $owner = User::factory()->create();
        $box = $owner->mailbox()->create(['email' => $owner->email]);
        $letter = $box->messages()->create(['recipient' => $box->email, 'from' => 'sender@example.test', 'received_at' => now()]);
        $this->actingAs($owner);
        $path = "/api/messages/$letter->id/trash";
        $state = DB::table('mailbox_inbox_states')->where('email_id', $box->id);

        DB::beginTransaction();
        $revision = $this->putJson($path, ['expected_reset_revision' => 0])->assertOk()->json('reset_revision');
        $this->assertSame(200, $this->finishWhileBlocked($owner, $path, 'PUT', 0));
        $this->assertEquals($revision, $state->value('revision'));
        $this->assertDatabaseCount('mailbox_message_trash', 1);

        DB::beginTransaction();
        $box->update(['closed_at' => now()]);
        $this->assertSame(404, $this->finishWhileBlocked($owner, $path, 'DELETE', $revision));
        $this->assertDatabaseCount('mailbox_message_trash', 1);
        $box->update(['closed_at' => null]);

        DB::beginTransaction();
        $letter->update(['received_at' => now()->subDays(366)]);
        $this->artisan('mail:prune')->assertSuccessful();
        // Changing received_at resets the inbox. Retry the stale request with the new revision.
        $this->assertSame(409, $this->finishWhileBlocked($owner, $path, 'DELETE', $revision));
        $this->deleteJson($path, ['expected_reset_revision' => (int) $state->value('reset_revision')])->assertOk();
        $this->assertDatabaseHas('messages', ['id' => $letter->id]);
        $this->assertDatabaseEmpty('mailbox_message_trash');
    }

    private function finishWhileBlocked(User $owner, string $path, string $method, int $revision): int
    {
        $worker = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $request = Illuminate\Http\Request::create($argv[2], $argv[3], ['expected_reset_revision' => $argv[4]]);
            $request->headers->set('Accept', 'application/json');
            $app->instance('request', $request);
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            Illuminate\Support\Facades\Auth::onceUsingId($argv[1]);
            echo $kernel->handle($request)->getStatusCode();
            PHP;
        $php = [PHP_BINARY];
        if (PHP_OS_FAMILY === 'Windows' && (new Process([...$php, '-r', 'exit(extension_loaded("pdo_pgsql") ? 0 : 1);']))->run() !== 0) {
            $php = [...$php, '-d', 'extension=pdo_pgsql'];
        }
        $db = DB::connection()->getConfig();
        $process = new Process([...$php, '-r', $worker, (string) $owner->id, $path, $method, (string) $revision], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'DB_URL' => '', 'DB_CONNECTION' => 'pgsql',
            'DB_DATABASE' => $db['database'], 'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'],
            'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'], 'SESSION_DRIVER' => 'array',
            'CACHE_STORE' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync',
        ], timeout: 45);
        $process->start();
        try {
            $deadline = microtime(true) + 30;
            do {
                // Clearing the PostgreSQL statistics snapshot makes a new backend visible in this transaction.
                DB::selectOne('SELECT pg_stat_clear_snapshot()');
                $waiting = DB::selectOne('SELECT EXISTS (SELECT 1 FROM pg_stat_activity
                    WHERE pg_backend_pid() = ANY(pg_blocking_pids(pid))) AS waiting')->waiting;
                if ($waiting) {
                    break;
                }
                usleep(20000);
            } while ($process->isRunning() && microtime(true) < $deadline);
            $this->assertTrue((bool) $waiting, 'The second request did not wait on the transaction. '.$process->getErrorOutput().$process->getOutput());
            DB::commit();
            $process->wait();
            $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());

            return (int) trim($process->getOutput());
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $process->stop();
        }
    }
}
