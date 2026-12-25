<?php

namespace App\Actions\InvoiceMessage;

use App\Models\InvoiceMessage;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Activitylog\Models\Activity;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Task 100 — the internal thread payload on the invoice screen. Reading it **advances the viewer's
 * read position**: the screen polls it every 30 seconds while visible, so what was shown has been
 * read.
 *
 * The status shown per message: "done" ⟵ "read" (by someone other than its sender) ⟵ "new". `isNew`
 * is something else: new to **this** viewer since their last visit.
 */
class BuildInvoiceThreadAction
{
    /** @return array<string, mixed> */
    public function handle(ServiceInvoice $invoice, User $viewer): array
    {
        $lastRead = (int) DB::table('invoice_thread_participants')
            ->where('user_id', $viewer->id)
            ->where('service_invoice_id', $invoice->id)
            ->value('last_read_message_id');

        // Deleted messages stay in the thread as "deleted by…" without their text. Task 208: a
        // private one reaches only its sender and recipient — and is never read on others' behalf.
        $messages = $invoice->messages()
            ->withTrashed()
            ->where(InvoiceMessage::visibleTo($viewer))
            ->with(['author:id,name', 'author.roles:id,name', 'actionedBy:id,name', 'media'])
            ->orderBy('id')
            ->get();

        InvoiceMessage::markRead($viewer, $invoice, (int) $messages->max('id'));

        $pointers = DB::table('invoice_thread_participants')
            ->where('service_invoice_id', $invoice->id)
            ->pluck('last_read_message_id', 'user_id');
        // Task 208: "read" on a private message comes only from a reader who can see it — someone
        // else's position moved past it without seeing it.
        $readerTokens = User::with('roles')->findMany($pointers->keys())
            ->mapWithKeys(fn (User $u) => [$u->id => ["user:{$u->id}", "role:{$u->roleName?->value}"]]);

        $deletedBy = Activity::query()
            ->where('subject_type', (new InvoiceMessage)->getMorphClass())
            ->whereIn('subject_id', $messages->filter->trashed()->pluck('id'))
            ->where('description', InvoiceMessage::LOG_DELETED)
            ->with('causer:id,name')
            ->get()
            ->mapWithKeys(fn (Activity $a) => [$a->subject_id => $a->causer?->name]);

        $mentionables = InvoiceMessage::mentionables($invoice);
        $labels = $mentionables->pluck('label', 'token');
        $gate = Gate::forUser($viewer);
        $canPost = $gate->allows('postMessage', $invoice);
        $canModerate = $gate->allows('moderateMessages', $invoice);

        return [
            'messages' => $messages->map(fn (InvoiceMessage $m) => [
                'id' => $m->id,
                'authorId' => $m->user_id,
                'authorName' => $m->user_id === null ? 'ملاحظة سابقة' : ($m->author?->name ?? '—'),
                'authorRole' => $m->author?->roleName?->label(),
                'body' => $m->trashed() ? null : $m->body,
                'privateTo' => $m->private_to === null ? null : ($labels[$m->private_to] ?? '—'),
                'createdAt' => $m->created_at?->toIso8601String(),
                'isNew' => $m->user_id !== null && $m->user_id !== $viewer->id && $m->id > $lastRead,
                'isRead' => $pointers->except([$m->user_id])->contains(fn ($pointer, $userId) => (int) $pointer >= $m->id
                    && ($m->private_to === null || in_array($m->private_to, $readerTokens[$userId] ?? [], true))),
                'actionedAt' => $m->actioned_at?->toIso8601String(),
                'actionedByName' => $m->actionedBy?->name,
                'editedAt' => $m->edited_at?->toIso8601String(),
                'deletedAt' => $m->deleted_at?->toIso8601String(),
                'deletedByName' => $deletedBy->get($m->id),
                'attachments' => $m->trashed() ? [] : $m->getMedia(InvoiceMessage::ATTACHMENTS)->map(fn (Media $media) => [
                    'id' => $media->id,
                    'name' => $media->file_name,
                    'url' => route('invoices.messages.attachment', ['message' => $m->id, 'media' => $media->id]),
                    'isImage' => str_starts_with((string) $media->mime_type, 'image/'),
                ])->values(),
                'canMarkActioned' => ! $m->trashed() && $m->user_id !== $viewer->id,
            ])->values(),
            'closedAt' => $invoice->messages_closed_at?->toIso8601String(),
            'closedByName' => $invoice->messagesClosedBy?->name,
            'canPost' => $canPost,
            'canModerate' => $canModerate,
            'mentionables' => $canPost
                ? $mentionables->reject(fn ($m) => $m['token'] === "user:{$viewer->id}")->values()
                : [],
        ];
    }
}
