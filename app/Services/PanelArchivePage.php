<?php

namespace App\Services;

use App\Models\Message;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

final class PanelArchivePage
{
    private const PER_PAGE = 25;

    public static function for(User $user, string $recipient, int $legacyPage, ?string $cursor, string $folder = 'inbox', string $search = '', string $archiveSearch = ''): array
    {
        $filter = $user->is_admin ? Str::lower($recipient) : '';
        $listQuery = $filter === '' ? [] : ['recipient' => $recipient];
        $route = $user->is_admin ? 'panel.archive' : 'panel.index';
        $scope = sprintf("panel-archive/1/%d/%d/%s\n", $user->id, $user->is_admin, hash('sha256', $filter));
        $query = PanelMessages::archiveCandidates($user, $folder);
        if ($filter !== '') {
            $query->where('recipient', $filter);
        } elseif ($user->is_admin && $archiveSearch !== '') {
            PanelMessages::matchingArchiveSearch($query, $archiveSearch);
            $listQuery['search'] = $archiveSearch;
            $scope .= 'prefix/2/'.hash('sha256', $archiveSearch)."\n";
        }
        $state = PanelMessages::folderState($user);
        $searchEnabled = isset($state['mailbox_id']) && config('mailbox.search_enabled');
        $search = $searchEnabled && $folder === 'inbox' ? trim($search) : '';
        if (! $user->is_admin) {
            $scope .= $folder.'/'.($state['reset_revision'] ?? 0)."\n";
            if ($folder === 'trash') {
                $listQuery['folder'] = $folder;
            }
            if ($search !== '') {
                $listQuery['q'] = $search;
                $digest = hash('sha256', $search);
                $scope .= sprintf("search/2/%d/%s/%s\n", $state['mailbox_id'], config('mailbox.search_cursor_version'), $digest);
            }
        }
        $position = self::decode($scope, $cursor);
        if ($search !== '' && isset($position['expiry']) && now()->gte($position['expiry'])) {
            $position = null;
        }
        $page = $position['page'] ?? ($cursor === null ? max(1, $legacyPage) : 1);
        if ($search !== '') {
            PanelMessages::matchingSenderOrSubject($query, $search);
        }
        $summary = $position ?? self::summary($query, $search !== '');
        ['total' => $total, 'expiry' => $expiry, 'maxId' => $maxId] = $summary;
        $query->where('id', '<=', $maxId);
        $maxRevision = $summary['maxRevision'] ?? null;
        if ($maxRevision !== null) {
            // A pending delivery may be published later with an ID inside this search snapshot.
            $query->where(fn (Builder $visible) => $visible->whereNull('inbox_revision')->orWhere('inbox_revision', '<=', $maxRevision));
        }
        $backward = $position['backward'] ?? false;
        $offset = $page - 1 > intdiv(PHP_INT_MAX, self::PER_PAGE)
            ? PHP_INT_MAX : ($page - 1) * self::PER_PAGE;
        $rows = self::rows($query, $position, $offset, $total);
        $expected = min(self::PER_PAGE + 1, $backward ? $page * self::PER_PAGE : max(0, $total - $offset));
        // Publication can change a different page while leaving this window exactly 25 rows long.
        $mayPublish = $maxRevision === null && ($summary['mayPublish'] ?? true);
        $expired = $expiry !== null && now()->gte($expiry);
        if ($position !== null && ($mayPublish || $expired || $rows->count() !== $expected)) {
            $fresh = self::summary($query, $maxRevision !== null, $maxId);
            if ($expired || $total !== $fresh['total']) {
                // The old boundary may now belong to another page. Re-anchor this page and its links.
                $rows = self::rows($query, null, $offset, $fresh['total']);
                $backward = false;
            }
            ['total' => $total, 'expiry' => $expiry, 'mayPublish' => $mayPublish] = $fresh;
        }
        $hasExtra = $rows->count() > self::PER_PAGE;
        $hasNext = $backward ? $page * self::PER_PAGE < $total : $hasExtra;
        $last = max(1, (int) ceil($total / self::PER_PAGE), $rows->isEmpty() ? 1 : $page + (int) $hasNext);
        $rows = $rows->take(self::PER_PAGE);
        if ($backward && $page > 1) {
            $rows = $rows->reverse()->values();
        }

        $link = function (Message $row, int $target, bool $backward) use ($route, $listQuery, $scope, $maxId, $maxRevision, $total, $expiry, $mayPublish): string {
            // Read the stored timestamp to keep microseconds when comparing the cursor on either database.
            $boundary = [$row->getRawOriginal('received_at'), $row->id];
            $payload = ['page' => $target] + compact('maxId', 'total', 'expiry', 'boundary', 'backward', 'mayPublish');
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

        return $state + [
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
        ];
    }

    private static function rows(Builder $query, ?array $position, int $offset, int $total): Collection
    {
        if ($position === null && $offset >= $total) {
            return collect();
        }
        $window = (clone $query)->where('is_pending', false);
        $backward = $position['backward'] ?? false;
        if ($position !== null) {
            $window->whereRowValues(['received_at', 'id'], $backward ? '>' : '<', $position['boundary']);
        } elseif ($offset > 0) {
            $window->offset($offset);
        }
        // The first page always starts at the newest row.
        $direction = $backward && $offset > 0 ? 'asc' : 'desc';

        return $window->orderBy('received_at', $direction)->orderBy('id', $direction)
            ->limit(self::PER_PAGE + 1)->get(['id', 'recipient', 'from', 'from_name', 'subject', 'received_at']);
    }

    private static function summary(Builder $query, bool $search = false, ?int $maxId = null): array
    {
        $aggregate = clone $query;
        if ($search) {
            $aggregate->where('is_pending', false)->selectRaw('count(*) as total, min(received_at) as received_at,
                max(id) as max_id, max(inbox_revision) as max_revision');
        } else {
            $aggregate->selectRaw('count(*) FILTER (WHERE NOT is_pending) as total,
                min(received_at) FILTER (WHERE NOT is_pending) as received_at,
                max(id) FILTER (WHERE NOT is_pending) as max_id,
                min(id) FILTER (WHERE is_pending) as first_pending');
            if ($query->getConnection()->getDriverName() === 'pgsql') {
                // A concurrent insert may already own a lower ID while its row is still invisible.
                $aggregate->selectRaw('exists (select 1 from pg_snapshot_xip(pg_current_snapshot())) as concurrent_writes');
            }
        }
        $summary = $aggregate->first();

        return [
            'total' => (int) $summary->total,
            'expiry' => $summary->received_at ? Message::expiresAt($summary->received_at)->toISOString() : null,
            'maxId' => (int) $summary->max_id,
            'mayPublish' => ! $search && (($summary->first_pending !== null && $summary->first_pending <= ($maxId ?? $summary->max_id))
                || ($summary->concurrent_writes ?? false)),
        ] + ($search ? ['maxRevision' => (int) $summary->max_revision] : []);
    }

    private static function decode(string $scope, ?string $cursor): ?array
    {
        if ($cursor === null) {
            return null;
        }
        try {
            $contents = Crypt::decryptString(strtr($cursor, '-_', '+/'));

            return str_starts_with($contents, $scope)
                ? json_decode(substr($contents, strlen($scope)), true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (DecryptException|JsonException) {
            return null;
        }
    }
}
