<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Services\MailParserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackfillSenderNamesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ParallelTesting::resolveTokenUsing(fn () => 'sender_names_'.getmypid());
        Storage::fake('local');
    }

    private function original(string $header = '=?utf-8?B?0J/RgNC40LLQtdGC?= <first@example.org>'): Message
    {
        $key = hash('sha256', random_bytes(16));
        $raw = "From: {$header}\r\n\r\nFrom: Body <other@example.org>";
        $path = Message::originalPath($key);
        Storage::disk('local')->put($path, $raw);

        return Message::create([
            'delivery_key' => $key, 'recipient' => 'inbox@example.org', 'from' => 'first@example.org',
            'raw_path' => $path, 'raw_size' => strlen($raw), 'raw_sha256' => hash('sha256', $raw),
            'is_pending' => false, 'received_at' => now(),
        ]);
    }

    public function test_bounded_pass_resumes_from_its_checkpoint_and_skips_already_filled_names(): void
    {
        $first = $this->original();
        $second = $this->original();
        $this->artisan('mail:backfill-sender-names', ['--batch-size' => 1, '--through-id' => $first->id])
            ->expectsOutput("last_id={$first->id} processed=1 updated=1 unavailable=0 unnamed=0 changed=0")->assertSuccessful();
        self::assertSame('Привет', $first->fresh()->from_name);
        self::assertNull($second->fresh()->from_name);

        $this->artisan('mail:backfill-sender-names', ['--after-id' => $first->id, '--through-id' => $second->id])
            ->expectsOutput("last_id={$second->id} processed=1 updated=1 unavailable=0 unnamed=0 changed=0")->assertSuccessful();
        self::assertSame('Привет', $second->fresh()->from_name);
        $this->artisan('mail:backfill-sender-names')
            ->expectsOutput("Finished through_id={$second->id} last_id=0 processed=0 updated=0")->assertSuccessful();
    }

    public function test_only_verified_originals_with_a_named_sender_are_used(): void
    {
        $missing = $this->original();
        Storage::disk('local')->delete($missing->raw_path);
        $this->original()->update(['raw_sha256' => str_repeat('a', 64)]);
        $this->original()->update(['raw_size' => 1]);
        $wrongPath = $this->original();
        $this->original()->update(['is_pending' => true]);
        $this->original('first@example.org, Second <second@example.org>');
        $named = $this->original();
        $wrongPath->update(['raw_path' => $named->raw_path]);
        $this->artisan('mail:backfill-sender-names')
            ->expectsOutput("last_id={$named->id} processed=6 updated=1 unavailable=4 unnamed=1 changed=0")->assertSuccessful();
        self::assertSame('Привет', $named->fresh()->from_name);
        self::assertSame(1, Message::whereNotNull('from_name')->count());
    }

    public function test_cleanup_and_another_writer_can_win_while_the_original_is_being_read(): void
    {
        $deleted = $this->original();
        $filled = $this->original();
        $this->partialMock(MailParserService::class)->shouldReceive('senderFromOriginal')->twice()
            ->andReturnUsing(function () use ($deleted, $filled) {
                $deleted->delete();
                $filled->update(['from_name' => 'Already filled']);

                return ['first@example.org', 'Name from original'];
            });
        $this->artisan('mail:backfill-sender-names')
            ->expectsOutput("last_id={$filled->id} processed=2 updated=0 unavailable=0 unnamed=0 changed=2")->assertSuccessful();
        self::assertNull($deleted->fresh());
        self::assertSame('Already filled', $filled->fresh()->from_name);
    }
}
