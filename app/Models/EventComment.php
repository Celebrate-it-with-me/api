<?php

namespace App\Models;

use App\Enums\EventCommentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class EventComment extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'event_comments';

    protected $fillable = [
        'event_id',

        // New polymorphic author
        'authorable_type',
        'authorable_id',

        // Content
        'comment',

        // Moderation + UX
        'status',
        'is_pinned',
        'is_favorite',

        // Staff moderation (admin A6)
        'hidden_at',
        'hidden_by',
    ];

    protected $casts = [
        'is_pinned' => 'boolean',
        'is_favorite' => 'boolean',
        'status' => EventCommentStatus::class,
        'hidden_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Events::class, 'event_id', 'id');
    }

    public function authorable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Query scopes
     */
    public function scopeVisible($query)
    {
        return $query->where('status', EventCommentStatus::VISIBLE->value);
    }

    public function scopeHidden($query)
    {
        return $query->where('status', EventCommentStatus::HIDDEN->value);
    }

    /** Not hidden by staff moderation: what guests and organizers may see (admin A6). */
    public function scopeNotModerated($query)
    {
        return $query->whereNull($query->qualifyColumn('hidden_at'));
    }

    public function scopePinned($query, ?bool $pinned = null)
    {
        return is_null($pinned) ? $query : $query->where('is_pinned', $pinned);
    }

    public function scopeFavorites($query)
    {
        return $query->where('is_favorite', true);
    }

    public function scopeForEvent($query, Events $event)
    {
        return $query->where('event_id', $event->id);
    }

    public function scopeWithStatus($query, $status)
    {
        if (! $status) {
            return $query;
        }

        $normalizedStatus = $status instanceof EventCommentStatus
            ? $status->value
            : EventCommentStatus::from((string) $status)->value;

        return $query->where('status', $normalizedStatus);
    }

    public function scopeFavorite($query, ?bool $favorite = null)
    {
        return is_null($favorite) ? $query : $query->where('is_favorite', $favorite);
    }

    /**
     * Case- and accent-insensitive match on the message or on the author's name (guest or user).
     * On PostgreSQL both sides are folded with translate() (no extension needed); other drivers fall back to plain LIKE.
     */
    public function scopeSearch($query, ?string $term)
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }

        $accented = 'áéíóúüñàèìòùâêîôûäëïöÁÉÍÓÚÜÑÀÈÌÒÙÂÊÎÔÛÄËÏÖ';
        $plain = 'aeiouunaeiouaeiouaeioaeiouunaeiouaeiouaeio';
        $fold = fn (string $column) => $query->getConnection()->getDriverName() === 'pgsql'
            ? "lower(translate({$column}, '{$accented}', '{$plain}'))"
            : "lower({$column})";

        $folded = mb_strtolower(Str::ascii($term));
        $like = '%' . addcslashes($folded, '\\%_') . '%';

        return $query->where(function ($q) use ($like, $fold) {
            $q->whereRaw($fold($q->qualifyColumn('comment')) . ' like ?', [$like])
                ->orWhereHasMorph('authorable', [Guest::class, User::class], function ($a) use ($like, $fold) {
                    $a->whereRaw($fold($a->qualifyColumn('name')) . ' like ?', [$like]);
                });
        });
    }
}
