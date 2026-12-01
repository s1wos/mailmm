<?php

namespace App\Models;

use App\Services\MailHtmlPreview;
use App\Services\MailImageUrl;
use App\Services\MailParserService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class Message extends Model
{
    use HasFactory;

    public const RETENTION_DAYS = 365;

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
        'received_at',
        'attachments',
        'raw_path',
        'raw_size',
        'raw_sha256',
        'forwarding_context',
    ];

    protected $hidden = ['raw_path', 'raw_size', 'raw_sha256', 'forwarding_context'];

    protected $casts = [
        'received_at' => 'datetime',
        'attachments' => 'array',
        'is_pending' => 'boolean',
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
        // Older manifests may list text attachments whose contents also ended up in the archived body.
        if ($this->hasOriginal() && array_any($this->attachments ?? [], static fn (array $file) =>
            ! isset($file['body_text_checked']) && in_array($file['mime'] ?? null, MailParserService::TEXT_MIME_TYPES, true))) {
            $stream = $this->openVerifiedOriginal();
            if ($stream !== null) {
                try {
                    return app(MailParserService::class)->originalBodyText($stream);
                } catch (\Exception|\ValueError) {
                    // Fall back to the archived body if its original cannot be parsed.
                } finally {
                    fclose($stream);
                }
            }
        }
        if ($this->delivery_key === null && trim($this->body_text ?? '') === '' && $this->body_html !== null && $this->body_html !== '') {
            return MailParserService::readableHtml($this->body_html);
        }

        return $this->body_text;
    }

    /** @return resource|null The caller closes the stream. */
    private function openVerifiedOriginal()
    {
        if (! $this->hasOriginal() || ! preg_match('/\A[a-f0-9]{64}\z/', $this->delivery_key ?? '')
            || $this->raw_path !== self::originalPath($this->delivery_key)) {
            return null;
        }
        $stream = null;
        try {
            $stream = Storage::disk('local')->readStream($this->raw_path);
            if (is_resource($stream) && (fstat($stream)['size'] ?? null) === $this->raw_size) {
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
        $proxy = MailImageUrl::forMessage($this->id);
        $stream = $this->openVerifiedOriginal();
        if ($stream !== null) {
            try {
                return app(MailParserService::class)->htmlPreview($stream, $proxy, $plainAlternatives);
            } catch (\Exception|\ValueError) {
                // Keep the archived body readable if the original cannot be parsed.
            } finally {
                fclose($stream);
            }
        }

        $html = MailHtmlPreview::render($this->body_html ?? '', proxy: $proxy);
        if ($plainAlternatives !== null) {
            $plainAlternatives = $this->delivery_key === null && $html !== null && trim($this->body_text ?? '') !== ''
                ? [$this->body_text] : [];
        }

        return $html;
    }

    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }
}
