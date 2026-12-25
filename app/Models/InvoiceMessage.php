<?php

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Task 100 — a message in a service invoice's internal thread. Not replaced: a new one is a new
 * row. Editing and (soft) deleting are for the branch manager and super admin alone, with the old
 * text and who did it in activity_log — no duplicated *_by columns here.
 *
 * It reaches no print payload: the thread is a separate prop on the invoice screen, not a field in
 * InvoiceResource.
 */
class InvoiceMessage extends Model implements HasMedia
{
    use InteractsWithMedia, SoftDeletes;

    public const ATTACHMENTS = 'attachments';

    public const LOG_EDITED = 'edited invoice message';

    public const LOG_DELETED = 'deleted invoice message';

    /** The two roles that can be mentioned or sent a private message, by their tokens. */
    public const ROLE_LABELS = ['role:accountant' => 'المحاسب', 'role:branch-admin' => 'مدير الفرع'];

    protected $fillable = [
        'service_invoice_id',
        'user_id',
        'body',
        'private_to',
        'actioned_at',
        'actioned_by',
        'edited_at',
    ];

    protected $casts = [
        'actioned_at' => 'datetime',
        'edited_at' => 'datetime',
    ];

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ATTACHMENTS)
            ->useDisk('local')
            ->acceptsMimeTypes(ServiceInvoice::RECEIPT_MIME_TYPES);
    }

    /** @return BelongsTo<ServiceInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(ServiceInvoice::class, 'service_invoice_id');
    }

    /** NULL = the migrated Task 95 note. @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actionedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actioned_by');
    }

    /**
     * The number of unread messages per invoice: after the user's read position, not from them. The
     * migrated note (without an author) does not count as new to anyone — otherwise every invoice
     * with an old note would have carried a badge for every reviewer on migration day.
     *
     * @param  list<int>  $invoiceIds
     * @return array<int, int> service_invoice_id ⇒ the count, zeros absent
     */
    public static function unreadCounts(User $user, array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        return static::query()
            ->withReadPointer($user)
            ->whereIn('invoice_messages.service_invoice_id', $invoiceIds)
            ->whereRaw(self::UNREAD_SQL, [$user->id])
            ->where(self::visibleTo($user))
            ->groupBy('invoice_messages.service_invoice_id')
            ->selectRaw('invoice_messages.service_invoice_id, count(*) as unread')
            ->pluck('unread', 'service_invoice_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }

    /**
     * The single "unread by the viewer" condition (unreadCounts, the notes list, the sidebar
     * counter): after their read position, not from them, and not a migrated note. Needs
     * withReadPointer, and the only binding is the viewer's id.
     */
    public const UNREAD_SQL = 'invoice_messages.user_id IS NOT NULL AND invoice_messages.user_id <> ? AND invoice_messages.id > COALESCE(p.last_read_message_id, 0)';

    /** The viewer's read position in each message's thread, as `p`. */
    public function scopeWithReadPointer(Builder $query, User $user): void
    {
        $query->leftJoin('invoice_thread_participants as p', fn ($join) => $join
            ->on('p.service_invoice_id', '=', 'invoice_messages.service_invoice_id')
            ->where('p.user_id', $user->id));
    }

    /**
     * Task 209 — what the notes list shows the viewer: the messages they may see (visibleTo) in
     * their branch; reviewers get all threads, and an employee the threads of their invoices and
     * those they took part in.
     */
    public function scopeListedFor(Builder $query, User $user): void
    {
        $reviewer = Gate::forUser($user)->allows('review', ServiceInvoice::class);

        $query->where(self::visibleTo($user))
            ->whereHas('invoice', fn ($q) => $q
                ->when(! $user->roleName->isSuperAdmin(), fn ($q) => $q->where('branch_id', $user->branchId))
                ->when(! $reviewer, fn ($q) => $q->where(fn ($q) => $q
                    ->where('user_id', $user->id)
                    ->orWhereExists(fn ($p) => $p->from('invoice_thread_participants')
                        ->whereColumn('invoice_thread_participants.service_invoice_id', 'service_invoices.id')
                        ->where('invoice_thread_participants.user_id', $user->id)))));
    }

    /**
     * Tasks 223/220 — the notes list's threads, one row per invoice: the last message, their count
     * and the unread ones, with the list's filters. Unordered: the list and the navigation (219)
     * order by last_id.
     *
     * @param  array<string, mixed>  $filters  from, to, author, read (read|unread), closed (1|0)
     */
    public static function threadsFor(User $user, array $filters): Builder
    {
        $unread = 'SUM(CASE WHEN '.self::UNREAD_SQL.' THEN 1 ELSE 0 END)';

        return static::query()
            ->listedFor($user)
            ->withReadPointer($user)
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->whereDate('invoice_messages.created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->whereDate('invoice_messages.created_at', '<=', $to))
            ->when(in_array($filters['closed'] ?? null, ['0', '1'], true), fn ($q) => $q->whereHas('invoice', fn ($q) => $filters['closed'] === '1'
                ? $q->whereNotNull('messages_closed_at')
                : $q->whereNull('messages_closed_at')))
            ->groupBy('invoice_messages.service_invoice_id')
            ->select('invoice_messages.service_invoice_id')
            ->selectRaw('MAX(invoice_messages.id) as last_id, COUNT(*) as message_count')
            ->selectRaw("{$unread} as unread_count", [$user->id])
            ->when($filters['author'] ?? null, fn ($q, $author) => $q->havingRaw('SUM(CASE WHEN invoice_messages.user_id = ? THEN 1 ELSE 0 END) > 0', [(int) $author]))
            ->when(in_array($filters['read'] ?? null, ['read', 'unread'], true), fn ($q) => $q->havingRaw($unread.($filters['read'] === 'unread' ? ' > 0' : ' = 0'), [$user->id]));
    }

    /**
     * Task 208 — the single visibility condition for every read of the messages: public ones for
     * everyone who sees the thread, and private ones (private_to) for their sender and whoever they
     * were sent to alone — a specific person, or everyone holding the role in the invoice's branch.
     * The branch manager and the super admin see all messages (decision of 30/10/2026) — the branch
     * itself is guarded by the invoice's permission.
     */
    public static function visibleTo(User $user): Closure
    {
        if ($user->roleName?->isSuperAdmin() || $user->roleName?->isBranchAdmin()) {
            return fn ($q) => $q;
        }

        $tokens = array_filter(["user:{$user->id}", $user->roleName ? "role:{$user->roleName->value}" : null]);

        return fn ($q) => $q->whereNull('invoice_messages.private_to')
            ->orWhere('invoice_messages.user_id', $user->id)
            ->orWhereIn('invoice_messages.private_to', $tokens);
    }

    public function isVisibleTo(User $user): bool
    {
        return static::withTrashed()->whereKey($this->id)->where(self::visibleTo($user))->exists();
    }

    /**
     * Moves the user's read position forward to $messageId (and makes them a participant if they
     * are not one).
     */
    public static function markRead(User $user, ServiceInvoice $invoice, int $messageId): void
    {
        DB::table('invoice_thread_participants')->upsert(
            [[
                'user_id' => $user->id,
                'service_invoice_id' => $invoice->id,
                'last_read_message_id' => $messageId,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['user_id', 'service_invoice_id'],
            ['last_read_message_id', 'updated_at'],
        );
    }

    /**
     * Who can be mentioned in this invoice's thread: the two roles, then its branch's active users
     * — both the @ list in the UI and the server's validation rule are built from it.
     *
     * @return Collection<int, array{token: string, label: string}>
     */
    public static function mentionables(ServiceInvoice $invoice): Collection
    {
        // The branch manager is its owner (branches.owner_id), not whoever holds users.branch_id.
        $ownerId = $invoice->branch?->owner_id;

        $users = User::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('branch_id', $invoice->branch_id)
                ->when($ownerId, fn ($q) => $q->orWhere('id', $ownerId)))
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['branch-admin', 'accountant', 'employee']))
            ->orderBy('name')
            ->get(['id', 'name']);

        return collect(self::ROLE_LABELS)
            ->map(fn (string $label, string $token) => ['token' => $token, 'label' => $label])
            ->values()
            ->concat($users->map(fn (User $user) => ['token' => "user:{$user->id}", 'label' => $user->name]));
    }
}
