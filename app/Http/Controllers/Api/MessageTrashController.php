<?php

namespace App\Http\Controllers\Api;

use App\Events\MailboxFolderChanged;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Services\ForwardingRequests;
use App\Services\MailboxNotifications;
use App\Services\PanelMessages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MessageTrashController extends Controller
{
    public function __invoke(Request $request, int $message): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $actor || $actor->is_admin, 403);
        $request->validate(['expected_reset_revision' => ['required', 'integer', 'min:0']]);
        $expected = $request->integer('expected_reset_revision');
        $trash = $request->isMethod('PUT');

        return DB::transaction(function () use ($actor, $message, $expected, $trash) {
            $owner = ForwardingRequests::lockActor($actor);
            abort_if($owner->is_admin, 403);
            $letter = PanelMessages::for($owner)->lockForUpdate()->findOrFail($message, ['id', 'email_id', 'received_at']);
            $box = $owner->mailbox()->activePermanent()->lockForUpdate()->findOrFail($letter->email_id);
            $state = DB::table('mailbox_inbox_states')->where('email_id', $box->id);
            $current = $state->lockForUpdate()->first();
            // Retention can expire while this request waits for another writer.
            abort_if(Message::expiresAt($letter->received_at)->lte(now()), 404);
            $key = ['owner_user_id' => $owner->id, 'message_id' => $message];
            $mark = DB::table('mailbox_message_trash')->where($key);
            $trashed = $mark->exists();
            $result = ['message_id' => $message, 'folder' => $trashed ? 'trash' : 'inbox',
                'reset_revision' => (int) ($current->reset_revision ?? 0)];
            if ($trashed === $trash) {
                return response()->json($result);
            }
            if ($result['reset_revision'] !== $expected) {
                return response()->json($result, 409);
            }
            if ($trash) {
                DB::table('mailbox_message_trash')->insert($key + ['trashed_at' => now()->format('Y-m-d H:i:s.u')]);
            } else {
                $mark->delete();
            }
            $revision = (int) ($current->revision ?? 0) + 1;
            $versions = ['revision' => $revision, 'reset_revision' => $revision];
            if ($current) {
                $state->update($versions);
            } else {
                DB::table('mailbox_inbox_states')->insert(['email_id' => $box->id] + $versions);
            }
            MailboxNotifications::publish(new MailboxFolderChanged($box->id, $revision));

            return response()->json(['message_id' => $message, 'folder' => $trash ? 'trash' : 'inbox', 'reset_revision' => $revision]);
        }, attempts: 3);
    }
}
