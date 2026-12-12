<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Random\Randomizer;

final class MailboxDomainCheck
{
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

    public function __construct(private readonly Randomizer $randomizer) {}

    public function register(string $domain): array
    {
        // Issued mailboxes cannot start with "_". Leave space for "_" and "@".
        $length = min(15, 254 - 2 - strlen($domain));
        $expiresAt = now('UTC')->startOfSecond()->addMinutes(30);
        $checks = DB::table('mailbox_domain_checks');
        if ($length === 0) {
            $row = ['recipient' => '_@'.$domain, 'expires_at' => $expiresAt];
            $checks->upsert($row, ['recipient'], ['expires_at']);

            return $row;
        }

        // Even a 251-byte domain can rotate through all 32 possible addresses.
        if ($length === 1) {
            self::prune();
        }
        $suffix = $length > 1 ? $this->randomizer->getBytesFromString(self::ALPHABET, $length - 1) : '';
        foreach (str_split($this->randomizer->shuffleBytes(self::ALPHABET)) as $first) {
            $row = ['recipient' => '_'.$first.$suffix.'@'.$domain, 'expires_at' => $expiresAt];
            if ($checks->insertOrIgnore($row)) {
                return $row;
            }
        }

        abort(429);
    }

    public static function prune(): void
    {
        DB::table('mailbox_domain_checks')->where('expires_at', '<=', now('UTC'))->delete();
    }
}
