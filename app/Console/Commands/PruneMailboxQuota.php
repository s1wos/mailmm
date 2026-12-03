<?php

namespace App\Console\Commands;

use App\Http\Middleware\ThrottleOrdinaryUser;
use App\Models\Message;
use App\Services\ContainerErrorStreams;
use App\Services\MailboxActionLimit;
use App\Services\MailboxSession;
use App\Services\MailboxSocketGrant;
use App\Services\PanelArchivePage;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PruneMailboxQuota extends Command
{
    protected $signature = 'mail:prune-quota';

    protected $description = 'Remove expired forwarding quotas and mailbox cache entries';

    public function handle(): int
    {
        DB::table('forwarding_quota_buckets')->where('hour', '<', now('UTC')->startOfHour()->timestamp)->delete();
        $content = config('cache.default');
        $limiter = config('cache.limiter') ?? $content;
        $namespaces = [$limiter => [
            MailboxSession::ISSUE_LIMIT_PREFIX,
            MailboxActionLimit::PREFIX,
            MailboxSocketGrant::CACHE_PREFIX,
            'mail-images:',
            ...ThrottleOrdinaryUser::PREFIXES,
        ]];
        $namespaces[$content][] = Message::PREVIEW_CACHE_PREFIX;
        $namespaces[$content][] = PanelArchivePage::CACHE_PREFIX;
        $namespaces[$content][] = ContainerErrorStreams::POSITION_CACHE_PREFIX;
        foreach ($namespaces as $name => $prefixes) {
            $store = Cache::store($name)->getStore();
            if ($store instanceof DatabaseStore) {
                $store->getConnection()->table(config("cache.stores.$name.table"))
                    ->where('expiration', '<=', now()->timestamp)
                    ->where(function ($query) use ($store, $prefixes) {
                        foreach ($prefixes as $namespace) {
                            $prefix = $store->getPrefix().$namespace;
                            $query->orWhereRaw('substr(key, 1, ?) = ?', [mb_strlen($prefix), $prefix]);
                        }
                    })->delete();
            }
        }

        return self::SUCCESS;
    }
}
