<?php

namespace App\Console\Commands;

use App\Models\Message;
use App\Services\MailParserService;
use Illuminate\Console\Command;

class BackfillSenderNames extends Command
{
    protected $signature = 'mail:backfill-sender-names
        {--batch-size=100 : Rows per batch}
        {--after-id=0 : Resume after this message ID}
        {--through-id= : Last message ID to include (defaults to the current maximum)}';

    protected $description = 'Fill missing sender names from verified archived message headers';

    public function handle(MailParserService $parser): int
    {
        $batchSize = filter_var($this->option('batch-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $nonNegative = ['options' => ['min_range' => 0]];
        $after = filter_var($this->option('after-id'), FILTER_VALIDATE_INT, $nonNegative);
        $through = $this->option('through-id') === null
            ? (int) Message::max('id')
            : filter_var($this->option('through-id'), FILTER_VALIDATE_INT, $nonNegative);
        if ($batchSize === false || $after === false || $through === false) {
            $this->error('Use a positive batch size and non-negative message IDs.');

            return self::INVALID;
        }

        $this->line("through_id={$through}");
        $processed = 0;
        $counts = ['updated' => 0, 'unavailable' => 0, 'unnamed' => 0, 'changed' => 0];
        $lastId = $after;
        $query = Message::query()->where('is_pending', false)->whereNull('from_name')
            ->where('id', '>', $after)->where('id', '<=', $through)
            ->select(['id', 'is_pending', 'delivery_key', 'raw_path', 'raw_size', 'raw_sha256']);
        $query->chunkById($batchSize, function ($messages) use ($parser, &$counts, &$processed, &$lastId) {
            foreach ($messages as $message) {
                $counts[$this->backfill($message, $parser)]++;
                $processed++;
                $lastId = $message->id;
            }
            $this->line("last_id={$lastId} processed={$processed} updated={$counts['updated']} unavailable={$counts['unavailable']} unnamed={$counts['unnamed']} changed={$counts['changed']}");
        });
        $this->info("Finished through_id={$through} last_id={$lastId} processed={$processed} updated={$counts['updated']}");

        return self::SUCCESS;
    }

    private function backfill(Message $message, MailParserService $parser): string
    {
        $stream = $message->openVerifiedOriginal();
        if ($stream === null) {
            return 'unavailable';
        }
        try {
            [$email, $name] = $parser->senderFromOriginal($stream);
        } catch (\Exception|\ValueError) {
            return 'unavailable';
        } finally {
            fclose($stream);
        }
        if ($name === null) {
            return 'unnamed';
        }

        $updated = Message::whereKey($message->id)->whereNull('from_name')->where('from', $email)
            ->where('is_pending', false)->toBase()->update(['from_name' => $name]);

        return $updated ? 'updated' : 'changed';
    }
}
