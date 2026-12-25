<?php

namespace App\Actions\InvoiceMessage;

use App\Models\InvoiceMessage;
use App\Models\ServiceInvoice;
use App\Models\User;
use App\Notifications\InvoiceMessagePostedNotification;
use App\Support\BranchNotifiables;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Task 100 — a message in a service invoice's internal thread: from the invoice screen, or from the
 * "internal notes" field in the POS (the first message on creation, and a new one on edit — never a
 * replacement).
 *
 * Mentions are not stored: "@name" in the text is for display, and the tokens are consumed here —
 * they add the mentioned employee to the thread and notify their targets.
 *
 * Task 208: a private message ($privateTo) goes only to its recipient — only they are notified and
 * added as a participant, and mentions in it have no effect: the mentioned person will not see it.
 */
class PostInvoiceMessageAction
{
    /**
     * @param  list<string>  $mentions  Validated `role:accountant` / `role:branch-admin` / `user:{id}` tokens
     * @param  list<UploadedFile>  $attachments
     * @param  string|null  $privateTo  One validated token of the same format
     */
    public function handle(ServiceInvoice $invoice, User $author, ?string $body, array $mentions = [], array $attachments = [], ?string $privateTo = null): InvoiceMessage
    {
        $body = filled($body) ? trim($body) : null;
        $mentions = $privateTo !== null ? [$privateTo] : $mentions;

        return DB::transaction(function () use ($invoice, $author, $body, $mentions, $attachments, $privateTo) {
            // Earlier authors and the invoice owner are notified of a public reply — not of a
            // private one.
            $watcherIds = $privateTo !== null ? collect() : $invoice->messages()->whereNotNull('user_id')->distinct()->pluck('user_id')->push($invoice->user_id);

            $message = $invoice->messages()->create(['user_id' => $author->id, 'body' => $body, 'private_to' => $privateTo]);

            foreach ($attachments as $file) {
                $message->addMedia($file)->toMediaCollection(InvoiceMessage::ATTACHMENTS);
            }

            InvoiceMessage::markRead($author, $invoice, $message->id);

            $mentionedIds = collect($mentions)
                ->filter(fn (string $token) => str_starts_with($token, 'user:'))
                ->map(fn (string $token) => (int) substr($token, 5));
            $mentionedRoles = collect($mentions)
                ->filter(fn (string $token) => str_starts_with($token, 'role:'))
                ->map(fn (string $token) => substr($token, 5))
                ->values()
                ->all();

            // The mentioned person becomes a participant — which gives them the right to see the
            // thread and an unread counter. Read position 0: the whole thread is new to them.
            DB::table('invoice_thread_participants')->insertOrIgnore($mentionedIds->map(fn (int $id) => [
                'user_id' => $id,
                'service_invoice_id' => $invoice->id,
                'last_read_message_id' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());

            $recipients = User::query()
                ->whereIn('id', $watcherIds->concat($mentionedIds)->filter())
                ->get()
                ->concat($mentionedRoles === [] ? [] : BranchNotifiables::forBranch((int) $invoice->branch_id, $mentionedRoles))
                ->unique('id')
                ->reject(fn (User $user) => $user->id === $author->id);

            Notification::send($recipients, new InvoiceMessagePostedNotification(
                $invoice->invoice_number,
                $invoice->id,
                $author->name,
                $body,
            ));

            return $message;
        });
    }
}
