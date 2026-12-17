<?php

namespace App\Services;

use App\DTO\PostfixReceipt;
use App\Events\NewMessageReceived;
use App\Exceptions\ForwardingCheckFailed;
use App\Models\Email;
use App\Models\MailboxForwardingRule;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MailDeliveryService
{
    public function __construct(private MailParserService $parser) {}

    public function deliver(string $recipient, string $raw, ?PostfixReceipt $receipt = null, ?array $smtpContext = null): void
    {
        $receivedAt = $receipt?->receivedAt ?? now()->toImmutable();
        $key = hash('sha256', $recipient."\0".$raw);
        if (Message::where('delivery_key', $key)->where('is_pending', false)->exists()) {
            return;
        }

        if ($receipt !== null && preg_match('/\A[^\r\n]*\n/', $raw)) {
            $raw = str_replace("\n", "\r\n", $raw);
        }
        $parsed = $this->parser->parse($raw);
        $files = [];
        foreach ($parsed->attachments as $i => $attachment) {
            $files[] = [
                'filename' => $attachment['filename'],
                'mime' => $attachment['mime'],
                'path' => 'mail/'.substr($key, 0, 2).'/'.$key.'-'.$i,
                'size' => strlen($attachment['content']),
            ];
        }

        $content = [
            'raw_path' => Message::originalPath($key),
            'raw_size' => strlen($raw),
            'raw_sha256' => hash('sha256', $raw),
            'from' => $parsed->from,
            'from_name' => $parsed->fromName,
            'subject' => $parsed->subject,
            'body_text' => $parsed->bodyText,
            'mime_body_version' => Message::MIME_BODY_VERSION,
            'mime_may_have_preview' => $parsed->mayHavePreview,
            'attachments' => $files,
        ];
        [$message, $mayAutoForward] = DB::transaction(function () use ($recipient, $key, $receivedAt, $receipt, $content, $smtpContext) {
            $latest = ($receipt?->latestPossible ?? $receivedAt)->format('Y-m-d H:i:s.u');
            $email = Email::query()->where('email', $recipient)
                ->where('created_at', $receipt ? '<' : '<=', $receivedAt->format('Y-m-d H:i:s.u'))
                ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>', $latest))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $latest))
                ->lockForUpdate()->first();

            $permanent = $email?->owner_user_id !== null && $email->expires_at === null;
            if (! $permanent && $receivedAt->lte(now()->subDays(Message::RETENTION_DAYS))) {
                return [null, false];
            }

            $message = Message::query()->firstOrCreate(['delivery_key' => $key], [
                ...$content,
                'email_id' => $email?->id,
                'recipient' => $recipient,
                'received_at' => $receivedAt,
                'is_pending' => true,
                'forwarding_context' => $receipt && (config('forwarding.manual_enabled') || ($email?->owner_user_id && config('forwarding.auto_enabled')))
                    ? $smtpContext : null,
            ]);
            // A pending retry retains its original mailbox even if today's receipt lookup differs.
            $mayAutoForward = $message->email_id !== null && ($message->email_id !== $email?->id || $permanent);

            return [$message, $mayAutoForward];
        }, attempts: 3);

        if (! $message?->is_pending) {
            return;
        }
        if (! $message->wasRecentlyCreated) {
            // Commit the current manifest before any write so a crash leaves every path owned by the pending row.
            // The recipient lookup has already released its mailbox lock before we wait for another writer.
            $message = DB::transaction(function () use ($message, $content) {
                $pending = Message::lockForUpdate()->findOrFail($message->id);
                if (! $pending->is_pending) {
                    return null;
                }
                $obsolete = array_diff(array_column($pending->attachments ?? [], 'path'), array_column($content['attachments'], 'path'));
                if ($obsolete && ! Storage::disk('local')->delete($obsolete)) {
                    throw new RuntimeException('Could not remove an obsolete pending attachment.');
                }
                $pending->update($content);

                return $pending;
            }, attempts: 3);
            if ($message === null) {
                return;
            }
        }
        $context = $message->forwarding_context;
        $manualCandidate = config('forwarding.manual_enabled') && isset($context['sender']) && $context['sender'] !== '';
        $automaticSince = $mayAutoForward ? ForwardingRequests::automaticSince() : null;
        $autoCandidate = $automaticSince !== null && $message->received_at->gte($automaticSince)
            && ($context['sender'] ?? null) !== '' && ! ForwardingIngress::suppressAutomatic($raw);
        $skipReason = null;
        // Capture authentication while the sender's DNS and the actual SMTP session are still current.
        if ($manualCandidate || ($autoCandidate && MailboxForwardingRule::where('email_id', $message->email_id)
            ->where('status', 'active')->where('activated_at', '<=', $message->received_at->format('Y-m-d H:i:s.u'))->exists())) {
            try {
                $context['authentication_results'] = app(ForwardingIngress::class)->authenticationResults($message, $raw);
            } catch (ForwardingCheckFailed $failure) {
                $skipReason = $failure->temporary ? null : $failure->reason;
                if ($context !== null) {
                    if ($failure->temporary) {
                        $context['manual_check_deferred'] = true;
                    } else {
                        $context['blocked_reason'] = $failure->reason;
                    }
                }
            }
        }
        $keepForManual = $manualCandidate || isset($context['blocked_reason']) || isset($context['manual_check_deferred']);
        DB::transaction(function () use ($message, $parsed, $raw, $content, $context, $keepForManual, $autoCandidate, $skipReason) {
            // Only a completed concurrent delivery can be acknowledged. A missing manifest must retry.
            $message = Message::lockForUpdate()->findOrFail($message->id);
            if (! $message->is_pending) {
                return;
            }
            if ($message->fill($content)->isDirty()) {
                throw new RuntimeException('Another delivery changed the pending message manifest.');
            }
            $disk = Storage::disk('local');
            // The pending row owns both names, including after a crash before rename.
            $temporary = $message->raw_path.'.writing';
            if (! $disk->put($temporary, $raw)
                || $disk->size($temporary) !== $message->raw_size
                || $disk->checksum($temporary, ['checksum_algo' => 'sha256']) !== $message->raw_sha256
                || ! $disk->move($temporary, $message->raw_path)) {
                throw new RuntimeException('Could not persist an inbound original.');
            }
            foreach ($message->attachments as $i => $file) {
                if (! $disk->put($file['path'], $parsed->attachments[$i]['content'])
                    || $disk->size($file['path']) !== $file['size']) {
                    throw new RuntimeException('Could not persist an inbound attachment.');
                }
            }
            // Publishing takes the inbox-state lock via a trigger. Match the trash transaction's mailbox → state order.
            $forwardingMailbox = $autoCandidate ? Email::activePermanent()->lockForUpdate()->find($message->email_id) : null;
            $message->update(['is_pending' => false, 'forwarding_context' => $keepForManual || $forwardingMailbox ? $context : null]);

            if ($forwardingMailbox && ! ForwardingRequests::automatic($message, $skipReason, $forwardingMailbox) && ! $keepForManual && $context !== null) {
                $message->update(['forwarding_context' => null]);
            }

            if ($message->email_id !== null && Email::query()->active()->whereKey($message->email_id)->exists()) {
                MailboxNotifications::publish(new NewMessageReceived($message->email_id, $message->id));
            }
        }, attempts: 3);
    }
}
