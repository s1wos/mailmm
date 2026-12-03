<?php

namespace App\Services;

use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;

final class PanelMessages
{
    public static function for(User $user): Builder
    {
        return self::restrictToUser(Message::retained(), $user);
    }

    private static function restrictToUser(Builder $query, User $user): Builder
    {
        if (! $user->is_admin) {
            $query->whereIn('email_id', $user->mailbox()->activePermanent()->select('id'));
        }

        return $query;
    }

    public static function archiveCandidates(User $user, string $folder, ?int $mailboxId): Builder
    {
        $query = Message::retained();
        if ($user->is_admin) {
            return $query;
        }

        return $mailboxId === null ? $query->whereRaw('1 = 0') : $query->where('email_id', $mailboxId)->inOwnerFolder($user->id, $folder);
    }

    public static function matchingSenderOrSubject(Builder $query, string $search): Builder
    {
        $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';
        $pattern = '%'.self::escapeLike($search).'%';

        return $query->where(function (Builder $matches) use ($operator, $pattern) {
            foreach (['subject', 'from_name', 'from'] as $column) {
                $matches->orWhereRaw("\"$column\" $operator ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    public static function matchingArchiveSearch(Builder $query, string $search): Builder
    {
        $literal = preg_quote($search, '~');
        $atWordStart = '(?<![[:alnum:]])'.$literal;
        $connection = $query->getConnection();
        if ($connection instanceof SQLiteConnection) {
            // SQLite ships without a Unicode-aware regular expression operator.
            $connection->getReadPdo()->createFunction(
                'archive_matches',
                static fn (string $pattern, ?string $text): bool => $text !== null && preg_match($pattern, $text) === 1,
                2,
                Sqlite::DETERMINISTIC,
            );

            return $query->where(fn (Builder $matches) => $matches
                ->whereRaw('archive_matches(?, subject)', ["~$atWordStart~iu"])
                ->orWhereRaw('archive_matches(?, recipient)', ["~^$literal~iu"]));
        }

        // The GIN index narrows the candidates even for two-letter words. The regexp checks the literal phrase.
        return $query->where(fn (Builder $matches) => $matches
            ->whereRaw('archive_word_prefixes(subject) @> archive_word_prefixes(?) AND lower(subject) ~ lower(?)', [$search, $atWordStart])
            ->orWhereRaw("lower(recipient) LIKE lower(?) ESCAPE '!'", [self::escapeLike($search).'%']));
    }

    private static function escapeLike(string $value): string
    {
        return strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }

    public static function folderState(?User $user, ?int $messageId = null): array
    {
        if (! $user || $user->is_admin) {
            return ['can_manage_trash' => false];
        }
        $box = $user->mailbox()->activePermanent()->leftJoin('mailbox_inbox_states', 'email_id', '=', 'emails.id')
            ->select(['emails.id', 'reset_revision', 'revision']);
        if ($messageId !== null) {
            $box->selectSub(DB::table('mailbox_message_trash')->select('message_id')
                ->where('owner_user_id', $user->id)->where('message_id', $messageId), 'trashed_message_id');
        }
        $state = $box->first();
        if (! $state) {
            return ['can_manage_trash' => false];
        }

        return ['can_manage_trash' => true, 'mailbox_id' => $state->id, 'reset_revision' => (int) $state->reset_revision]
            + ($messageId !== null
                ? ['folder' => $state->trashed_message_id ? 'trash' : 'inbox']
                : ['revision' => (int) $state->revision]);
    }
}
