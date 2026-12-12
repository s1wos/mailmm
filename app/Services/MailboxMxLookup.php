<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;

final class MailboxMxLookup
{
    /** @return array{status: string, records: list<array{priority: int, target: string}>}|null */
    public function check(string $domain): ?array
    {
        // The system resolver has no per-query deadline. Keep the worker's wait bounded.
        $php = (new PhpExecutableFinder)->find(false);
        if ($php === false) {
            return null;
        }
        $lookup = <<<'PHP'
            $records = @dns_get_record($argv[1], DNS_MX);
            if ($records === false) exit(1);
            echo json_encode($records, JSON_THROW_ON_ERROR);
            PHP;
        try {
            $process = Process::timeout(5)->run([$php, '-r', $lookup, '--', $domain.'.']);
        } catch (RuntimeException) {
            return null;
        }
        $answers = $process->successful() ? json_decode($process->output(), true) : null;
        if (! is_array($answers)) {
            return null;
        }

        $records = [];
        foreach ($answers as $answer) {
            if (($answer['type'] ?? null) !== 'MX') {
                continue;
            }
            if (! is_int($answer['pri'] ?? null) || ! is_string($answer['target'] ?? null)) {
                return null;
            }
            $target = strtolower(rtrim($answer['target'], '.'));
            $records[] = ['priority' => $answer['pri'], 'target' => $target === '' ? '.' : $target];
        }
        usort($records, fn ($a, $b) => $a['priority'] <=> $b['priority']);
        $targets = array_column($records, 'target');
        $expected = strtolower(rtrim(config('mailbox.mx_host'), '.'));
        $status = match (true) {
            $records === [] => 'missing',
            $records === [['priority' => 0, 'target' => '.']] => 'null_mx',
            in_array('.', $targets, true) => 'invalid',
            in_array($expected, $targets, true) => 'matched',
            default => 'different',
        };

        return ['status' => $status, 'records' => $records];
    }
}
