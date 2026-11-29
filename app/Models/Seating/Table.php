<?php

namespace App\Models\Seating;

use App\Models\Events;
use App\Models\Guest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Table extends Model
{
    protected $table = 'tables';

    protected $fillable = [
        'event_id',
        'name',
        'capacity',
        'type',
        'shape',
        'position',
        'priority',
        'reserved_for',
        'location',
    ];

    /** Shapes a table can have; `round` is the default (Seating 1.5). */
    public const SHAPES = ['round', 'rectangular', 'imperial'];

    protected $attributes = [
        'shape' => 'round',
    ];

    protected $casts = [
        'position' => 'array',
        'capacity' => 'integer',
        'priority' => 'integer',
    ];

    /**
     * Get the event that owns the table.
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Events::class);
    }

    /**
     * Get all assignments for this table.
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(TableAssignment::class);
    }

    /**
     * Get assigned guests through assignments.
     */
    public function assignedGuests()
    {
        return $this->hasManyThrough(
            Guest::class,
            TableAssignment::class,
            'table_id',      // Foreign key on table_assignments table
            'id',            // Foreign key on guests table
            'id',            // Local key on tables table
            'guest_id'       // Local key on table_assignments table
        )->with(['tableAssignment', 'parent:id,name']);
    }

    /**
     * Scope: Filter by event
     */
    public function scopeForEvent($query, $eventId)
    {
        return $query->where('event_id', $eventId);
    }

    /**
     * Scope: Filter by type
     */
    public function scopeOfType($query, $type)
    {
        return $query->where('type', $type);
    }

    /**
     * Scope: Order by priority
     */
    public function scopeByPriority($query, $direction = 'desc')
    {
        return $query->orderBy('priority', $direction);
    }

    /**
     * Scope: With assigned guests count
     */
    public function scopeWithAssignedCount($query)
    {
        return $query->withCount('assignments as assigned_guests_count');
    }

    /**
     * Seats taken. A table loaded with withAssignedCount() already carries the number (one aggregate for the whole
     * list); any other table asks the database, which is what the single-table actions need to see fresh data.
     */
    public function assignedCount(): int
    {
        return array_key_exists('assigned_guests_count', $this->attributes)
            ? (int) $this->attributes['assigned_guests_count']
            : $this->assignments()->count();
    }

    /**
     * Check if table has available seats
     */
    public function hasAvailableSeats(): bool
    {
        return $this->assignedCount() < $this->capacity;
    }

    /**
     * Get number of available seats
     */
    public function getAvailableSeatsAttribute(): int
    {
        return $this->capacity - $this->assignedCount();
    }

    /**
     * Get occupancy percentage (0-100)
     */
    public function getOccupancyPercentageAttribute(): float
    {
        if ($this->capacity === 0) {
            return 0;
        }

        $assigned = $this->assignedCount();

        return round(($assigned / $this->capacity) * 100, 2);
    }

    /**
     * Check if table is full
     */
    public function isFull(): bool
    {
        return $this->assignedCount() >= $this->capacity;
    }

    /**
     * Check if guest can be assigned to this table
     */
    public function canAssignGuest(): bool
    {
        return $this->hasAvailableSeats();
    }

    /** Next seat number at this table: just the number (the screens and the export write "Seat 3" in the reader's language). */
    public function getNextSeatNumber(): string
    {
        $highest = $this->assignments()->pluck('seat_number')
            ->map(fn ($seat) => preg_match('/(\d+)\s*$/', (string) $seat, $m) ? (int) $m[1] : 0)
            ->max() ?? 0;

        return (string) ($highest + 1);
    }
}
