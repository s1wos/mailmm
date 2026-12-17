<?php

namespace Tests\Feature;

use App\Events\NewMessageReceived;
use App\Models\Email;
use App\Models\MailboxDomain;
use App\Models\Message;
use App\Models\User;
use App\Services\MailImageUrl;
use App\Services\MailParserService;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class MailDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private const RAW = "Received: by mx.example.test id ABCDEF\r\n"
        ."From: Sender <sender@example.org>\r\nTo: other@mail.test\r\n"
        ."Date: Wed, 1 Jan 1997 00:00:00 +0000\r\nMessage-ID: <reused@example.org>\r\n"
        ."Subject: =?utf-8?B?0J/RgNC40LLQtdGC?=\r\nMIME-Version: 1.0\r\n"
        ."Content-Type: multipart/mixed; boundary=outer\r\n\r\n"
        ."--outer\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n"
        ."<html><head><style>body{color:red}</style></head><body><p>Hello &amp; welcome!</p><p>Second line.</p></body></html>\r\n"
        ."--outer\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=sample.bin\r\n"
        ."Content-Transfer-Encoding: base64\r\n\r\nAP8=\r\n"
        ."--outer\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=sample.bin\r\n"
        ."Content-Transfer-Encoding: base64\r\n\r\nYg==\r\n--outer--\r\n";

    private const TRACE = "Received: from sender.example.org (sender.example.org [192.0.2.12])\r\n"
        ."\tby mx.mail.test (Postfix) with ESMTP id 4321ABC123\r\n"
        ."\tfor <guest@mail.test>; Sun, 8 Nov 2026 23:04:05 +0500 (+05)\r\n";

    protected function setUp(): void
    {
        parent::setUp();
        MailboxDomain::updateOrCreate(['name' => 'mail.test'], ['issuance_enabled' => true]);
        config(['mailbox.mx_host' => 'mx.mail.test', 'mailbox.max_message_bytes' => 10 * 1024 * 1024]);
        ParallelTesting::resolveTokenUsing(fn () => 'mail_'.getmypid());
        Storage::fake('local');
        Storage::fake('public');
        $this->travelTo(now()->startOfSecond());
    }

    private function deliver(string $recipient, string $raw = self::RAW, bool $postfix = false, ?int &$bytesRead = null): int
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $raw);
        rewind($stream);
        $arguments = ['command' => 'mail:parse', '--recipient' => $recipient];
        if ($postfix) {
            $arguments['--postfix'] = true;
        }
        $input = new ArrayInput($arguments);
        $input->setStream($stream);
        try {
            return app(Kernel::class)->handle($input, new BufferedOutput);
        } finally {
            $bytesRead = ftell($stream);
            fclose($stream);
        }
    }

    public function test_queued_mail_is_assigned_only_to_an_address_already_open_when_postfix_accepted_it(): void
    {
        Event::fake([NewMessageReceived::class]);
        $this->travelTo('2026-11-08 18:04:04 UTC');
        $old = Email::create(['email' => 'old@mail.test', 'expires_at' => now()->addSeconds(3)]);
        $closed = Email::create(['email' => 'closed@mail.test', 'closed_at' => now()]);
        $this->travel(1)->second();
        $ambiguous = Email::create(['email' => 'same-second@mail.test']);
        $this->travel(1)->day();
        $new = Email::create(['email' => 'new@mail.test']);
        $raw = self::TRACE.self::RAW;
        foreach ([$old, $closed, $ambiguous, $new] as $mailbox) {
            self::assertSame(0, $this->deliver($mailbox->email, $raw, postfix: true));
        }
        $letter = Message::where('email_id', $old->id)->sole();
        self::assertSame('2026-11-08 18:04:05', $letter->received_at->utc()->toDateTimeString());
        self::assertEqualsCanonicalizing([$new->email, $closed->email, $ambiguous->email], Message::whereNull('email_id')->pluck('recipient')->all());
        Event::assertNotDispatched(NewMessageReceived::class);

        self::assertSame(0, $this->deliver($new->email, self::TRACE."From: sender@example.org\n\nDirect"));
        self::assertTrue(now()->equalTo(Message::where('email_id', $new->id)->sole()->received_at));
    }

    public function test_domain_check_recipients_cannot_be_issued_and_are_searchable_in_the_archive(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $longDomain = str_repeat(str_repeat('a', 63).'.', 3).str_repeat('b', 60);
        MailboxDomain::create(['name' => $longDomain, 'issuance_enabled' => false]);
        foreach (['mail.test' => '_abc234', $longDomain => '_'] as $domain => $name) {
            $recipient = $name.'@'.$domain;
            $this->postJson('/admin/mailboxes', [
                'request_id' => (string) Str::uuid(), 'domain' => $domain, 'local_part' => $name,
            ])->assertUnprocessable()->assertJsonValidationErrors('local_part');
            self::assertSame(0, $this->deliver($recipient, "From: sender@example.test\r\n\r\nDelivery check"));
            $letter = Message::where('recipient', $recipient)->sole();
            self::assertNull($letter->email_id);
            $this->getJson('/admin/archive?recipient='.rawurlencode($recipient))
                ->assertOk()->assertJsonPath('messages.total', 1)->assertJsonPath('messages.data.0.id', $letter->id);
        }
    }

    public function test_archive_retains_the_complete_original_and_removes_it_at_expiry(): void
    {
        $raw = self::TRACE.self::RAW;
        self::assertSame(0, $this->deliver('archive@mail.test', str_replace("\r\n", "\n", $raw), postfix: true));
        $message = Message::sole();
        self::assertTrue($message->hasOriginal());
        self::assertSame($raw, Storage::disk('local')->get($message->raw_path));
        self::assertSame(hash('sha256', $raw), $message->raw_sha256);
        self::assertSame(strlen($raw), $message->raw_size);
        self::assertFalse((new Message)->hasOriginal());
        $this->travelTo(Message::expiresAt($message->received_at));
        $this->artisan('mail:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing($message->raw_path);
    }

    public function test_bcc_and_retried_queue_deliveries_stay_with_the_full_address_after_issuance_stops(): void
    {
        Event::fake([NewMessageReceived::class]);
        $this->travelTo('2026-11-08 18:03:00 UTC');
        $secondDomain = MailboxDomain::create(['name' => 'second.test', 'issuance_enabled' => true]);
        $first = Email::create(['email' => 'guest@mail.test']);
        $second = Email::create(['email' => 'guest@second.test']);
        $this->travel(2)->minutes();
        $secondDomain->update(['issuance_enabled' => false]);

        foreach ([$first, $second, $second] as $box) {
            self::assertSame(0, $this->deliver($box->email, self::TRACE.self::RAW, postfix: true));
            self::assertEquals($box->id, Message::where('recipient', $box->email)->sole()->email_id);
        }
        self::assertSame(2, Message::count());
        self::assertSame(67, $this->deliver('guest@unknown.second.test'));
    }

    public function test_unavailable_domain_catalog_defers_the_envelope_decision(): void
    {
        $connection = config('database.default');
        config(['database.default' => 'unavailable']);
        try {
            self::assertSame(75, $this->deliver('guest@new.test'));
        } finally {
            config(['database.default' => $connection]);
        }
    }

    public function test_postfix_mode_defers_on_untrusted_or_invalid_first_trace(): void
    {
        $this->travelTo('2026-11-09 00:00:00 UTC');
        foreach ([
            self::RAW,
            str_replace('mx.mail.test', 'foreign.example.org', self::TRACE).self::TRACE.self::RAW,
            "From: spoof@example.org\r\n".self::TRACE.self::RAW,
            str_replace('8 Nov', '38 Nov', self::TRACE).self::RAW,
            str_replace('2026', '2027', self::TRACE).self::RAW,
            str_replace('4321ABC123', '3Pt2mN2VXxznjll', self::TRACE).self::RAW,
        ] as $raw) {
            self::assertSame(75, $this->deliver('guest@mail.test', $raw, postfix: true));
        }
        self::assertSame(0, Message::count());
    }

    public function test_a_renamed_mx_can_drain_its_own_preserved_spool(): void
    {
        $this->travelTo('2026-11-09 00:00:00 UTC');
        config(['mailbox.mx_host' => 'replacement.mail.test', 'mailbox.previous_mx_hosts' => ['mx.mail.test']]);
        self::assertSame(0, $this->deliver('guest@mail.test', self::TRACE.self::RAW, postfix: true));
        self::assertSame('2026-11-08 18:04:05', Message::sole()->received_at->utc()->toDateTimeString());
        $otherTrace = str_replace('mx.mail.test', 'unrelated.example.test', self::TRACE);
        self::assertSame(75, $this->deliver('guest@mail.test', $otherTrace.self::TRACE.self::RAW, postfix: true));
        self::assertSame(1, Message::count());
    }

    public function test_a_lower_intake_limit_still_delivers_mail_from_the_preserved_spool(): void
    {
        $this->travelTo('2026-11-09 00:00:00 UTC');
        $raw = self::TRACE.self::RAW;
        config(['mailbox.max_message_bytes' => strlen($raw) - 100]);

        self::assertSame(65, $this->deliver('archive@mail.test', $raw));
        self::assertSame(0, $this->deliver('archive@mail.test', $raw, postfix: true));
        $delivered = Message::query()->retained()->sole();
        self::assertSame('2026-11-08 18:04:05', $delivered->received_at->utc()->toDateTimeString());
        self::assertSame('b', Storage::disk('local')->get($delivered->attachments[1]['path']));
    }

    public function test_an_invalid_new_intake_limit_preserves_queued_delivery(): void
    {
        $this->travelTo('2026-11-09 00:00:00 UTC');
        config(['mailbox.max_message_bytes' => '0']);

        self::assertSame(75, $this->deliver('archive@mail.test'));
        self::assertSame(0, $this->deliver('archive@mail.test', self::TRACE.self::RAW, postfix: true));
        self::assertSame('b', Storage::disk('local')->get(Message::sole()->attachments[1]['path']));
    }

    public function test_intake_preflight_validates_and_prints_the_postfix_limit(): void
    {
        foreach (['0', '-1', '10bytes', '', (string) PHP_INT_MAX] as $invalid) {
            config(['mailbox.max_message_bytes' => $invalid]);
            $this->artisan('mail:parse --check-limit')->assertFailed();
            self::assertSame(75, $this->deliver('archive@mail.test'));
        }
        config(['mailbox.max_message_bytes' => '001024']);
        $this->artisan('mail:parse --check-limit')->expectsOutput('1024')->assertSuccessful();
        $this->artisan('mail:parse --check-limit --postfix')->expectsOutput('1024')->assertSuccessful();
    }

    public function test_postfix_long_queue_id_distinguishes_mailbox_creation_within_the_same_second(): void
    {
        Event::fake([NewMessageReceived::class]);
        $raw = str_replace(
            ['4321ABC123', 'Sun, 8 Nov 2026 23:04:05 +0500 (+05)'],
            ['3Pt2mN2VXxznjll', 'Sun, 20 Mar 2011 14:31:47 +0000 (UTC)'],
            self::TRACE
        ).self::RAW;
        $this->travelTo('2011-03-20 14:31:48.200000 UTC');
        $early = Email::create(['email' => 'early@mail.test']);
        $this->travelTo('2011-03-20 14:31:48.400000 UTC');
        $late = Email::create(['email' => 'late@mail.test']);
        self::assertSame(0, $this->deliver($early->email, $raw, postfix: true));
        self::assertSame(0, $this->deliver($late->email, $raw, postfix: true));
        $message = Message::where('email_id', $early->id)->sole();
        self::assertSame('2011-03-20 14:31:48.353025', $message->received_at->format('Y-m-d H:i:s.u'));
        self::assertSame($late->email, Message::whereNull('email_id')->sole()->recipient);
    }

    public function test_delayed_postfix_mail_expires_365_days_after_smtp_acceptance(): void
    {
        $this->travelTo('2027-11-08 18:04:05 UTC');
        self::assertSame(0, $this->deliver('archive@mail.test', self::TRACE.self::RAW, postfix: true));
        self::assertSame(0, Message::count());
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_delayed_permanent_delivery_still_uses_the_mailbox_open_at_smtp_acceptance(): void
    {
        $this->travelTo('2026-11-08 18:04:00 UTC');
        $owner = User::factory()->create();
        $box = $owner->mailbox()->create(['email' => 'long-lived@mail.test']);
        $this->travelTo('2028-11-08 18:04:05 UTC');
        $later = User::factory()->create()->mailbox()->create(['email' => 'later@mail.test']);
        Message::created(function () {
            // The scheduler can run after the manifest is committed but before its files are saved.
            $this->artisan('mail:prune')->assertSuccessful();
        });
        foreach ([$box, $later] as $recipient) {
            self::assertSame(0, $this->deliver($recipient->email, self::TRACE.self::RAW, postfix: true));
        }
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertSame($box->id, Message::retained()->sole()->email_id);
        Storage::disk('local')->assertExists(Message::sole()->raw_path);
    }

    public function test_losing_a_pending_manifest_defers_delivery_instead_of_confirming_it(): void
    {
        $box = User::factory()->create()->mailbox()->create(['email' => 'pending@mail.test']);
        Message::created(fn (Message $pending) => Message::whereKey($pending->id)->delete());
        self::assertSame(75, $this->deliver($box->email));
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_permanent_original_attachments_and_inbox_survive_years_of_pruning(): void
    {
        $owner = User::factory()->create();
        $box = $owner->mailbox()->create(['email' => 'owner@mail.test']);
        self::assertSame(0, $this->deliver($box->email));
        $letter = $box->messages()->sole();
        $this->travel(5)->years();
        $this->artisan('mail:prune')->assertSuccessful();
        $this->assertModelExists($letter);
        self::assertSame(self::RAW, Storage::disk('local')->get($letter->raw_path));
        $this->actingAs($owner)->getJson('/api/messages')->assertOk()
            ->assertJsonPath('data.0.id', $letter->id)->assertJsonPath('data.0.expires_at', null);
        $this->getJson("/api/messages/$letter->id")->assertOk()->assertJsonPath('data.expires_at', null);
        $this->get("/api/messages/$letter->id/attachments/0")->assertDownload('sample.bin')->assertStreamedContent("\0\xff");
        $this->getJson('/admin')->assertJsonPath('messages.total', 1)->assertJsonPath('nextExpiryAt', null);
        $this->actingAs(User::factory()->create(['is_admin' => true]))->getJson('/admin')
            ->assertJsonPath('recentMessages.0.id', $letter->id)->assertJsonPath('recentMessages.0.expires_at', null);
        $this->getJson("/admin/messages/$letter->id")->assertOk()->assertJsonPath('letter.expires_at', null);
    }

    public function test_pruning_keeps_the_ownership_of_queued_mail_after_expiration_or_closure(): void
    {
        $this->travelTo('2026-11-08 18:04:00 UTC');
        $expired = Email::create(['email' => 'expired@mail.test', 'expires_at' => now()->addMinute()]);
        $closed = Email::create(['email' => 'closed@mail.test', 'expires_at' => now()->addDay()]);
        $this->travel(1)->minute();
        $closed->update(['closed_at' => now()]);
        $this->travel(364)->days();
        $this->artisan('mail:prune')->assertSuccessful();
        foreach ([$expired, $closed] as $mailbox) {
            self::assertSame(0, $this->deliver($mailbox->email, self::TRACE.self::RAW, postfix: true));
            self::assertEquals($mailbox->id, Message::where('recipient', $mailbox->email)->sole()->email_id);
        }
        $this->travel(1)->day();
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertSame(0, Message::count());
        self::assertSame(0, Email::count());
    }

    public function test_legacy_html_only_mail_is_readable_in_the_api_and_panel(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $box = $owner->mailbox()->create(['email' => $owner->email]);
        $html = '<style>private-style</style><p>Receipt &amp; details</p><p>Open <a href="https://example.test/order">order</a></p>';
        $message = $box->messages()->create(['recipient' => $box->email, 'from' => 'sender@example.test',
            'received_at' => now(), 'body_html' => $html]);
        $text = "Receipt & details\nOpen order (https://example.test/order)";
        $this->actingAs($owner);
        foreach ([null, '', 'Already plain'] as $storedText) {
            $this->travel(1)->second();
            $message->update(['body_text' => $storedText]);
            $expected = $storedText ?: $text;
            $this->getJson('/api/messages/'.$message->id)->assertOk()->assertJsonPath('data.body_text', $expected)
                ->assertJsonPath('data.alternative_text', $storedText ?: null)
                ->assertJsonPath('data.html_preview', fn ($preview) => is_string($preview) && str_contains($preview, 'href="https://example.test/order"'))
                ->assertJsonMissingPath('data.body_html');
            $this->getJson('/admin/messages/'.$message->id)->assertOk()->assertJsonPath('letter.body_text', $expected)
                ->assertJsonPath('letter.html_preview', fn ($preview) => is_string($preview) && str_contains($preview, 'href="https://example.test/order"'))
                ->assertJsonMissingPath('letter.body_html');
        }
    }

    public function test_both_readers_show_html_from_the_verified_original_and_fall_back_to_stored_text(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create(['email' => 'reader@mail.test']);
        $owner->mailbox()->create(['email' => $owner->email]);
        $raw = "From: shop@example.org\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=alt\r\n\r\n"
            ."--alt\r\nContent-Type: text/plain\r\n\r\nOrder summary\r\n"
            ."--alt\r\nContent-Type: text/html\r\n\r\n<p><a href=\"https://example.test/order\">View order</a></p>\r\n--alt--\r\n";
        self::assertSame(0, $this->deliver($owner->email, $raw));
        $letter = Message::sole();
        $path = $letter->raw_path;
        self::assertNull($letter->body_html);
        $disk = Storage::disk('local');
        $this->actingAs($owner);
        $this->getJson('/api/messages')->assertOk()->assertJsonMissingPath('data.0.html_preview');
        foreach (['api' => 'data', 'admin' => 'letter'] as $scope => $key) {
            $preview = $this->getJson("/$scope/messages/$letter->id")->assertOk()
                ->assertJsonMissingPath("$key.body_html")->assertJsonPath("$key.body_text", 'Order summary')->json("$key.html_preview");
            self::assertIsString($preview);
            self::assertStringContainsString('href="https://example.test/order"', $preview);
            self::assertStringNotContainsString('Order summary', $preview);
        }
        self::assertSame($raw, $disk->get($path));
        $disk->put($path, str_replace('example.test/order', 'example.test/other', $raw));
        $this->travel(1)->second();
        $this->getJson("/api/messages/$letter->id")->assertOk()->assertJsonPath('data.body_text', 'Order summary')
            ->assertJsonPath('data.html_preview', null);
        $disk->put('mail/elsewhere.eml', $raw);
        $letter->update(['raw_path' => 'mail/elsewhere.eml']);
        $this->travel(1)->second();
        $this->getJson("/admin/messages/$letter->id")->assertOk()->assertJsonPath('letter.body_text', 'Order summary')
            ->assertJsonPath('letter.html_preview', null);
        $letter->update(['raw_path' => $path]);
        $disk->delete($path);
        $this->travel(1)->second();
        $this->getJson("/api/messages/$letter->id")->assertOk()->assertJsonPath('data.body_text', 'Order summary')
            ->assertJsonPath('data.html_preview', null);
    }

    #[TestWith(['api', 'data', false])]
    #[TestWith(['admin', 'letter', true])]
    public function test_readers_open_the_original_once_when_refreshing_archived_html(string $scope, string $key, bool $large): void
    {
        $owner = User::factory()->create(['email' => 'reader@mail.test']);
        $owner->mailbox()->create(['email' => $owner->email]);
        $raw = "Content-Type: multipart/alternative; boundary=b\r\n\r\n"
            ."--b\r\nContent-Type: text/plain\r\n\r\nOrder summary\r\n"
            ."--b\r\nContent-Type: text/html\r\n\r\n<p>Order details</p>\r\n--b--\r\n";
        if ($large) {
            $raw .= str_repeat('x', 1024 * 1024);
        }
        self::assertSame(0, $this->deliver($owner->email, $raw));
        $letter = Message::sole();
        $letter->update(['body_text' => 'Outdated', 'mime_may_have_preview' => false, 'mime_body_version' => null]);
        $this->expectSingleOriginalRead($letter);

        $response = $this->actingAs($owner)->getJson("/$scope/messages/$letter->id")->assertOk()
            ->assertJsonPath("$key.body_text", 'Order summary')
            ->assertJsonPath("$key.html_preview", fn ($html) => is_string($html) && str_contains($html, '<p>Order details</p>'));
        if ($scope === 'api') {
            $response->assertJsonPath('data.alternative_text', 'Order summary');
        }
        self::assertSame(Message::MIME_BODY_VERSION, $letter->fresh()->mime_body_version);
    }

    public function test_a_corrupt_archived_original_falls_back_to_stored_text_without_retrying(): void
    {
        $owner = User::factory()->create(['email' => 'reader@mail.test']);
        $owner->mailbox()->create(['email' => $owner->email]);
        $raw = "Content-Type: text/html\r\n\r\n<p>Receipt</p>";
        self::assertSame(0, $this->deliver($owner->email, $raw));
        $letter = Message::sole();
        $letter->update(['body_text' => 'Archived', 'mime_body_version' => 2]);
        Storage::disk('local')->put($letter->raw_path, str_replace('Receipt', 'Changed', $raw));
        $this->expectSingleOriginalRead($letter);

        $this->actingAs($owner)->getJson("/api/messages/$letter->id")->assertOk()
            ->assertJsonPath('data.body_text', 'Archived')->assertJsonPath('data.html_preview', null);
        self::assertSame(2, $letter->fresh()->mime_body_version);
    }

    private function expectSingleOriginalRead(Message $letter): void
    {
        $disk = Storage::disk('local');
        $storage = \Mockery::mock($disk);
        $storage->shouldReceive('readStream')->once()->with($letter->raw_path)->andReturnUsing($disk->readStream(...));
        Storage::set('local', $storage);
    }

    public function test_plain_body_with_attached_html_and_image_opens_without_reading_the_original(): void
    {
        $raw = "Content-Type: multipart/mixed; boundary=b\r\n\r\n"
            ."--b\r\nContent-Type: text/plain\r\n\r\nReceipt\r\n"
            ."--b\r\nContent-Type: text/html\r\nContent-Disposition: attachment; filename=page.html\r\n\r\nPrivate attachment\r\n"
            ."--b\r\nContent-Type: image/png\r\nContent-Disposition: attachment; filename=logo.png\r\n\r\nbytes\r\n--b--\r\n";
        self::assertSame(0, $this->deliver('reader@mail.test', $raw));
        $letter = Message::sole();
        $disk = Storage::disk('local');
        Storage::expects('disk')->never()->andReturn($disk);
        $alternatives = [];
        self::assertNull($letter->htmlPreview($alternatives));
        self::assertSame([], $alternatives);
        self::assertSame('Receipt', $letter->readableBody());
        self::assertCount(2, $letter->attachments);
    }

    public function test_archived_named_html_body_recovers_from_an_empty_preview(): void
    {
        $raw = "Content-Type: text/html; name=message.html\r\nContent-Disposition: inline\r\n\r\n"
            .'<img src="https://shop.test/receipt.png">';
        self::assertSame(0, $this->deliver('reader@mail.test', $raw));
        $letter = Message::sole();
        $letter->update(['mime_may_have_preview' => false, 'mime_body_version' => 2]);
        $key = 'mail-preview:v2:'.$letter->id.':'.$letter->raw_sha256.':'.hash('sha256', config('app.key'));
        cache()->put($key, [null, []], 1800);

        self::assertStringContainsString('/mail-images/'.$letter->id.'/', $letter->htmlPreview() ?? '');
        self::assertTrue($letter->fresh()->mime_may_have_preview);
        self::assertSame($raw, Storage::disk('local')->get($letter->raw_path));
    }

    #[DataProvider('namedAlternativeDeliveries')]
    public function test_readers_show_named_alternatives_and_keep_the_downloadable_file(bool $archived, string $disposition): void
    {
        $owner = User::factory()->create(['email' => 'reader@mail.test']);
        $owner->mailbox()->create(['email' => $owner->email]);
        $raw = "Content-Type: multipart/mixed; boundary=outer\r\n\r\n"
            ."--outer\r\nContent-Type: multipart/alternative; boundary=alt\r\n\r\n"
            ."--alt\r\nContent-Type: text/plain; name=notes.txt\r\n{$disposition}\r\nReceipt number 42\r\n"
            ."--alt\r\nContent-Type: text/html; name=body.html\r\n{$disposition}\r\n<p>Receipt <b>42</b></p>\r\n--alt--\r\n"
            ."--outer\r\nContent-Type: text/plain\r\nContent-Disposition: attachment; filename=terms.txt\r\n\r\nTerms of sale\r\n--outer--\r\n";
        self::assertSame(0, $this->deliver($owner->email, $raw));
        $letter = Message::sole();
        $manifest = $letter->attachments;
        $state = DB::table('mailbox_inbox_states')->where('email_id', $letter->email_id)->first();
        if ($archived) {
            $letter->update(['body_text' => null, 'mime_may_have_preview' => false, 'mime_body_version' => null]);
            $cacheKey = 'mail-preview:v1:'.$letter->id.':'.$letter->raw_sha256.':'.hash('sha256', config('app.key'));
            cache()->put($cacheKey, [null, []], 1800);
        }
        $this->actingAs($owner);
        $api = $this->getJson("/api/messages/$letter->id")->assertOk()
            ->assertJsonPath('data.body_text', 'Receipt number 42')
            ->assertJsonPath('data.alternative_text', 'Receipt number 42')
            ->assertJsonPath('data.html_preview', fn ($html) => is_string($html) && str_contains($html, 'Receipt <b>42</b>'))
            ->assertJsonCount(1, 'data.attachments')->assertJsonPath('data.attachments.0.filename', 'terms.txt');
        self::assertSame('Terms of sale', $this->get($api->json('data.attachments.0.url'))->assertOk()->streamedContent());
        $this->getJson("/admin/messages/$letter->id")->assertOk()
            ->assertJsonPath('letter.body_text', 'Receipt number 42')
            ->assertJsonPath('letter.html_preview', fn ($html) => is_string($html) && str_contains($html, 'Receipt <b>42</b>'));
        $updated = $letter->fresh();
        self::assertSame('Receipt number 42', $updated->body_text);
        self::assertTrue($updated->mime_may_have_preview);
        self::assertSame($manifest, $updated->attachments);
        self::assertSame($letter->archive_publication, $updated->archive_publication);
        self::assertEquals($state, DB::table('mailbox_inbox_states')->where('email_id', $letter->email_id)->first());
    }

    public static function namedAlternativeDeliveries(): array
    {
        return ['new delivery' => [false, "Content-Disposition: inline\r\n"], 'previously archived' => [true, "Content-Disposition: inline\r\n"],
            'sole representations without a disposition' => [false, '']];
    }

    public function test_readers_exclude_named_text_files_from_older_stored_bodies_when_the_original_is_available(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create(['email' => 'reader@mail.test']);
        $owner->mailbox()->create(['email' => $owner->email]);
        $raw = "Content-Type: multipart/mixed; boundary=b\r\n\r\n"
            ."--b\r\nContent-Type: text/plain\r\n\r\nSee notes.\r\n"
            ."--b\r\nContent-Type: text/plain; name=notes.txt\r\n\r\nYour code: 123456\r\n--b--\r\n";
        self::assertSame(0, $this->deliver($owner->email, $raw));
        $letter = Message::sole();
        $stored = "See notes.\nYour code: 123456";
        $file = Arr::only($letter->attachments[0], ['filename', 'mime', 'path', 'size']);
        $letter->update(['body_text' => $stored, 'mime_body_version' => 0, 'attachments' => [$file]]);
        $disk = Storage::disk('local');
        $disk->delete($letter->raw_path);
        self::assertSame($stored, $letter->fresh()->readableBody());
        self::assertSame(0, $letter->fresh()->mime_body_version);
        $disk->put($letter->raw_path, str_replace('See notes.', 'Bad bytes.', $raw));
        self::assertSame($stored, $letter->fresh()->readableBody());
        self::assertSame(0, $letter->fresh()->mime_body_version);
        $disk->put($letter->raw_path, $raw);
        $this->actingAs($owner);
        foreach (['api' => 'data', 'admin' => 'letter'] as $scope => $key) {
            $this->getJson("/$scope/messages/$letter->id")->assertOk()->assertJsonPath("$key.body_text", 'See notes.');
        }
        $disk->delete($letter->raw_path);
        self::assertSame('See notes.', $letter->fresh()->readableBody());
        $this->travel(31)->minutes();
        self::assertSame('See notes.', $letter->fresh()->readableBody());
    }

    public function test_readers_reuse_the_verified_mime_preview_and_its_original_plain_alternative(): void
    {
        $raw = "Content-Type: multipart/alternative; boundary=b\r\n\r\n"
            ."--b\r\nContent-Type: text/plain\r\n\r\nOrder summary\r\n"
            ."--b\r\nContent-Type: text/html\r\n\r\n<p>Order<img src=\"https://shop.test/receipt.png\"></p>\r\n--b--\r\n";
        self::assertSame(0, $this->deliver('reader@mail.test', $raw));
        $this->partialMock(MailParserService::class)->expects('htmlPreview')->once()->passthru();
        $letter = Message::sole();
        $preview = $letter->htmlPreview();
        self::assertMatchesRegularExpression('~src="/mail-images/'.$letter->id.'/[\w-]+"~', $preview ?? '');
        preg_match('~/mail-images/\d+/([\w-]+)~', $preview, $matches);
        self::assertSame('https://shop.test/receipt.png', MailImageUrl::destination($letter->id, $matches[1]));
        $alternatives = [];
        self::assertSame($preview, $letter->fresh()->htmlPreview($alternatives));
        self::assertSame(['Order summary'], $alternatives);
    }

    public function test_older_plain_mail_learns_its_mime_type_only_after_verifying_the_original(): void
    {
        $raw = "Content-Type: text/plain\r\n\r\nNote";
        self::assertSame(0, $this->deliver('reader@mail.test', $raw));
        $letter = Message::sole();
        $letter->update(['mime_may_have_preview' => null]);
        $disk = Storage::disk('local');
        $disk->put($letter->raw_path, str_replace('Note', 'Fake', $raw));
        self::assertNull($letter->htmlPreview());
        self::assertNull($letter->fresh()->mime_may_have_preview);
        $disk->put($letter->raw_path, $raw);
        self::assertNull($letter->htmlPreview());
        self::assertFalse($letter->fresh()->mime_may_have_preview);
    }

    public function test_a_cache_outage_still_renders_verified_html(): void
    {
        self::assertSame(0, $this->deliver('reader@mail.test', "Content-Type: text/html\r\n\r\n<p>Receipt</p>"));
        config(['cache.default' => 'unavailable']);
        self::assertStringContainsString('<p>Receipt</p>', Message::sole()->htmlPreview() ?? '');
    }

    public function test_large_previews_remain_readable_without_storing_an_oversized_cache_entry(): void
    {
        $body = str_repeat('Order ', 50000);
        self::assertSame(0, $this->deliver('reader@mail.test', "Content-Type: text/html\r\n\r\n<p>$body</p>"));
        config(['cache.default' => 'database']);
        self::assertStringContainsString($body, Message::sole()->htmlPreview() ?? '');
        self::assertFalse(DB::table('cache')->where('key', 'like', '%mail-preview:%')->exists());
    }

    public function test_bcc_delivers_only_to_the_envelope_recipient_using_server_time_and_private_files(): void
    {
        Event::fake([NewMessageReceived::class]);
        $guest = Email::create(['email' => 'guest@mail.test', 'expires_at' => now()->addDay()]);
        Email::create(['email' => 'other@mail.test']);

        self::assertSame(0, $this->deliver('guest@mail.test'));

        $message = Message::query()->retained()->sole();
        self::assertEquals($guest->id, $message->email_id);
        self::assertSame('guest@mail.test', $message->recipient);
        self::assertSame('sender@example.org', $message->from);
        self::assertSame('Sender', $message->from_name);
        self::assertSame('Привет', $message->subject);
        self::assertTrue(now()->equalTo($message->received_at));
        self::assertSame("Hello & welcome!\nSecond line.", $message->body_text);
        self::assertNull($message->body_html);
        self::assertCount(2, $message->attachments);
        foreach ($message->attachments as $index => $file) {
            self::assertSame('sample.bin', $file['filename']);
            self::assertSame('application/octet-stream', $file['mime']);
            self::assertSame([2, 1][$index], $file['size']);
            self::assertSame(["\x00\xff", 'b'][$index], Storage::disk('local')->get($file['path']));
        }
        self::assertNotSame($message->attachments[0]['path'], $message->attachments[1]['path']);
        self::assertSame([], Storage::disk('public')->allFiles());
        Event::assertDispatched(NewMessageReceived::class, fn ($e) => $e->broadcastOn()[0]->name === "private-mailbox.{$guest->id}"
            && $e->broadcastAs() === 'message.received'
            && $e->broadcastWith() === ['id' => $message->id]);
    }

    public function test_postfix_pipe_retry_preserves_the_original_eml_and_the_existing_delivery_key(): void
    {
        $this->travelTo('2026-11-09 00:00:00 UTC');
        $recipient = 'archive@mail.test';
        $eml = "From: original@example.org\r\nSubject: Original\r\n\r\nFirst line\r\nLast line";
        $bytes = "\x00\n\xff";
        $wire = self::TRACE."Content-Type: multipart/mixed; boundary=outer\r\n\r\n"
            ."--outer\r\nContent-Type: message/rfc822\r\nContent-Disposition: attachment; filename=forwarded.eml\r\n\r\n$eml\r\n"
            ."--outer\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename=data.bin\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\n".base64_encode($bytes)."\r\n--outer--\r\n";
        $pipe = str_replace("\r\n", "\n", $wire);
        $pending = Message::create([
            'delivery_key' => hash('sha256', $recipient."\0".$pipe), 'recipient' => $recipient,
            'from' => 'original@example.org', 'received_at' => '2026-11-08 18:04:05', 'is_pending' => true,
        ]);

        self::assertSame(0, $this->deliver($recipient, $pipe, postfix: true));
        $message = Message::sole();
        self::assertFalse($message->is_pending);
        self::assertSame($pending->id, $message->id);
        self::assertSame($eml, Storage::disk('local')->get($message->attachments[0]['path']));
        self::assertSame($bytes, Storage::disk('local')->get($message->attachments[1]['path']));
    }

    public static function mimeAttachments(): array
    {
        $bundle = "Content-Type: multipart/mixed; boundary=docs\r\n"
            ."Content-Disposition: attachment; filename=documents.mime\r\n\r\n"
            ."--docs\r\nContent-Type: text/plain; name=first.txt\r\n\r\nFirst document\r\n"
            ."--docs\r\nContent-Type: application/octet-stream; name=second.bin\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\nAP8=\r\n--docs--";
        $signature = "Content-Type: application/pkcs7-signature\r\n"
            ."Content-Disposition: attachment; filename=smime.p7s\r\n"
            ."Content-Transfer-Encoding: base64\r\n\r\nAP8=";

        return [
            'multipart attachment' => ['multipart/mixed', $bundle, 'documents.mime', $bundle],
            'detached signature' => ['multipart/signed; protocol="application/pkcs7-signature"', $signature, 'smime.p7s', "\x00\xff"],
        ];
    }

    #[DataProvider('mimeAttachments')]
    public function test_recipient_can_download_each_delivered_mime_attachment_intact(
        string $outerType, string $part, string $filename, string $expectedBytes
    ): void {
        Event::fake([NewMessageReceived::class]);
        $owner = User::factory()->create(['email' => 'reader@mail.test']);
        $owner->mailbox()->create(['email' => $owner->email]);
        $raw = "From: sender@example.org\r\nMIME-Version: 1.0\r\nContent-Type: $outerType; boundary=outer\r\n\r\n"
            ."--outer\r\nContent-Type: text/plain\r\n\r\nSee attachment.\r\n--outer\r\n$part\r\n--outer--\r\n";

        self::assertSame(0, $this->deliver($owner->email, $raw));
        $this->actingAs($owner);
        $messageId = $this->getJson('/api/messages')->assertOk()->json('data.0.id');
        $attachment = $this->getJson("/api/messages/$messageId")->assertOk()
            ->assertJsonCount(1, 'data.attachments')->json('data.attachments.0');
        $download = $this->get($attachment['url'])->assertOk()->assertDownload($filename);
        self::assertSame($expectedBytes, $download->streamedContent());
    }

    public function test_retries_share_one_delivery_but_distinct_trace_or_recipient_remains_independent(): void
    {
        Event::fake([NewMessageReceived::class]);
        foreach (['first@mail.test', 'FIRST@MAIL.TEST', 'second@mail.test'] as $address) {
            self::assertSame(0, $this->deliver($address));
        }
        self::assertSame(0, $this->deliver('first@mail.test', str_replace('ABCDEF', '012345', self::RAW)));
        self::assertSame(3, Message::count());
        self::assertCount(9, Storage::disk('local')->allFiles());
        Event::assertNotDispatched(NewMessageReceived::class);
    }

    public function test_closed_and_expired_recipients_go_to_archive_while_permanent_stays_active(): void
    {
        Event::fake([NewMessageReceived::class]);
        $old = Email::create(['email' => 'expired@mail.test', 'expires_at' => now()]);
        $closed = Email::create(['email' => 'closed@mail.test', 'closed_at' => now()]);
        $permanent = Email::create(['email' => 'permanent@mail.test']);
        foreach ([$old, $closed, $permanent] as $mailbox) {
            self::assertSame(0, $this->deliver($mailbox->email, "From: a@example.com\r\n\r\nHello"));
        }
        self::assertSame('Hello', Message::where('email_id', $permanent->id)->sole()->body_text);
        self::assertEqualsCanonicalizing([$old->email, $closed->email], Message::whereNull('email_id')->pluck('recipient')->all());
        Event::assertDispatchedTimes(NewMessageReceived::class, 1);
    }

    public function test_rejects_foreign_envelope_empty_input_and_messages_beyond_size_limit(): void
    {
        self::assertSame(67, $this->deliver('other@example.org', bytesRead: $bytesRead));
        self::assertSame(0, $bytesRead);
        self::assertSame(65, $this->deliver('guest@mail.test', ''));
        config(['mailbox.max_message_bytes' => 32]);
        self::assertSame(65, $this->deliver('guest@mail.test', bytesRead: $bytesRead));
        self::assertSame(33, $bytesRead);
        self::assertSame(0, Message::count());
        config(['mailbox.max_message_bytes' => strlen(self::RAW)]);
        self::assertSame(0, $this->deliver('guest@mail.test'));
    }

    public function test_storage_failure_can_retry_without_publishing_an_incomplete_message(): void
    {
        $disk = Storage::disk('local');
        $disk->put('mail', 'occupied');
        config(['logging.default' => 'unwritable', 'logging.channels.unwritable' => [
            'driver' => 'single', 'path' => $disk->path('mail/worker.log'),
        ]]);
        self::assertSame(75, $this->deliver('guest@mail.test'));
        self::assertSame(0, Message::query()->retained()->count());
        $disk->delete('mail');
        self::assertSame(0, $this->deliver('guest@mail.test'));
        self::assertSame(1, Message::query()->retained()->count());
        self::assertCount(3, $disk->allFiles());
    }

    public function test_retry_after_parser_upgrade_refreshes_a_pending_body_and_file_manifest(): void
    {
        $raw = str_replace('--outer--', "--outer\r\nContent-Type: text/plain; name=\"notes.txt\"\r\n\r\nAdditional note.\r\n--outer--", self::RAW);
        $disk = Storage::disk('local');
        $disk->put('mail', 'occupied');
        self::assertSame(75, $this->deliver('guest@mail.test', $raw));
        $pending = Message::sole();
        self::assertNull($pending->body_html);
        $oldFiles = array_slice($pending->attachments, 0, 2);
        $obsoletePath = $oldFiles[0]['path'].'-obsolete';
        $oldFiles[] = [...$oldFiles[0], 'path' => $obsoletePath];
        $pending->update(['body_text' => 'Outdated body', 'body_html' => '<p>Previously stored HTML</p>', 'attachments' => $oldFiles, 'from_name' => null]);
        $disk->delete('mail');
        $disk->put($obsoletePath, 'previous partial copy');

        self::assertSame(0, $this->deliver('guest@mail.test', $raw));
        $delivered = Message::query()->retained()->sole();
        self::assertSame($pending->id, $delivered->id);
        self::assertSame('Sender', $delivered->from_name);
        self::assertSame("Hello & welcome!\nSecond line.", $delivered->body_text);
        self::assertSame('<p>Previously stored HTML</p>', $delivered->body_html);
        self::assertCount(3, $delivered->attachments);
        self::assertSame('notes.txt', $delivered->attachments[2]['filename']);
        self::assertSame('Additional note.', $disk->get($delivered->attachments[2]['path']));
        $disk->assertMissing($obsoletePath);
    }

    public function test_publication_defers_if_a_retry_has_replaced_the_registered_file_manifest(): void
    {
        $otherPath = 'mail/other-parser-attachment';
        Message::created(function (Message $pending) use ($otherPath) {
            $files = $pending->attachments;
            $files[0]['path'] = $otherPath;
            $pending->update(['attachments' => $files]);
        });
        self::assertSame(75, $this->deliver('guest@mail.test'));
        self::assertTrue(Message::sole()->is_pending);
        Storage::disk('local')->assertMissing($otherPath);
        self::assertSame(0, $this->deliver('guest@mail.test'));
        $delivered = Message::sole();
        self::assertFalse($delivered->is_pending);
        self::assertSame("\x00\xff", Storage::disk('local')->get($delivered->attachments[0]['path']));
    }

    public function test_notification_failure_does_not_defer_or_duplicate_saved_mail(): void
    {
        Email::create(['email' => 'guest@mail.test']);
        Event::listen(NewMessageReceived::class, static fn () => throw new \RuntimeException('Unavailable'));
        self::assertSame(0, $this->deliver('guest@mail.test'));
        self::assertSame(0, $this->deliver('guest@mail.test'));
        self::assertSame(1, Message::query()->retained()->count());
        self::assertCount(3, Storage::disk('local')->allFiles());
    }

    public function test_database_queue_publishes_the_letter_and_notification_atomically(): void
    {
        Email::create(['email' => 'guest@mail.test']);
        config(['queue.default' => 'database']);
        Schema::rename('jobs', 'unavailable_jobs');
        self::assertSame(75, $this->deliver('guest@mail.test'));
        self::assertFalse(Message::query()->retained()->exists());

        Schema::rename('unavailable_jobs', 'jobs');
        self::assertSame(0, $this->deliver('guest@mail.test'));
        self::assertSame(0, $this->deliver('guest@mail.test'));
        $this->assertDatabaseCount('jobs', 1);
        self::assertSame(1, Message::query()->retained()->count());
    }

    public function test_a_long_broadcast_outage_retries_and_notifies_the_subscriber_once(): void
    {
        $box = Email::create(['email' => 'queued@mail.test']);
        config(['queue.default' => 'database', 'broadcasting.default' => 'test-outage',
            'broadcasting.connections.test-outage.driver' => 'test-outage']);
        $broadcaster = new class extends NullBroadcaster
        {
            public int $attempts = 0;

            public array $delivered = [];

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                if (++$this->attempts <= 6) {
                    throw new \RuntimeException('Reverb is restarting');
                }
                $this->delivered[] = [(string) $channels[0], $event, $payload['id']];
            }
        };
        Broadcast::extend('test-outage', fn () => $broadcaster);
        self::assertSame(0, $this->deliver($box->email));
        $options = new WorkerOptions(sleep: 0, maxTries: 5);
        for ($attempt = 1; $attempt <= 7; $attempt++) {
            app('queue.worker')->runNextJob('database', 'default', $options);
            self::assertSame($attempt, $broadcaster->attempts);
            $this->travel(5)->minutes();
        }
        self::assertSame([['private-mailbox.'.$box->id, 'message.received', Message::sole()->id]], $broadcaster->delivered);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_delivery_failure_logs_exclude_private_exception_details(): void
    {
        $log = Storage::disk('local')->path('delivery.log');
        config(['logging.default' => 'mailtest', 'logging.channels.mailtest' => ['driver' => 'single', 'path' => $log]]);
        Message::creating(static fn () => throw new \RuntimeException('SQL error including sensitive message body'));

        self::assertSame(75, $this->deliver('archive@mail.test'));
        self::assertFileExists($log);
        self::assertStringNotContainsString('sensitive message body', file_get_contents($log));
    }

    public function test_prune_queries_scale_with_batches_instead_of_individual_messages(): void
    {
        $cutoff = now()->subDays(Message::RETENTION_DAYS + 1);
        for ($row = 0; $row < 201; $row++) {
            Message::create(['recipient' => 'archive@mail.test', 'from' => 'shop@example.test',
                'received_at' => $cutoff, 'body_text' => 'An old archived copy']);
        }

        $connection = DB::connection();
        $connection->enableQueryLog();
        try {
            $this->artisan('mail:prune')->assertSuccessful();
            $queries = collect($connection->getQueryLog())->filter(fn ($query) => str_contains($query['query'], '"messages"'));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }

        $this->assertLessThanOrEqual(10, $queries->count());
        $this->assertDatabaseEmpty('messages');
    }

    public function test_prune_removes_the_unfinished_original_of_an_expired_pending_message(): void
    {
        $key = hash('sha256', self::RAW);
        $message = Message::create([
            'recipient' => 'archive@mail.test', 'from' => 'sender@example.org',
            'received_at' => now()->subDays(Message::RETENTION_DAYS + 1), 'is_pending' => true,
            'delivery_key' => $key, 'raw_path' => Message::originalPath($key),
        ]);
        $temporary = $message->raw_path.'.writing';
        $disk = Storage::disk('local');
        $disk->put($temporary, self::RAW);
        $disk->assertExists($temporary);

        $this->artisan('mail:prune')->assertSuccessful();

        $this->assertModelMissing($message);
        $disk->assertMissing($temporary);
    }

    public function test_prune_keeps_the_row_for_retry_after_partial_filesystem_failure(): void
    {
        self::assertSame(0, $this->deliver('archive@mail.test'));
        $failed = Message::sole();
        self::assertSame(0, $this->deliver('second-archive@mail.test'));
        $this->travel(365)->days();
        $disk = Storage::disk('local');
        $path = $failed->attachments[1]['path'];
        $disk->delete($path);
        $disk->put($path.'/obstruction', 'occupied');
        $this->artisan('mail:prune')->assertFailed();
        self::assertSame($failed->id, Message::sole()->id);
        self::assertSame(0, Message::query()->retained()->count());
        $disk->deleteDirectory($path);
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertSame(0, Message::count());
        self::assertSame([], $disk->allFiles());
    }

    public function test_queued_notification_skips_a_mailbox_closed_before_broadcast(): void
    {
        $mailbox = Email::create(['email' => 'guest@mail.test', 'expires_at' => now()->addDay()]);
        $event = new NewMessageReceived($mailbox->id, 1);
        $mailbox->update(['closed_at' => now()]);

        self::assertSame([], $event->broadcastOn());
    }

    public function test_pruning_uses_inclusive_boundary_for_guests_legacy_unowned_addresses_and_unassigned_mail(): void
    {
        $guest = Email::create(['email' => 'guest@mail.test', 'expires_at' => now()->addDay()]);
        $legacy = Email::create(['email' => 'legacy@mail.test']);
        foreach ([$guest->email, $legacy->email, 'archive@mail.test'] as $address) {
            self::assertSame(0, $this->deliver($address));
        }
        $this->travel(365)->days();
        $this->travelTo(now()->subSecond());
        self::assertSame(3, Message::query()->retained()->count());
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertCount(9, Storage::disk('local')->allFiles());
        $this->travel(1)->seconds();
        self::assertSame(0, Message::query()->retained()->count());
        self::assertSame(0, $this->deliver($legacy->email, "From: new@example.org\n\nNew"));
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertSame('New', Message::sole()->body_text);
        self::assertSame([Message::sole()->raw_path], Storage::disk('local')->allFiles());
        self::assertNotNull($guest->fresh());
        self::assertNotNull($legacy->fresh());
        $this->travel(365)->days();
        $this->artisan('mail:prune')->assertSuccessful();
        self::assertSame(0, Message::count());
        self::assertNull($guest->fresh());
        self::assertNotNull($legacy->fresh());
    }
}
