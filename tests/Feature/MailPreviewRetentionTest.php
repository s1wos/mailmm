<?php

namespace Tests\Feature;

use App\Models\Email;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MailPreviewRetentionTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['disk-alias', false])]
    #[TestWith(['disk-failover', false])]
    #[TestWith(['disk-alias', true])]
    #[TestWith(['disk-failover', true])]
    public function test_opening_a_letter_leaves_no_private_content_in_the_file_cache_after_pruning(string $store, bool $permanent): void
    {
        $this->freezeTime();
        $root = sys_get_temp_dir().'/mailmm-preview-'.bin2hex(random_bytes(8));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($root));
        config([
            'filesystems.disks.local.root' => $root.'/originals',
            'cache.default' => $store,
            'cache.limiter' => 'array',
            'cache.stores.disk-alias' => ['driver' => 'file', 'path' => $root.'/cache'],
            'cache.stores.disk-failover' => ['driver' => 'failover', 'stores' => ['disk-alias']],
        ]);
        Cache::put('unrelated', 'keep', now()->addDay());
        $owner = User::factory()->create(['is_admin' => ! $permanent]);
        $box = $permanent ? $owner->mailbox()->create(['email' => $owner->email])
            : Email::create(['email' => 'guest@mail.test', 'expires_at' => now()->addDay()]);
        if (! $permanent) {
            $this->withSession(['email_id' => $box->id]);
        }
        $raw = "Content-Type: multipart/mixed; boundary=b\r\n\r\n"
            ."--b\r\nContent-Type: multipart/alternative; boundary=a\r\n\r\n"
            ."--a\r\nContent-Type: text/plain\r\n\r\nPrivate receipt text\r\n"
            ."--a\r\nContent-Type: text/html\r\n\r\n<p>Private receipt HTML</p>\r\n--a--\r\n"
            ."--b\r\nContent-Type: text/plain; name=notes.txt\r\n\r\nNotes\r\n--b--\r\n";
        $key = hash('sha256', $raw);
        $path = Message::originalPath($key);
        $letter = $box->messages()->create([
            'recipient' => $box->email, 'from' => 'shop@example.test',
            'received_at' => now()->subDays(Message::RETENTION_DAYS)->addMinute(),
            'delivery_key' => $key, 'raw_path' => $path, 'raw_size' => strlen($raw), 'raw_sha256' => $key,
            'body_text' => "Private receipt text\nNotes",
            'attachments' => [['filename' => 'notes.txt', 'mime' => 'text/plain', 'size' => 5, 'path' => 'notes.txt']],
        ]);
        $this->actingAs($owner)->getJson("/api/messages/$letter->id")->assertOk()
            ->assertJsonPath('data.body_text', "Private receipt text\nNotes");
        $this->travel(2)->seconds();
        Storage::disk('local')->put($path, $raw);
        $this->getJson("/api/messages/$letter->id")->assertOk()
            ->assertJsonPath('data.body_text', 'Private receipt text')
            ->assertJsonPath('data.alternative_text', 'Private receipt text')
            ->assertJsonPath('data.html_preview', fn ($html) => str_contains($html, '<p>Private receipt HTML</p>'));
        $this->getJson("/admin/messages/$letter->id")->assertOk()
            ->assertJsonPath('letter.body_text', 'Private receipt text');
        $this->assertNoReceiptInCache($root.'/cache');

        $this->travelTo(Message::expiresAt($letter->received_at));
        $this->artisan('mail:prune')->assertSuccessful();
        $this->artisan('mail:prune-quota')->assertSuccessful();
        if ($permanent) {
            Storage::disk('local')->assertExists($path);
            $this->assertModelExists($letter);
        } else {
            Storage::disk('local')->assertMissing($path);
            $this->assertModelMissing($letter);
        }
        $this->assertNoReceiptInCache($root.'/cache');
        self::assertSame('keep', Cache::get('unrelated'));
    }

    private function assertNoReceiptInCache(string $directory): void
    {
        foreach (File::allFiles($directory) as $file) {
            self::assertStringNotContainsString('Private receipt', $file->getContents());
        }
    }
}
