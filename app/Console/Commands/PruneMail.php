<?php

namespace App\Console\Commands;

use App\Models\Email;
use App\Models\Message;
use App\Services\MailboxIssuance;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class PruneMail extends Command
{
    protected $signature = 'mail:prune';

    protected $description = 'Delete expired messages, attachments and unused closed mailboxes';

    public function handle(): int
    {
        $cutoff = now()->subDays(Message::RETENTION_DAYS)->format('Y-m-d H:i:s.u');
        $failed = 0;
        // A delayed permanent delivery can have an old SMTP timestamp but a brand new pending write.
        $expired = Message::query()->where('received_at', '<=', $cutoff)
            ->whereRaw('(NOT is_permanent OR (is_pending AND updated_at <= ?))', [$cutoff]);
        $after = null;
        do {
            $rows = new Collection;
            try {
                $failed += DB::transaction(function () use ($expired, $after, &$rows) {
                    $rows = (clone $expired)->forPageAfterId(100, $after)->lockForUpdate()->get(['id', 'is_pending', 'attachments', 'raw_path']);

                    return $this->pruneBatch($expired, $rows);
                });
            } catch (Throwable $exception) {
                report($exception);
                $failed += max(1, $rows->count());
            }
            $after = $rows->last()?->id;
        } while ($rows->count() === 100);

        Email::query()->where(fn ($q) => $q->where('closed_at', '<=', $cutoff)->orWhere('expires_at', '<=', $cutoff))
            ->whereDoesntHave('messages')->delete();

        MailboxIssuance::eraseExpiredPasswords();

        if ($failed) {
            $this->error("Cleanup will retry {$failed} message(s).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function pruneBatch(Builder $expired, Collection $messages): int
    {
        $deleted = $published = [];
        $failed = 0;
        foreach ($messages as $message) {
            try {
                $paths = array_column($message->attachments ?? [], 'path');
                if ($message->raw_path !== null) {
                    $paths[] = $message->raw_path;
                    $paths[] = $message->raw_path.'.writing';
                }
                if ($paths && ! Storage::disk('local')->delete($paths)) {
                    throw new RuntimeException("Could not remove attachments of message {$message->id}.");
                }
                $deleted[] = $message->id;
                if (! $message->is_pending) {
                    $published[] = $message->id;
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        if ($published !== []) {
            // Both readers already exclude these rows at the same expiry cutoff. The markers and delete commit together.
            (clone $expired)->whereKey($published)->toBase()->update(['inbox_revision' => null, 'archive_publication' => '0']);
        }
        if ($deleted !== []) {
            (clone $expired)->whereKey($deleted)->delete();
        }

        return $failed;
    }
}
