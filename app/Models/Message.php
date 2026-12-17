<?php

namespace App\Models;

use App\Services\MailHtmlPreview;
use App\Services\MailImageUrl;
use App\Services\MailParserService;
use Carbon\CarbonInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\DynamoDbStore;
use Illuminate\Cache\MemcachedStore;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZBateson\MailMimeParser\IMessage;

class Message extends Model
{
    use HasFactory;

    public const RETENTION_DAYS = 365;

    public const MIME_BODY_VERSION = 3;

    public const PREVIEW_CACHE_PREFIX = 'mail-preview:';

    private const MAX_CACHED_PREVIEW_BYTES = 256 * 1024;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @var list<string> */
    protected $fillable = [
        'email_id',
        'recipient',
        'delivery_key',
        'is_pending',
        'from',
        'from_name',
        'subject',
        'body_text',
        'body_html',
        'mime_body_version',
        'mime_may_have_preview',
        'received_at',
        'attachments',
        'raw_path',
        'raw_size',
        'raw_sha256',
        'forwarding_context',
    ];

    protected $hidden = ['raw_path', 'raw_size', 'raw_sha256', 'forwarding_context', 'mime_body_version', 'mime_may_have_preview'];

    protected $casts = [
        'received_at' => 'datetime',
        'attachments' => 'array',
        'is_pending' => 'boolean',
        'is_permanent' => 'boolean',
        'mime_body_version' => 'integer',
        'mime_may_have_preview' => 'boolean',
        'raw_size' => 'integer',
        'forwarding_context' => 'array',
    ];

    public function hasOriginal(): bool
    {
        return ! $this->is_pending && $this->raw_path !== null && $this->raw_size > 0 && $this->raw_sha256 !== null;
    }

    public static function originalPath(string $deliveryKey): string
    {
        return 'mail/'.substr($deliveryKey, 0, 2).'/'.$deliveryKey.'.eml';
    }

    public function scopeRetained(Builder $query): Builder
    {
        return $query->where('is_pending', false)->unexpired();
    }

    public function scopeUnexpired(Builder $query): Builder
    {
        return $query->where(fn (Builder $mail) => $mail->where('is_permanent', true)
            ->orWhere('received_at', '>', now()->subDays(self::RETENTION_DAYS)->format($this->dateFormat)));
    }

    public function scopeInOwnerFolder(Builder $query, int $ownerId, string $folder): Builder
    {
        $marks = DB::table('mailbox_message_trash')->select('message_id')->where('owner_user_id', $ownerId);

        return $folder === 'trash' ? $query->whereIn('messages.id', $marks) : $query->whereNotIn('messages.id', $marks);
    }

    public static function expiresAt(CarbonInterface $receivedAt): CarbonInterface
    {
        return $receivedAt->copy()->addDays(self::RETENTION_DAYS);
    }

    public function expiry(): ?CarbonInterface
    {
        return $this->is_permanent ? null : self::expiresAt($this->received_at);
    }

    public function panelSummary(): array
    {
        return $this->only(['id', 'recipient', 'from', 'from_name', 'subject', 'received_at']) + [
            'expires_at' => $this->expiry()?->toISOString(),
        ];
    }

    public function readableBody(): ?string
    {
        return $this->readBody(withPreview: false)['body_text'];
    }

    /** @param list<string>|null $plainAlternatives */
    public function htmlPreview(?array &$plainAlternatives = null): ?string
    {
        return $this->readBody($plainAlternatives)['html_preview'];
    }

    /**
     * @param  list<string>|null  $plainAlternatives
     * @return array{body_text: ?string, html_preview: ?string}
     */
    public function readBody(?array &$plainAlternatives = null, bool $withPreview = true): array
    {
        $refresh = $this->mime_body_version < self::MIME_BODY_VERSION;
        $needsOriginal = $refresh || ($withPreview && ! $this->canSkipPreview());
        $original = $needsOriginal ? $this->verifiedOriginal() : null;
        try {
            $source = $refresh && $original !== null ? $this->refreshMimeBody($original) : $original;

            return [
                'body_text' => $this->storedBodyText(),
                'html_preview' => $withPreview ? $this->renderPreview($source, $plainAlternatives) : null,
            ];
        } finally {
            if (is_resource($original)) {
                fclose($original);
            }
        }
    }

    private function storedBodyText(): ?string
    {
        if ($this->delivery_key === null && trim($this->body_text ?? '') === '' && $this->body_html !== null && $this->body_html !== '') {
            return MailParserService::readableHtml($this->body_html);
        }

        return $this->body_text;
    }

    private static function previewCache(): ?Repository
    {
        $cache = rescue(fn () => Cache::store(), report: false);
        $store = $cache?->getStore();

        // File caches (including failover targets) retain expired content until the key is read.
        return match (true) {
            $store instanceof ArrayStore, $store instanceof DatabaseStore, $store instanceof RedisStore,
            $store instanceof MemcachedStore, $store instanceof DynamoDbStore => $cache,
            default => null,
        };
    }

    /** @param resource|string $original */
    private function refreshMimeBody(mixed $original): ?IMessage
    {
        $message = null;
        try {
            $fields = app(MailParserService::class)->originalBody($original, $message);
        } catch (\Exception|\ValueError) {
            // A parsed message can still provide a preview if extracting its text failed.
            return $message;
        }
        // Correct only derived fields. The attachment manifest and mailbox publication order stay intact.
        $fields['mime_body_version'] = self::MIME_BODY_VERSION;
        self::whereKey($this->id)->where('raw_sha256', $this->raw_sha256)->where('mime_body_version', $this->mime_body_version)
            ->toBase()->update($fields);
        $this->fill($fields)->syncOriginalAttributes(array_keys($fields));

        return $message;
    }

    /** @return string|resource|null Small originals are read once. The caller closes larger streams. */
    private function verifiedOriginal()
    {
        if (! $this->hasOriginal() || ! preg_match('/\A[a-f0-9]{64}\z/', $this->delivery_key ?? '')
            || $this->raw_path !== self::originalPath($this->delivery_key)) {
            return null;
        }
        $stream = null;
        try {
            $stream = Storage::disk('local')->readStream($this->raw_path);
            if (is_resource($stream) && (fstat($stream)['size'] ?? null) === $this->raw_size) {
                if ($this->raw_size <= 1024 * 1024) {
                    $raw = stream_get_contents($stream, $this->raw_size + 1);
                    fclose($stream);

                    return is_string($raw) && strlen($raw) === $this->raw_size && hash_equals($this->raw_sha256, hash('sha256', $raw))
                        ? $raw : null;
                }
                $digest = hash_init('sha256');
                if (hash_update_stream($digest, $stream) === $this->raw_size
                    && hash_equals($this->raw_sha256, hash_final($digest)) && rewind($stream)) {
                    return $stream;
                }
            }
        } catch (\Exception|\ValueError) {
            // The file can disappear during retention cleanup.
        }
        if (is_resource($stream)) {
            fclose($stream);
        }

        return null;
    }

    private function canSkipPreview(): bool
    {
        return $this->mime_may_have_preview === false && $this->hasOriginal() && ($this->body_html ?? '') === '';
    }

    /** @param resource|string|IMessage|null $original */
    private function renderPreview(mixed $original, ?array &$plainAlternatives): ?string
    {
        if ($this->canSkipPreview()) {
            if ($plainAlternatives !== null) {
                $plainAlternatives = [];
            }

            return null;
        }

        $proxy = MailImageUrl::forMessage($this->id);
        if ($original !== null) {
            try {
                return $this->verifiedPreview($original, $proxy, $plainAlternatives);
            } catch (\Exception|\ValueError) {
                // Keep the archived body readable if the original cannot be parsed.
            }
        }

        $html = MailHtmlPreview::render($this->body_html ?? '', proxy: $proxy);
        if ($plainAlternatives !== null) {
            $plainAlternatives = $this->delivery_key === null && $html !== null && trim($this->body_text ?? '') !== ''
                ? [$this->body_text] : [];
        }

        return $html;
    }

    /** @param resource|string|IMessage $original */
    private function verifiedPreview(mixed $original, callable $proxy, ?array &$plainAlternatives): ?string
    {
        // Bump the version when changing MIME selection, sanitization or generated image URLs.
        $key = self::PREVIEW_CACHE_PREFIX.'v3:'.$this->id.':'.$this->raw_sha256.':'.hash('sha256', config('app.key'));
        $cache = self::previewCache();
        $preview = rescue(fn () => $cache?->get($key), report: false);
        if ($preview === null) {
            $alternatives = [];
            $checkMime = $this->mime_may_have_preview === null ? true : null;
            $html = app(MailParserService::class)->htmlPreview($original, $proxy, $alternatives, $checkMime);
            $preview = [$html, $alternatives];
            if ($checkMime === false) {
                // Learn from an older, verified original without changing its timestamp or inbox revision.
                self::whereKey($this->id)->where('raw_sha256', $this->raw_sha256)->whereNull('mime_may_have_preview')
                    ->toBase()->update(['mime_may_have_preview' => false]);
            } elseif (strlen($html ?? '') + array_sum(array_map('strlen', $alternatives)) + 32 * count($alternatives) <= self::MAX_CACHED_PREVIEW_BYTES) {
                $until = now()->addMinutes(30);
                if ($expiry = $this->expiry()) {
                    $until = $until->min($expiry);
                }
                rescue(fn () => $cache?->put($key, $preview, $until), report: false);
            }
        }
        if ($plainAlternatives !== null) {
            $plainAlternatives = $preview[1];
        }

        return $preview[0];
    }

    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }
}
