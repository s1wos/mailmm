<?php

namespace App\Services;

use App\Models\Message;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;

final class PanelArchivePage
{
    public const CACHE_PREFIX = 'panel-archive:';

    private const PER_PAGE = 25;

    public static function for(User $user, string $recipient, int $legacyPage, ?string $cursor, string $folder = 'inbox', string $search = '', string $archiveSearch = '', ?string $delivery = null): array
    {
        $saved = [
            'key' => self::CACHE_PREFIX.'summary:'.hash('sha256', serialize([$user->id, $user->is_admin, $recipient, $folder, $search, $archiveSearch, $delivery])),
            'position' => self::decode($cursor),
            'summary' => null,
        ];
        // Read the shared cache before opening the database snapshot. A concurrent request can advance it.
        if ($cursor === null) {
            $saved['summary'] = rescue(fn () => Cache::get($saved['key']));
        } elseif (str_starts_with($saved['position']['stamp'] ?? '', self::CACHE_PREFIX.'snapshot:')) {
            $saved['position']['marker'] = rescue(fn () => Cache::get($saved['position']['stamp']));
        }
        [$response, $cache] = DB::transaction(fn () => self::read($user, $recipient, $legacyPage, $cursor, $folder, $search, $archiveSearch, $delivery, $saved), 3);
        if ($cache !== []) {
            rescue(fn () => Cache::putMany($cache, 300));
        }

        return $response;
    }

    private static function read(User $user, string $recipient, int $legacyPage, ?string $cursor, string $folder, string $search, string $archiveSearch, ?string $delivery, array $saved): array
    {
        if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $filter = $user->is_admin ? Str::lower($recipient) : '';
        $listQuery = $filter === '' ? [] : ['recipient' => $recipient];
        $route = $user->is_admin ? 'panel.archive' : 'panel.index';
        $scope = sprintf("panel-archive/2/%d/%d/%s\n", $user->id, $user->is_admin, hash('sha256', $filter));
        $state = PanelMessages::folderState($user);
        $query = PanelMessages::archiveCandidates($user, $folder, $state['mailbox_id'] ?? null);
        if ($filter !== '') {
            $query->where('recipient', $filter);
        } elseif ($user->is_admin && $archiveSearch !== '') {
            PanelMessages::matchingArchiveSearch($query, $archiveSearch);
            $listQuery['search'] = $archiveSearch;
            $scope .= 'prefix/2/'.hash('sha256', $archiveSearch)."\n";
        }
        $searchEnabled = isset($state['mailbox_id']) && config('mailbox.search_enabled');
        $search = $searchEnabled && $folder === 'inbox' ? trim($search) : '';
        if ($user->is_admin) {
            if ($delivery !== null) {
                $listQuery['delivery'] = $delivery;
            }
            // Existing recipient links and bookmarked searches span the whole archive.
            $delivery ??= $filter !== '' || $archiveSearch !== '' ? 'all' : 'mailbox';
            $state['delivery'] = $delivery;
            $scope .= "delivery/$delivery\n";
            if ($delivery === 'mailbox') {
                $query->whereNotNull('email_id');
            } elseif ($delivery === 'unassigned') {
                $query->whereNull('email_id');
            }
        } else {
            $scope .= $folder.'/'.($state['mailbox_id'] ?? '-').'/'.($state['reset_revision'] ?? 0)."\n";
            if ($folder === 'trash') {
                $listQuery['folder'] = $folder;
            }
            if ($search !== '') {
                $listQuery['q'] = $search;
                $digest = hash('sha256', $search);
                $scope .= sprintf("search/2/%d/%s/%s\n", $state['mailbox_id'], config('mailbox.search_cursor_version'), $digest);
            }
        }
        $position = ($saved['position']['scope'] ?? null) === $scope ? $saved['position'] : null;
        if ($search !== '' && isset($position['expiry']) && now()->gte($position['expiry'])) {
            $position = null;
        }
        $page = $position['page'] ?? ($cursor === null ? max(1, $legacyPage) : 1);
        if ($search !== '') {
            PanelMessages::matchingSenderOrSubject($query, $search);
        }
        $maxRevision = $position['maxRevision'] ?? null;
        if ($position !== null) {
            $query->where('id', '<=', $position['maxId']);
        }
        if ($maxRevision !== null) {
            // A pending delivery may be published later with an ID inside this search snapshot.
            $query->where(fn (Builder $visible) => $visible->whereNull('inbox_revision')->orWhere('inbox_revision', '<=', $maxRevision));
        }
        $backward = $position['backward'] ?? false;
        $cache = [];
        $first = $position === null && $page === 1;
        $summary = $position ?? (($saved['summary']['scope'] ?? null) === $scope ? $saved['summary'] : null);
        $published = $summary ? self::publicationsSince($query, $summary) : null;
        if ($published === null || $published->exists()) {
            $countPrefixMatches = $published === null && isset($listQuery['search']) && DB::getDriverName() === 'pgsql';
            $rows = $first ? self::rows($query, null, 1, countPrefixMatches: $countPrefixMatches) : null;
            $summary = self::summary($query, $search !== '', $rows, $published, $summary);
            $marker = self::marker();
            $stamp = self::CACHE_PREFIX.'snapshot:'.hash('sha256', json_encode($marker, JSON_THROW_ON_ERROR));
            $summary['stamp'] = $stamp;
            // A changed row can shift the boundary even when the total stays the same.
            $backward = false;
            $rows ??= self::rows($query, null, $page, $summary['total']);
            if (! $first || $rows->count() > self::PER_PAGE) {
                $cache[$stamp] = $marker;
            }
            if ($position === null) {
                if ($first) {
                    $summary['firstIds'] = $rows->pluck('id')->all();
                }
                $cache[$saved['key']] = $summary + ['scope' => $scope, 'marker' => $marker];
            }
        } else {
            if ($first && isset($summary['firstIds'])) {
                $query->whereIntegerInRaw('id', $summary['firstIds']);
            }
            $rows = self::rows($query, $position, $page, $summary['total']);
        }
        ['total' => $total, 'expiry' => $expiry, 'stamp' => $stamp] = $summary;
        $maxId = $position['maxId'] ?? $summary['maxId'];
        $maxRevision ??= $summary['maxRevision'] ?? null;
        $hasExtra = $rows->count() > self::PER_PAGE;
        $hasNext = $backward ? $page * self::PER_PAGE < $total : $hasExtra;
        $last = max(1, (int) ceil($total / self::PER_PAGE), $rows->isEmpty() ? 1 : $page + (int) $hasNext);
        $rows = $rows->take(self::PER_PAGE);
        if ($backward && $page > 1) {
            $rows = $rows->reverse()->values();
        }

        $link = function (Message $row, int $target, bool $backward) use ($route, $listQuery, $scope, $maxId, $maxRevision, $total, $expiry, $stamp): string {
            // Read the stored timestamp to keep microseconds when comparing the cursor on either database.
            $boundary = [$row->getRawOriginal('received_at'), $row->id];
            $payload = ['page' => $target] + compact('maxId', 'total', 'expiry', 'boundary', 'backward', 'stamp');
            if ($maxRevision !== null) {
                $payload['maxRevision'] = $maxRevision;
            }
            $token = rtrim(strtr(Crypt::encryptString($scope.json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

            return route($route, $listQuery + ($target > 1 ? ['page' => $target] : []) + ['cursor' => $token], false);
        };

        $previous = null;
        if ($page > 1 && ($hasExtra || ! $backward) && $rows->isNotEmpty()) {
            $previous = $link($rows->first(), $page - 1, true);
        } elseif ($rows->isEmpty() && $page > 1) {
            $previous = route($route, $listQuery + ($last > 1 ? ['page' => $last] : []), false);
        }

        return [$state + [
            'folder' => $folder,
            'q' => $search,
            'searchEnabled' => $searchEnabled,
            'nextExpiryAt' => $expiry,
            'messages' => [
                'data' => $rows->map(fn (Message $letter) => $letter->panelSummary()),
                'current_page' => $page,
                'last_page' => $last,
                'total' => $total,
                'prev_page_url' => $previous,
                'next_page_url' => $hasNext && $rows->isNotEmpty()
                    ? $link($rows->last(), $page + 1, false) : null,
            ],
            'listQuery' => (object) ($listQuery + ($page > 1 ? ['page' => $page] : [])
                + ($position !== null ? ['cursor' => $cursor] : [])),
        ], $cache];
    }

    private static function rows(Builder $query, ?array $position, int $page, ?int $total = null, bool $countPrefixMatches = false): Collection
    {
        if ($total !== null && ($total === 0 || $page - 1 > intdiv($total - 1, self::PER_PAGE))) {
            return collect();
        }

        $window = (clone $query)->select(['id', 'recipient', 'from', 'from_name', 'subject', 'received_at', 'is_permanent', 'inbox_revision']);
        if ($countPrefixMatches) {
            // Reuse the prefix matches for the page and its summary.
            $window->selectRaw('count(*) over () as match_total, min(received_at) filter (where not is_permanent) over () as oldest_match, max(id) over () as largest_match_id')
                ->withCasts(['oldest_match' => 'datetime']);
        }
        $backward = $position['backward'] ?? false;
        if ($position !== null) {
            $window->whereRowValues(['received_at', 'id'], $backward ? '>' : '<', $position['boundary']);
        } elseif ($page > 1) {
            $window->offset(($page - 1) * self::PER_PAGE);
        }
        $direction = $backward && $page > 1 ? 'asc' : 'desc';

        return $window->orderBy('received_at', $direction)->orderBy('id', $direction)->limit(self::PER_PAGE + 1)->get();
    }

    private static function summary(Builder $query, bool $search, ?Collection $rows, ?Builder $published, ?array $previous): array
    {
        $match = $rows?->first();
        if (isset($match->match_total)) {
            return [
                'total' => (int) $match->match_total,
                'expiry' => $match->oldest_match ? Message::expiresAt($match->oldest_match)->toISOString() : null,
                'maxId' => (int) $match->largest_match_id,
            ];
        }
        if ($rows !== null && $rows->count() <= self::PER_PAGE) {
            return [
                'total' => $rows->count(),
                'expiry' => $rows->last(fn (Message $letter) => ! $letter->is_permanent)?->expiry()?->toISOString(),
                'maxId' => (int) $rows->max('id'),
            ] + ($search ? ['maxRevision' => (int) $rows->max('inbox_revision')] : []);
        }
        $aggregate = (clone ($published ?? $query))->selectRaw('count(*) as total, min(received_at) filter (where not is_permanent) as received_at, max(id) as max_id');
        if ($search) {
            $aggregate->selectRaw('max(inbox_revision) as max_revision');
        }
        $summary = $aggregate->first();

        // An indexed delta contains only publications since the previous exact aggregate.
        $base = $published === null ? [] : $previous;
        $expiry = $summary->received_at ? Message::expiresAt($summary->received_at)->toISOString() : null;

        return [
            'total' => ($base['total'] ?? 0) + (int) $summary->total,
            'expiry' => isset($base['expiry']) ? min($base['expiry'], $expiry ?? $base['expiry']) : $expiry,
            'maxId' => max($base['maxId'] ?? 0, (int) $summary->max_id),
        ] + ($search ? ['maxRevision' => max($base['maxRevision'] ?? 0, (int) $summary->max_revision)] : []);
    }

    private static function marker(): array
    {
        $state = DB::table('panel_archive_state')->select(['reset_revision', 'publication'])->where('id', 1);
        if (DB::getDriverName() === 'pgsql') {
            $state->selectRaw('pg_current_snapshot()::text as snapshot, pg_current_xact_id_if_assigned()::text as writer,
                (select max(cmin::text::bigint) from messages where archive_publication = pg_current_xact_id_if_assigned()) as command');
        }

        return (array) $state->first();
    }

    private static function publicationsSince(Builder $query, array $summary): ?Builder
    {
        if (($summary['expiry'] !== null && now()->gte($summary['expiry'])) || ! isset($summary['stamp'])) {
            return null;
        }
        $marker = $summary['marker'] ?? null;
        if (! $marker || DB::table('panel_archive_state')->where('id', 1)->value('reset_revision') !== $marker['reset_revision']) {
            return null;
        }
        $published = clone $query;
        if (! isset($marker['snapshot'])) {
            return $published->where('archive_publication', '>', $marker['publication']);
        }
        [, $nextXid, $inFlight] = explode(':', $marker['snapshot']);
        $writer = $marker['writer'];
        if ($writer !== null) {
            // A surrounding write transaction sees its own commands outside MVCC snapshot ordering.
            if (DB::scalar('select pg_current_xact_id_if_assigned()::text') !== $writer
                || (clone $published)->where('archive_publication', $writer)
                    ->whereRaw('cmin::text::bigint > ?', [$marker['command'] ?? -1])->exists()) {
                return null;
            }
            $published->where('archive_publication', '<>', $writer);
        }

        return $published->where(fn (Builder $xids) => $xids->where('archive_publication', '>=', $nextXid)
            ->when($inFlight !== '', fn (Builder $q) => $q->orWhereIn('archive_publication', explode(',', $inFlight))));
    }

    private static function decode(?string $cursor): ?array
    {
        if ($cursor === null) {
            return null;
        }
        try {
            $contents = Crypt::decryptString(strtr($cursor, '-_', '+/'));
            $boundary = strrpos($contents, "\n");
            if ($boundary !== false) {
                $payload = json_decode(substr($contents, $boundary + 1), true, flags: JSON_THROW_ON_ERROR);
                if (is_array($payload)) {
                    return ['scope' => substr($contents, 0, $boundary + 1)] + $payload;
                }
            }
        } catch (DecryptException|JsonException) {
            return null;
        }

        return null;
    }
}
