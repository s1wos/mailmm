<?php

namespace Tests\Feature;

use App\Http\Middleware\LimitRepeatedAction;
use App\Models\Email;
use App\Models\Message;
use App\Models\User;
use App\Services\PanelArchivePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanelSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Email $box;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(LimitRepeatedAction::class);
        config(['mailbox.search_enabled' => true]);
        $this->owner = User::factory()->create();
        $this->box = $this->owner->mailbox()->create(['email' => $this->owner->email]);
        $this->actingAs($this->owner);
    }

    private function letter(array $fields, ?Email $box = null): Message
    {
        $box ??= $this->box;

        return $box->messages()->create($fields + [
            'from' => 'sender@example.org', 'recipient' => $box->email, 'received_at' => now(),
        ]);
    }

    public function test_out_of_range_pages_return_the_last_page_link_with_and_without_a_cached_total(): void
    {
        $this->letter(['subject' => 'Receipt']);
        $url = '/admin?q=receipt&page='.PHP_INT_MAX;

        for ($request = 0; $request < 2; $request++) {
            $this->getJson($url)->assertOk()
                ->assertJsonPath('messages.data', [])
                ->assertJsonPath('messages.current_page', PHP_INT_MAX)
                ->assertJsonPath('messages.last_page', 1)
                ->assertJsonPath('messages.total', 1)
                ->assertJsonPath('messages.prev_page_url', '/admin?q=receipt')
                ->assertJsonPath('messages.next_page_url', null);
        }
    }

    public function test_only_retained_inbox_matches_contribute_to_results_count_and_expiry(): void
    {
        $this->travelTo(now()->startOfSecond());
        $subject = $this->letter(['subject' => 'Receipt !_50%', 'received_at' => now()->subDay()]);
        $sender = $this->letter(['from_name' => 'Bookshop RECEIPT']);
        $address = $this->letter(['from' => 'receipt@example.org']);
        $this->letter(['subject' => 'Receipt', 'is_pending' => true]);
        $this->letter(['from_name' => 'Receipt', 'received_at' => now()->subDays(Message::RETENTION_DAYS)]);
        $other = User::factory()->create();
        $this->letter(['from' => 'receipt@example.org'], $other->mailbox()->create(['email' => $other->email]));
        $this->letter(['subject' => 'ordinary', 'received_at' => now()->subDays(3)]);

        $results = $this->getJson('/admin?q=%20receipt%20')->assertOk()
            ->assertJsonPath('q', 'receipt')->assertJsonPath('messages.total', 3)
            ->assertJsonPath('messages.data.1.from_name', 'Bookshop RECEIPT')
            ->assertJsonPath('nextExpiryAt', Message::expiresAt($subject->received_at)->toISOString());
        $this->assertSame([$address->id, $sender->id, $subject->id], array_column($results->json('messages.data'), 'id'));
        foreach (['%', '_', '!', '!_50%'] as $literal) {
            $this->getJson('/admin?q='.rawurlencode($literal))->assertOk()
                ->assertJsonPath('messages.total', 1)->assertJsonPath('messages.data.0.id', $subject->id);
        }
        $this->getJson('/admin?q=nothing')->assertJsonPath('messages.total', 0)->assertJsonPath('nextExpiryAt', null);
        $this->getJson('/admin?q=%20%20')->assertJsonPath('messages.total', 4)->assertJsonPath('q', '');
        $this->box->update(['closed_at' => now()]);
        $this->getJson('/admin?q=receipt')->assertJsonPath('messages.total', 0);
    }

    public function test_search_cursors_and_return_links_follow_the_owner_query_version_and_folder(): void
    {
        $oldest = $this->letter(['from_name' => 'Shop', 'received_at' => now()->subDay()]);
        for ($i = 0; $i < 25; $i++) {
            $this->letter(['subject' => 'Shop receipt']);
        }
        $this->letter(['subject' => 'Unrelated']);
        $url = '/admin?q=shop';
        $first = $this->getJson($url)->assertJsonCount(25, 'messages.data')->assertJsonPath('messages.total', 26);
        $next = $first->json('messages.next_page_url');
        $second = $this->getJson($next)->assertOk()->assertJsonCount(1, 'messages.data')
            ->assertJsonPath('messages.data.0.id', $oldest->id)->assertJsonPath('listQuery.page', 2);
        $link = route('panel.message', ['message' => $oldest->id] + $second->json('listQuery'), false);
        $this->getJson($link)->assertJsonPath('backUrl', $next);
        $this->getJson($url.'&page=2')->assertJsonPath('messages.data.0.id', $oldest->id);
        $this->getJson(str_replace('q=shop', 'q=unrelated', $next))->assertJsonPath('messages.current_page', 1)
            ->assertJsonPath('messages.total', 1)->assertJsonMissingPath('listQuery.cursor');
        $other = User::factory()->create();
        $this->letter(['subject' => 'Shop'], $other->mailbox()->create(['email' => $other->email]));
        $this->actingAs($other)->getJson($next)->assertJsonPath('messages.current_page', 1)->assertJsonPath('messages.total', 1);
        $this->actingAs($this->owner);
        config(['mailbox.search_cursor_version' => '2']);
        $updated = $this->getJson($next)->assertJsonPath('messages.current_page', 1)->assertJsonMissingPath('listQuery.cursor');
        $next = $updated->json('messages.next_page_url');

        $move = $this->putJson("/api/messages/{$oldest->id}/trash", ['expected_reset_revision' => $first->json('reset_revision')])
            ->assertOk();
        $this->getJson($next)->assertJsonPath('messages.current_page', 1)->assertJsonPath('messages.total', 25);
        $this->getJson($next.'&folder=trash')->assertJsonPath('messages.total', 1)->assertJsonPath('messages.data.0.id', $oldest->id)
            ->assertJsonPath('q', '')->assertJsonMissingPath('listQuery.q')->assertJsonPath('messages.current_page', 1);
        $this->deleteJson("/api/messages/{$oldest->id}/trash", ['expected_reset_revision' => $move->json('reset_revision')])->assertOk();
        $this->getJson($url)->assertJsonPath('messages.total', 26);
        $this->getJson($url.'&page=2')->assertJsonPath('messages.data.0.id', $oldest->id);
    }

    public function test_expiry_reopens_the_first_search_page_with_a_fresh_count(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->letter(['subject' => 'Receipt', 'received_at' => now()->subDays(Message::RETENTION_DAYS)->addSecond()]);
        for ($i = 0; $i < 25; $i++) {
            $this->letter(['subject' => 'Receipt']);
        }
        $next = $this->getJson('/admin?q=receipt')->assertJsonPath('messages.total', 26)->json('messages.next_page_url');
        $this->travel(1)->second();
        $this->getJson($next)->assertJsonPath('messages.current_page', 1)->assertJsonPath('messages.total', 25)
            ->assertJsonPath('q', 'receipt')->assertJsonCount(25, 'messages.data');
    }

    public function test_first_pages_reuse_exact_search_totals_across_unrelated_deliveries(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        for ($i = 0; $i < 51; $i++) {
            $this->letter(['subject' => 'Receipt']);
        }
        foreach ([[$this->owner, '/admin?q=receipt'], [$admin, '/admin/archive?search=receipt']] as [$user, $url]) {
            $this->actingAs($user)->getJson($url)->assertJsonPath('messages.total', 51);
            $this->letter(['subject' => 'Newsletter']);
            DB::enableQueryLog();
            try {
                $this->getJson($url)->assertOk()->assertJsonCount(25, 'messages.data')->assertJsonPath('messages.total', 51);
                foreach (DB::getQueryLog() as $query) {
                    $this->assertDoesNotMatchRegularExpression('/\bcount\s*\(/i', $query['query']);
                }
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $this->letter(['subject' => 'Receipt']);
        DB::enableQueryLog();
        try {
            $this->getJson('/admin/archive?search=receipt')->assertJsonPath('messages.total', 52);
            $this->actingAs($this->owner)->getJson('/admin?q=receipt')->assertJsonPath('messages.total', 52);
            foreach (DB::getQueryLog() as $query) {
                // PostgreSQL sees this test's own uncommitted delivery. The two-connection archive test covers committed writers.
                if (DB::getDriverName() !== 'pgsql' && preg_match('/\bcount\s*\(/i', $query['query'])) {
                    $this->assertStringContainsString('archive_publication', $query['query']);
                }
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_small_first_page_reads_matches_once_and_derives_exact_expiry(): void
    {
        $oldest = $this->letter(['subject' => 'Receipt', 'received_at' => now()->subDays(2)]);
        $this->letter(['subject' => 'Receipt']);
        DB::enableQueryLog();
        try {
            $this->getJson('/admin?q=receipt')->assertOk()->assertJsonPath('messages.total', 2)
                ->assertJsonPath('nextExpiryAt', Message::expiresAt($oldest->received_at)->toISOString());
            foreach (DB::getQueryLog() as $query) {
                $this->assertDoesNotMatchRegularExpression('/\bcount\s*\(/i', $query['query']);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_edit_or_delete_outside_the_cursor_window_refreshes_the_archive_total(): void
    {
        $oldest = $this->letter(['subject' => 'Receipt', 'received_at' => now()->subDays(3)]);
        $secondOldest = $this->letter(['subject' => 'Receipt', 'received_at' => now()->subDays(2)]);
        for ($i = 0; $i < 51; $i++) {
            $this->letter(['subject' => 'Receipt']);
        }
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $next = $this->getJson('/admin/archive?search=receipt')->assertJsonPath('messages.total', 53)->json('messages.next_page_url');
        $oldest->update(['subject' => 'Newsletter']);
        $this->getJson($next)->assertJsonPath('messages.total', 52)->assertJsonCount(25, 'messages.data')
            ->assertJsonPath('nextExpiryAt', Message::expiresAt($secondOldest->received_at)->toISOString());
        $secondOldest->delete();
        $this->getJson($next)->assertJsonPath('messages.total', 51)->assertJsonCount(25, 'messages.data');
    }

    public function test_an_unfiltered_cursor_restarts_after_the_owner_replaces_the_mailbox(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->letter(['subject' => 'Old mailbox']);
        }
        $next = $this->getJson('/admin')->assertJsonPath('messages.total', 26)->json('messages.next_page_url');
        $this->box->update(['owner_user_id' => null]);
        $box = $this->owner->mailbox()->create(['email' => 'replacement@example.org']);
        $new = $this->letter(['subject' => 'Replacement mailbox'], $box);
        $this->getJson($next)->assertJsonPath('messages.total', 1)->assertJsonPath('messages.current_page', 1)
            ->assertJsonPath('messages.data.0.id', $new->id);
    }

    public function test_archive_pages_remain_readable_if_the_summary_cache_is_unavailable(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->letter(['subject' => 'Receipt']);
        }
        config(['database.connections.unavailable_cache' => DB::connection()->getConfig(), 'cache.default' => 'unavailable',
            'cache.stores.unavailable' => ['driver' => 'database', 'connection' => 'unavailable_cache', 'table' => 'unavailable_archive_cache']]);
        $first = PanelArchivePage::for($this->owner, '', 1, null, search: 'Receipt');
        self::assertSame(26, $first['messages']['total']);
        parse_str(parse_url($first['messages']['next_page_url'], PHP_URL_QUERY), $link);
        $second = PanelArchivePage::for($this->owner, '', 2, $link['cursor'], search: 'Receipt');
        self::assertCount(1, $second['messages']['data']);
        self::assertSame(26, $second['messages']['total']);
    }

    public function test_pruning_previously_expired_mail_keeps_the_current_archive_total(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->letter(['received_at' => now()->subDays(Message::RETENTION_DAYS)->subSecond()]);
        Message::create(['from' => 'guest@example.test', 'recipient' => 'guest@example.org',
            'received_at' => now()->subDays(Message::RETENTION_DAYS)]);
        for ($i = 0; $i < 26; $i++) {
            $this->letter(['subject' => 'Receipt']);
        }
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson('/admin/archive')->assertJsonPath('messages.total', 26);
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertSame(26, Message::count());
        DB::enableQueryLog();
        try {
            $this->getJson('/admin/archive')->assertJsonPath('messages.total', 26);
            foreach (DB::getQueryLog() as $query) {
                $this->assertDoesNotMatchRegularExpression('/\bcount\s*\(/i', $query['query']);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_pending_delivery_does_not_change_an_existing_search_snapshot(): void
    {
        $now = now()->startOfSecond();
        $pending = $this->letter(['subject' => 'Shop', 'received_at' => $now->copy()->subSeconds(59), 'is_pending' => true]);
        $ids = [];
        for ($i = 0; $i < 51; $i++) {
            $ids[] = $this->letter(['subject' => 'Shop', 'received_at' => $now->copy()->subSeconds(2 * $i)])->id;
        }
        Message::whereKey($ids[29])->toBase()->update(['inbox_revision' => null]);
        Message::whereKey($ids[30])->toBase()->update(['inbox_revision' => 0]);

        $next = $this->getJson('/admin?q=Shop')->assertJsonPath('messages.total', 51)->json('messages.next_page_url');
        $pending->update(['is_pending' => false]);
        $second = $this->getJson($next)->assertJsonPath('messages.total', 51);
        self::assertSame(array_slice($ids, 25, 25), array_column($second->json('messages.data'), 'id'));
        $this->getJson($second->json('messages.next_page_url'))->assertJsonPath('messages.total', 51)
            ->assertJsonCount(1, 'messages.data')->assertJsonPath('messages.data.0.id', $ids[50]);
        $this->getJson('/admin?q=Shop')->assertJsonPath('messages.total', 52);
    }

    public function test_search_cursor_distinguishes_queries_that_only_php_maps_to_the_same_lowercase(): void
    {
        for ($i = 0; $i < 26; $i++) {
            $this->letter(['subject' => 'İ']);
        }
        $first = $this->getJson('/admin?q='.rawurlencode('İ'))->assertJsonPath('messages.total', 26);
        parse_str(parse_url($first->json('messages.next_page_url'), PHP_URL_QUERY), $query);
        $query['q'] = "i\u{0307}";

        $this->getJson('/admin?'.http_build_query($query))->assertJsonPath('messages.current_page', 1)
            ->assertJsonPath('messages.total', 0)->assertJsonMissingPath('listQuery.cursor');
    }

    public function test_the_rollout_switch_and_admin_recipient_filter_are_independent(): void
    {
        $this->letter(['subject' => 'One']);
        $this->letter(['subject' => 'Two']);
        $this->getJson('/admin?q[]=bad')->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson('/admin?q='.str_repeat('x', 201))->assertUnprocessable();
        config(['mailbox.search_enabled' => false]);
        $this->getJson('/admin?q=One')->assertJsonPath('q', '')->assertJsonPath('searchEnabled', false)
            ->assertJsonPath('messages.total', 2);
        config(['mailbox.search_enabled' => true]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson('/admin/archive?q=missing&recipient='.rawurlencode($this->owner->email))
            ->assertJsonPath('messages.total', 2)->assertJsonPath('listQuery.recipient', $this->owner->email)
            ->assertJsonMissingPath('listQuery.q')->assertJsonPath('searchEnabled', false);
    }

    public function test_postgres_matches_cyrillic_case_in_subject_and_display_name(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL ILIKE uses the database locale for Cyrillic.');
        }
        $letter = $this->letter(['subject' => 'Электронный ЧЕК за ноябрь', 'from_name' => 'Книжный магазин']);
        foreach (['чек', 'МАГАЗИН', 'EXAMPLE.ORG'] as $term) {
            $this->getJson('/admin?q='.rawurlencode($term))->assertOk()->assertJsonPath('messages.data.0.id', $letter->id);
        }
    }

    public function test_admin_archive_matches_literal_subject_word_prefixes_and_recipient_prefixes_across_mailboxes(): void
    {
        $subject = $this->letter(['subject' => 'Sale!_% today']);
        $other = User::factory()->create();
        $otherBox = $other->mailbox()->create(['email' => $other->email]);
        $recipient = $this->letter(['recipient' => 'sale!_%@example.org'], $otherBox);
        $both = $this->letter(['recipient' => 'sale!_%2@example.org', 'subject' => 'SALE!_%']);
        $later = $this->letter(['subject' => 'Re: Sale!_%']);
        $this->letter(['subject' => 'Presale!_%', 'from' => 'sale!_%@example.org', 'recipient' => 'resale!_%@example.org']);
        $this->letter(['subject' => 'Sale!X%']);
        $this->letter(['subject' => 'Sale!_X']);
        $this->letter(['subject' => 'Sale!_%', 'is_pending' => true]);
        $this->letter(['recipient' => 'sale!_%@expired.test', 'received_at' => now()->subDays(Message::RETENTION_DAYS)]);

        config(['mailbox.search_enabled' => false]);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $results = $this->getJson('/admin/archive?search='.rawurlencode('  sALE!_%  ').'&q=other')->assertOk()
            ->assertJsonPath('listQuery.search', 'sALE!_%')->assertJsonMissingPath('listQuery.q')
            ->assertJsonPath('messages.total', 4);
        self::assertEqualsCanonicalizing([$subject->id, $recipient->id, $both->id, $later->id], array_column($results->json('messages.data'), 'id'));
    }

    public function test_two_characters_find_a_later_cyrillic_word_in_the_full_subject_and_survive_opening_a_letter(): void
    {
        $letter = $this->letter(['subject' => str_repeat('а', 260).' — «Пароль подтверждён»']);
        $this->letter(['subject' => 'Запасной ключ']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));

        foreach (['па', 'пароль под'] as $term) {
            $url = '/admin/archive?search='.rawurlencode($term);
            $this->getJson($url)->assertOk()->assertJsonPath('messages.total', 1)->assertJsonPath('messages.data.0.id', $letter->id);
            $this->getJson("/admin/messages/{$letter->id}?search=".rawurlencode($term))->assertOk()->assertJsonPath('backUrl', $url);
        }
    }

    public function test_admin_archive_prefix_validation_and_exact_recipient_precedence(): void
    {
        $longPrefix = str_repeat('ё', 254);
        $exact = $this->letter(['recipient' => 'abc@example.org', 'subject' => $longPrefix.' декабрь']);
        $this->letter(['recipient' => 'abcd@example.org', 'subject' => 'abc@example.org']);
        $this->getJson('/admin?search[]=ignored')->assertOk()->assertJsonPath('messages.total', 2)->assertJsonMissingPath('listQuery.search');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach (['search=a', 'search='.rawurlencode('С'), 'search[]=bad', 'search='.str_repeat('a', 255)] as $invalid) {
            $this->getJson('/admin/archive?'.$invalid)->assertUnprocessable()->assertJsonValidationErrors('search');
        }
        $this->getJson('/admin/archive?search='.rawurlencode($longPrefix))->assertOk()
            ->assertJsonPath('messages.total', 1)->assertJsonPath('messages.data.0.id', $exact->id);
        $this->getJson('/admin/archive?search=%20%20')->assertOk()->assertJsonPath('messages.total', 2)->assertJsonMissingPath('listQuery.search');
        $this->getJson('/admin/archive?recipient=abc%40example.org&search=x')->assertOk()->assertJsonPath('messages.total', 1)
            ->assertJsonPath('messages.data.0.id', $exact->id)->assertJsonPath('listQuery.recipient', 'abc@example.org')
            ->assertJsonMissingPath('listQuery.search');
        $this->getJson("/admin/messages/{$exact->id}?recipient=abc%40example.org&search=abcd")->assertOk()
            ->assertJsonPath('backUrl', '/admin/archive?recipient=abc%40example.org');
    }

    public function test_admin_archive_prefix_cursors_and_message_return_links_preserve_the_applied_search(): void
    {
        $oldest = $this->letter(['subject' => 'Invoices', 'received_at' => now()->subDay()]);
        for ($i = 0; $i < 25; $i++) {
            $this->letter(['subject' => 'Invoice']);
        }
        $this->letter(['subject' => 'Receipt', 'recipient' => 'inv@example.org']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $next = $this->getJson('/admin/archive?search=Invoice')->assertJsonPath('messages.total', 26)->json('messages.next_page_url');
        $second = $this->getJson($next)->assertOk()->assertJsonCount(1, 'messages.data')->assertJsonPath('messages.data.0.id', $oldest->id)
            ->assertJsonPath('listQuery.page', 2)->assertJsonPath('listQuery.search', 'Invoice');
        $link = route('panel.message', ['message' => $oldest->id] + $second->json('listQuery'), false);
        $this->getJson($link)->assertJsonPath('backUrl', $next);
        $this->getJson(str_replace('search=Invoice', 'search=Receipt', $next))->assertJsonPath('messages.current_page', 1)
            ->assertJsonPath('messages.total', 1)->assertJsonMissingPath('listQuery.cursor');
        $this->getJson(str_replace('search=Invoice', 'recipient=Invoice', $next))->assertJsonPath('messages.current_page', 1)
            ->assertJsonPath('messages.total', 0)->assertJsonMissingPath('listQuery.cursor');
    }

    public function test_admin_archive_postgres_matches_cyrillic_case_in_both_prefixes(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL lower() uses the database locale for Cyrillic.');
        }
        $this->letter(['subject' => 'Отчёт готов']);
        $this->letter(['recipient' => 'отчёты@example.org']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson('/admin/archive?search='.rawurlencode('ОТЧЁ'))->assertOk()->assertJsonPath('messages.total', 2);
    }

    public function test_cold_postgres_admin_search_reads_its_prefix_matches_once_for_rows_and_totals(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Exercises the PostgreSQL archive prefix query.');
        }
        $this->travelTo(now()->startOfSecond());
        $oldest = $this->letter(['subject' => 'Receipt Rarefind', 'received_at' => now()->subDay()]);
        for ($i = 0; $i < 25; $i++) {
            $this->letter(['subject' => 'Receipt']);
        }
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        foreach (['absent' => 0, 'rarefind' => 1, 'receipt' => 26] as $search => $total) {
            DB::enableQueryLog();
            try {
                $response = $this->getJson("/admin/archive?search=$search")->assertOk()
                    ->assertJsonPath('messages.total', $total)->assertJsonCount(min(25, $total), 'messages.data')
                    ->assertJsonPath('nextExpiryAt', $total ? Message::expiresAt($oldest->received_at)->toISOString() : null);
                $filtered = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'archive_word_prefixes'));
                self::assertCount(1, $filtered);
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        }
        $this->getJson($response->json('messages.next_page_url'))->assertJsonPath('messages.data.0.id', $oldest->id);
    }
}
