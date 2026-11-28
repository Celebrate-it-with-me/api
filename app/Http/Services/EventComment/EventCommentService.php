<?php

namespace App\Http\Services\EventComment;

use App\Enums\EventCommentStatus;
use App\Http\Services\Logger\EventActivityLogger;
use App\Models\EventComment;
use App\Models\Events;
use App\Models\Guest;
use App\Models\User;
use Illuminate\Support\Collection;

class EventCommentService
{
    /**
     * Retrieves a collection of comments associated with a specific event, optionally filtered based on the provided criteria.
     *
     * @param  Events  $event  The event for which comments should be retrieved.
     * @param  array  $filters  Optional filters to refine the retrieved comments. Supported keys:
     *                          - `status`: The status of the comments to filter by.
     *                          - `pinned`: Whether to include only pinned comments.
     * - `favorite`:*/
    public function listForEvent(Events $event, array $filters = []): Collection
    {
        return EventComment::query()
            ->forEvent($event)
            ->notModerated()
            ->with(['authorable'])
            ->withStatus(data_get($filters, 'status'))
            ->pinned(data_get($filters, 'pinned'))
            ->favorite(data_get($filters, 'favorite'))
            ->orderByDesc('is_pinned')
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Retrieves a paginated collection of comments associated with a specific event, optionally filtered based on the provided criteria.
     *
     * @param  Events  $event  The event for which comments should be retrieved.
     * @param  array  $filters  Optional filters to refine the retrieved comments.
     * @param  int  $perPage  The number of items per page.
     */
    public function listForEventPaginated(Events $event, array $filters = [], int $perPage = 10)
    {
        return EventComment::query()
            ->forEvent($event)
            ->notModerated()
            ->when(isset($filters['status']), function ($query) use ($filters) {
                $query->withStatus(data_get($filters, 'status'));
            })
            ->when(isset($filters['pinned']), function ($query) use ($filters) {
                $query->pinned(filter_var($filters['pinned'], FILTER_VALIDATE_BOOLEAN));
            })
            ->when(isset($filters['favorite']), function ($query) use ($filters) {
                $query->favorite(filter_var($filters['favorite'], FILTER_VALIDATE_BOOLEAN));
            })
            ->search($filters['search'] ?? null)
            ->with(['authorable'])
            ->orderByDesc('is_pinned')
            ->orderBy('created_at', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->orderBy('id', ($filters['sort'] ?? 'newest') === 'oldest' ? 'asc' : 'desc')
            ->paginate($perPage);
    }

    /**
     * Totals for the organizer chips: every comment the organizer sees, ignoring list filters.
     *
     * @return array{total:int, visible:int, hidden:int, pendingReview:int, pinned:int, favorites:int}
     */
    public function countsForEvent(Events $event): array
    {
        $row = EventComment::query()
            ->forEvent($event)
            ->notModerated()
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('COUNT(*) FILTER (WHERE status = ?) as visible', [EventCommentStatus::VISIBLE->value])
            ->selectRaw('COUNT(*) FILTER (WHERE status = ?) as hidden', [EventCommentStatus::HIDDEN->value])
            ->selectRaw('COUNT(*) FILTER (WHERE status = ?) as pending_review', [EventCommentStatus::PENDING_REVIEW->value])
            ->selectRaw('COUNT(*) FILTER (WHERE is_pinned) as pinned')
            ->selectRaw('COUNT(*) FILTER (WHERE is_favorite) as favorites')
            ->toBase()
            ->first();

        return [
            'total' => (int) $row->total,
            'visible' => (int) $row->visible,
            'hidden' => (int) $row->hidden,
            'pendingReview' => (int) $row->pending_review,
            'pinned' => (int) $row->pinned,
            'favorites' => (int) $row->favorites,
        ];
    }

    /**
     * Retrieves a collection of publicly visible comments associated with a specific event, with pagination.
     *
     * @param  Events  $event  The event for which publicly visible comments should be retrieved.
     * @param  int  $perPage  The number of items per page.
     */
    public function listPublicForEvent(Events $event, int $perPage = 10)
    {
        return EventComment::query()
            ->forEvent($event)
            ->notModerated()
            ->where('status', EventCommentStatus::VISIBLE->value)
            ->with(['authorable'])
            ->orderByDesc('is_pinned')
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    /**
     * Creates a new comment for a given event as a guest user.
     *
     * @param  Events  $event  The event to which the comment should be associated.
     * @param  Guest  $guest  The guest user creating the comment.
     * @param  string  $commentText  The text content of the comment.
     * @param  bool  $requiresApproval  Specifies whether the comment requires approval before it becomes visible. Defaults to false.
     * @return EventComment The newly created comment instance associated with the event and guest user.
     */
    public function createAsGuest(Events $event, Guest $guest, string $commentText, bool $requiresApproval = false): EventComment
    {
        $status = $requiresApproval
            ? EventCommentStatus::PENDING_REVIEW
            : EventCommentStatus::VISIBLE;

        $comment = EventComment::create([
            'event_id' => $event->id,
            'authorable_type' => $guest->getMorphClass(),
            'authorable_id' => $guest->id,
            'comment' => $commentText,
            'status' => $status->value,
            'is_pinned' => false,
            'is_favorite' => false,
        ]);

        EventActivityLogger::logOnce($event->id, 'comment_added', $guest, $comment, ['name' => $guest->name]);

        return $comment;
    }

    /**
     * Creates a new comment for a specified event, authored by the given user, and marked as visible.
     *
     * @param  Events  $event  The event to which the comment will be associated.
     * @param  User  $user  The user who is the author of the comment.
     * @param  string  $commentText  The content of the comment to be created.
     * @return EventComment The newly created comment instance.
     */
    public function createAsOrganizer(Events $event, User $user, string $commentText): EventComment
    {
        return EventComment::create([
            'event_id' => $event->id,
            'authorable_type' => $user->getMorphClass(),
            'authorable_id' => $user->id,
            'comment' => $commentText,
            'status' => EventCommentStatus::VISIBLE->value,
            'is_pinned' => false,
            'is_favorite' => false,
        ]);
    }

    /**
     * Update comment moderation status.
     */
    public function updateStatus(EventComment $comment, EventCommentStatus $status): EventComment
    {
        $comment->status = $status->value;
        $comment->save();

        return $comment;
    }

    /**
     * Toggle pinned flag.
     */
    public function togglePinned(EventComment $comment): EventComment
    {
        $comment->is_pinned = ! $comment->is_pinned;
        $comment->save();

        return $comment;
    }

    /**
     * Toggle favorite flag.
     */
    public function toggleFavorite(EventComment $comment): EventComment
    {
        $comment->is_favorite = ! $comment->is_favorite;
        $comment->save();

        return $comment;
    }

    /**
     * Soft delete a comment.
     */
    public function delete(EventComment $comment): void
    {
        $comment->delete();
    }
}
