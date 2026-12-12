<?php

namespace Tests\Feature;

use App\Models\MailboxDomain;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PanelDomainMxTest extends TestCase
{
    use RefreshDatabase;

    private function path(MailboxDomain $domain): string
    {
        return '/admin/settings/domains/'.$domain->id.'/mx';
    }

    public function test_only_an_admin_can_query_an_existing_domain(): void
    {
        Process::fake();
        $path = $this->path(MailboxDomain::sole());
        $this->postJson($path)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($path)->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->postJson($path, [], ['X-Panel-User' => '0'])->assertConflict();
        $this->postJson('/admin/settings/domains/999999/mx')->assertNotFound();
        $this->postJson('/admin/settings/domains/other.test/mx')->assertNotFound();
        Process::assertNothingRan();
    }

    public function test_an_mx_lookup_uses_the_stored_absolute_name_and_leaves_issuance_disabled(): void
    {
        config(['mailbox.mx_host' => 'Mx.Example.Test.']);
        Process::fake(fn () => Process::result(json_encode([
            ['type' => 'MX', 'pri' => 30, 'target' => 'BACKUP.example.test'],
            ['type' => 'MX', 'pri' => 10, 'target' => 'MX.example.test.'],
        ])));
        $domain = MailboxDomain::create(['name' => 'Receive.Test.']);
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson($this->path($domain), ['name' => 'other.test', 'issuance_enabled' => true])
            ->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
            ->assertExactJson(['status' => 'matched', 'records' => [
                ['priority' => 10, 'target' => 'mx.example.test'],
                ['priority' => 30, 'target' => 'backup.example.test'],
            ]]);
        Process::assertRan(fn (PendingProcess $process) => $process->timeout === 5
            && str_contains($process->command[2], 'DNS_MX')
            && array_slice($process->command, 3) === ['--', 'receive.test.']);
        $this->assertFalse($domain->fresh()->issuance_enabled);
        $this->assertDatabaseCount('emails', 0);
    }

    #[DataProvider('answers')]
    public function test_reports_mx_status_without_claiming_delivery(array $records, string $status): void
    {
        config(['mailbox.mx_host' => 'mx.example.test']);
        Process::fake(fn () => Process::result(json_encode($records)));
        $response = $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson($this->path(MailboxDomain::sole()))
            ->assertOk()->assertJsonPath('status', $status);
        if ($status === 'null_mx') {
            $response->assertJsonPath('records', [['priority' => 0, 'target' => '.']]);
        }
    }

    public static function answers(): iterable
    {
        $root = ['type' => 'MX', 'pri' => 0, 'target' => '.'];
        yield 'no MX' => [[], 'missing'];
        yield 'other host' => [[['type' => 'MX', 'pri' => 10, 'target' => 'other.test']], 'different'];
        yield 'null MX' => [[$root], 'null_mx'];
        yield 'empty root' => [[['type' => 'MX', 'pri' => 0, 'target' => '']], 'null_mx'];
        yield 'root with pref' => [[['type' => 'MX', 'pri' => 5, 'target' => '.']], 'invalid'];
        yield 'mixed null MX' => [[$root, ['type' => 'MX', 'pri' => 5, 'target' => 'mx.example.test']], 'invalid'];
    }

    public function test_failed_queries_do_not_leak_dns_errors_or_report_missing_records(): void
    {
        Process::fake(fn () => Process::result(errorOutput: 'internal diagnostics', exitCode: 1));
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson($this->path(MailboxDomain::sole()))
            ->assertServiceUnavailable()->assertExactJson(['code' => 'mx_lookup_failed']);
    }

    public function test_lookups_are_limited_per_admin_across_domains(): void
    {
        $this->freezeSecond();
        Process::fake(fn () => Process::result('[]'));
        $path = $this->path(MailboxDomain::sole());
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        for ($i = 0; $i < 6; $i++) {
            $this->postJson($path)->assertOk();
        }
        $other = MailboxDomain::create(['name' => 'other.test']);
        $this->postJson($this->path($other))->assertTooManyRequests()->assertHeader('Retry-After');
        Process::assertRanTimes(fn () => true, 6);
    }
}
