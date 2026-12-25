<?php

namespace App\Http\Controllers;

use App\Actions\InvoiceMessage\PostInvoiceMessageAction;
use App\Http\Controllers\Concerns\BuildsPagedProps;
use App\Http\Requests\InvoiceMessage\StoreInvoiceMessageRequest;
use App\Models\InvoiceMessage;
use App\Models\ServiceInvoice;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 100 — the internal thread on a service invoice. The payload itself is built in
 * InvoiceController::show (BuildInvoiceThreadAction); only writing is here.
 */
class InvoiceMessageController extends Controller
{
    use BuildsPagedProps;

    /**
     * Task 209 — the notes list on its own, newest first, each leading to its invoice. Visible by
     * the thread's own rule: the viewer's branch, reviewers every thread, an employee the threads
     * of their invoices and those they took part in — and private ones for their sender and
     * recipient alone.
     */
    public function index(Request $request): InertiaResponse
    {
        $user = $request->user();
        abort_unless(self::seesList($user), 403);

        // Task 219: navigation from the invoice screen walks the list as it was left.
        $filters = $request->only(self::FILTERS);
        $request->session()->put(self::LIST_FILTERS_SESSION_KEY, $filters);

        // Task 223: one row per invoice, showing its last message.
        $threads = InvoiceMessage::threadsFor($user, $filters)->orderByDesc('last_id')->paginate(30);
        $last = InvoiceMessage::with(['author:id,name', 'invoice:id,invoice_number,branch_id,messages_closed_at'])
            ->findMany(collect($threads->items())->pluck('last_id'))
            ->keyBy('id');

        $names = User::whereIn('id', $last
            ->pluck('private_to')
            ->filter(fn ($token) => str_starts_with((string) $token, 'user:'))
            ->map(fn ($token) => (int) substr($token, 5)))
            ->pluck('name', 'id');
        $privateLabel = fn (?string $token) => $token === null ? null
            : (InvoiceMessage::ROLE_LABELS[$token] ?? $names[(int) substr($token, 5)] ?? '—');

        return Inertia::render('invoices/messages', [
            'messages' => $this->pagedProp($threads, function (InvoiceMessage $thread) use ($last, $privateLabel, $user) {
                $m = $last[$thread->last_id];

                return [
                    'invoiceId' => $m->service_invoice_id,
                    'invoiceNumber' => $m->invoice?->invoice_number,
                    'authorName' => $m->user_id === null ? 'ملاحظة سابقة' : ($m->author?->name ?? '—'),
                    'body' => $m->body,
                    'privateTo' => $privateLabel($m->private_to),
                    'createdAt' => $m->created_at?->toIso8601String(),
                    'messageCount' => (int) $thread->message_count,
                    'unreadCount' => (int) $thread->unread_count,
                    // Task 221: closing from the list, under the same permission as on the invoice
                    // screen.
                    'closedAt' => $m->invoice?->messages_closed_at?->toIso8601String(),
                    'canClose' => $m->invoice !== null && Gate::forUser($user)->allows('moderateMessages', $m->invoice),
                ];
            }),
            'filters' => $filters,
            // Task 220: only the authors of what the viewer sees in the list.
            'authors' => User::whereIn('id', InvoiceMessage::query()->listedFor($user)->select('invoice_messages.user_id'))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u) => ['value' => (string) $u->id, 'label' => $u->name]),
        ]);
    }

    public const LIST_FILTERS_SESSION_KEY = 'invoices.messages_filters';

    private const FILTERS = ['from', 'to', 'author', 'read', 'closed'];

    /** Whoever opens the notes list (and has unread ones counted — Task 222). */
    public static function seesList(User $user): bool
    {
        return Gate::forUser($user)->allows('review', ServiceInvoice::class) || (bool) $user->roleName?->isEmployee();
    }

    /**
     * Task 219 — previous/next note: the list's threads under its saved filters, in its order (last
     * message, newest first). "Next" is what comes below. The invoice's position is taken from the
     * last message the viewer sees in it, so it keeps a position even after leaving the filter
     * (once read).
     *
     * @return array{prevId: ?int, nextId: ?int, fromMessages: true}
     */
    public static function neighbourIds(User $user, int $invoiceId): array
    {
        $current = InvoiceMessage::query()->listedFor($user)->where('invoice_messages.service_invoice_id', $invoiceId)->max('invoice_messages.id');
        $threads = fn () => DB::query()->fromSub(InvoiceMessage::threadsFor($user, session(self::LIST_FILTERS_SESSION_KEY, [])), 't');

        return [
            'prevId' => $current ? $threads()->where('last_id', '>', $current)->orderBy('last_id')->value('service_invoice_id') : null,
            'nextId' => $current ? $threads()->where('last_id', '<', $current)->orderByDesc('last_id')->value('service_invoice_id') : null,
            'fromMessages' => true,
        ];
    }

    public function store(StoreInvoiceMessageRequest $request, ServiceInvoice $invoice, PostInvoiceMessageAction $action): RedirectResponse
    {
        Gate::authorize('postMessage', $invoice);

        $action->handle(
            $invoice,
            $request->user(),
            $request->validated('body'),
            $request->validated('mentions', []),
            $request->file('attachments', []),
            $request->validated('private_to'),
        );

        return back();
    }

    /** Editing is for the branch manager and super admin, and the old text is kept in the log. */
    public function update(Request $request, InvoiceMessage $message): RedirectResponse
    {
        Gate::authorize('moderateMessages', $message->invoice);
        abort_unless($message->isVisibleTo($request->user()), 404);

        $body = trim($request->validate(
            ['body' => ['required', 'string', 'max:2000']],
            ['body.required' => 'نص الرسالة مطلوب.', 'body.max' => 'الرسالة يجب ألا تتجاوز 2000 حرف.'],
        )['body']);

        DB::transaction(function () use ($request, $message, $body) {
            activity('invoices')
                ->causedBy($request->user())
                ->performedOn($message)
                ->withProperties(['old' => $message->body, 'new' => $body])
                ->log(InvoiceMessage::LOG_EDITED);

            $message->update(['body' => $body, 'edited_at' => now()]);
        });

        return back();
    }

    /** A soft delete: the message stays in the thread as "deleted by…", with its text in the log. */
    public function destroy(Request $request, InvoiceMessage $message): RedirectResponse
    {
        Gate::authorize('moderateMessages', $message->invoice);
        abort_unless($message->isVisibleTo($request->user()), 404);

        DB::transaction(function () use ($request, $message) {
            activity('invoices')
                ->causedBy($request->user())
                ->performedOn($message)
                ->withProperties(['old' => $message->body])
                ->log(InvoiceMessage::LOG_DELETED);

            $message->delete();
        });

        return back();
    }

    public function toggleActioned(Request $request, InvoiceMessage $message): RedirectResponse
    {
        Gate::authorize('actionMessage', [$message->invoice, $message]);
        abort_unless($message->isVisibleTo($request->user()), 404);

        $message->update($message->actioned_at === null
            ? ['actioned_at' => now(), 'actioned_by' => $request->user()->id]
            : ['actioned_at' => null, 'actioned_by' => null]);

        return back();
    }

    /** Closing and reopening the thread — the invoice log (LogsActivity) keeps who and when. */
    public function toggleClosed(Request $request, ServiceInvoice $invoice): RedirectResponse
    {
        Gate::authorize('moderateMessages', $invoice);

        $invoice->update($invoice->messages_closed_at === null
            ? ['messages_closed_at' => now(), 'messages_closed_by' => $request->user()->id]
            : ['messages_closed_at' => null, 'messages_closed_by' => null]);

        return back();
    }

    /** The attachment is on private storage, streamed only to those who see the thread. */
    public function attachment(Request $request, InvoiceMessage $message, Media $media): Response
    {
        Gate::authorize('viewMessages', $message->invoice);
        abort_unless($message->isVisibleTo($request->user()), 404);

        abort_unless($media->model_type === $message->getMorphClass() && (int) $media->model_id === $message->id, 404);

        return $media->toInlineResponse($request);
    }
}
