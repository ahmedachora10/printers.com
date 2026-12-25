<?php

namespace App\Http\Controllers;

use App\Http\Requests\User\StoreUserAttachmentRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 86: employee file attachments. The files are on private storage with no direct link to any
 * of them — every download goes through here after a policy check, exactly like transfer receipts.
 */
class UserAttachmentController extends Controller
{
    /**
     * The attachment list as JSON — the dialog reads it and refreshes it after every upload or
     * deletion.
     */
    public function index(User $user): JsonResponse
    {
        Gate::authorize('viewAttachments', $user);

        return response()->json([
            'attachments' => $this->attachments($user),
        ]);
    }

    public function store(StoreUserAttachmentRequest $request, User $user): RedirectResponse
    {
        Gate::authorize('manageAttachments', $user);

        DB::transaction(function () use ($request, $user): void {
            foreach ($request->file('files') as $file) {
                $user->addMedia($file)->toMediaCollection(User::ATTACHMENTS_COLLECTION);
            }
        });

        return back()->with('success', 'تم رفع المرفقات بنجاح');
    }

    /**
     * Streams the file after verifying it is an attachment of **this** user, not merely one with a
     * valid id.
     */
    public function download(User $user, Media $media, Request $request): Response
    {
        Gate::authorize('viewAttachments', $user);

        return $this->ownedMedia($user, $media)->toInlineResponse($request);
    }

    public function destroy(User $user, Media $media): RedirectResponse
    {
        Gate::authorize('manageAttachments', $user);

        $this->ownedMedia($user, $media)->delete();

        return back()->with('success', 'تم حذف المرفق');
    }

    /**
     * The id alone is not enough: media belonging to another user (or an invoice) is not streamed
     * through the route of a user the caller may view.
     */
    private function ownedMedia(User $user, Media $media): Media
    {
        abort_unless(
            $media->model_type === $user->getMorphClass()
                && (int) $media->model_id === $user->id
                && $media->collection_name === User::ATTACHMENTS_COLLECTION,
            404,
        );

        return $media;
    }

    /** @return list<array<string, mixed>> */
    private function attachments(User $user): array
    {
        return $user->getMedia(User::ATTACHMENTS_COLLECTION)
            ->map(fn (Media $media) => [
                'id' => $media->id,
                'name' => $media->file_name,
                'size' => $media->size,
                'mimeType' => $media->mime_type,
                'uploadedAt' => $media->created_at?->toISOString(),
                'downloadUrl' => route('users.attachments.download', [$user->id, $media->id]),
            ])
            ->values()
            ->all();
    }
}
