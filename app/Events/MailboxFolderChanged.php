<?php

namespace App\Events;

use App\Models\Email;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;

#[Tries(0)]
#[Backoff(2, 5, 15, 60, 300)]
class MailboxFolderChanged implements ShouldBroadcast
{
    public bool $afterCommit = false;

    public function __construct(
        private readonly int $mailboxId,
        private readonly int $resetRevision,
    ) {}

    public function broadcastOn(): array
    {
        return Email::activePermanent()->whereKey($this->mailboxId)->exists()
            ? [new PrivateChannel('mailbox.'.$this->mailboxId)] : [];
    }

    public function broadcastAs(): string
    {
        return 'mailbox.folder-changed';
    }

    public function broadcastWith(): array
    {
        return ['reset_revision' => $this->resetRevision];
    }
}
