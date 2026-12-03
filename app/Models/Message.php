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

class Message extends Model
{
    use HasFactory;

    public const RETENTION_DAYS = 365;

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
        'mime_may_have_preview',
        'received_at',
        'attachments',
        'raw_path',
        'raw_size',
        'raw_sha256',
        'forwarding_context',
    ];

    protected $hidden = ['raw_path', 'raw_size', 'raw_sha256', 'forwarding_context', 'mime_may_have_preview'];

    protected $casts = [
        'received_at' => 'datetime',
        'attachments' => 'array',
        'is_pending' => 'boolean',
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
        return $query->where('received_at', '>', now()->subDays(self::RETENTION_DAYS)->format($this->dateFormat));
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

    public function panelSummary(): array
    {
        return $this->only(['id', 'recipient', 'from', 'from_name', 'subject', 'received_at']) + [
            'expires_at' => self::expiresAt($this->received_at)->toISOString(),
        ];
    }

    public function readableBody(): ?string
    {
        if ($this->delivery_key !== null && $this->hasOriginal() && array_any($this->attachments ?? [], static fn (array $file) =>
            ! isset($file['body_text_checked']) && in_array($file['mime'] ?? null, MailParserService::TEXT_MIME_TYPES, true))) {
            return $this->legacyMimeBody();
        }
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

    private function legacyMimeBody(): ?string
    {
        // Older manifests can include a named text file both in attachments and in the archived body.
        $key = self::PREVIEW_CACHE_PREFIX.'body:v1:'.$this->id.':'.$this->raw_sha256;
        $cache = self::previewCache();
        $cached = rescue(fn () => $cache?->get($key), report: false);
        if ($cached !== null) {
            return $cached[0];
        }
        $original = $this->verifiedOriginal();
        if ($original === null) {
            return $this->body_text;
        }
        try {
            $body = app(MailParserService::class)->originalBodyText($original);
        } catch (\Exception|\ValueError) {
            return $this->body_text;
        } finally {
            if (is_resource($original)) {
                fclose($original);
            }
        }
        if (strlen($body ?? '') <= self::MAX_CACHED_PREVIEW_BYTES) {
            $until = now()->addMinutes(30)->min(self::expiresAt($this->received_at));
            rescue(fn () => $cache?->put($key, [$body], $until), report: false);
        }

        return $body;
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

    /** @param list<string>|null $plainAlternatives */
    public function htmlPreview(?array &$plainAlternatives = null): ?string
    {
        if ($this->mime_may_have_preview === false && $this->hasOriginal() && ($this->body_html ?? '') === '') {
            if ($plainAlternatives !== null) {
                $plainAlternatives = [];
            }

            return null;
        }

        $proxy = MailImageUrl::forMessage($this->id);
        $original = $this->verifiedOriginal();
        if ($original !== null) {
            try {
                return $this->verifiedPreview($original, $proxy, $plainAlternatives);
            } catch (\Exception|\ValueError) {
                // Keep the archived body readable if the original cannot be parsed.
            } finally {
                if (is_resource($original)) {
                    fclose($original);
                }
            }
        }

        $html = MailHtmlPreview::render($this->body_html ?? '', proxy: $proxy);
        if ($plainAlternatives !== null) {
            $plainAlternatives = $this->delivery_key === null && $html !== null && trim($this->body_text ?? '') !== ''
                ? [$this->body_text] : [];
        }

        return $html;
    }

    /** @param resource|string $original */
    private function verifiedPreview(mixed $original, callable $proxy, ?array &$plainAlternatives): ?string
    {
        // Bump the version when changing MIME selection, sanitization or generated image URLs.
        $key = self::PREVIEW_CACHE_PREFIX.'v1:'.$this->id.':'.$this->raw_sha256.':'.hash('sha256', config('app.key'));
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
                $until = now()->addMinutes(30)->min(self::expiresAt($this->received_at));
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
