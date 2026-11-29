<?php

namespace App\Http\Resources\AppResources\Seating;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TableResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'event_id' => $this->event_id,
            'name' => $this->name,
            'capacity' => $this->capacity,
            'type' => $this->type,
            'shape' => $this->shape ?? 'round',
            'position' => $this->position,
            'priority' => $this->priority,
            'reserved_for' => $this->reserved_for,
            'location' => $this->location,

            // Computed attributes: all from the same count of seated guests who are still alive
            'assigned_count' => $this->assignedCount(),
            'available_seats' => $this->available_seats,
            'occupancy_percentage' => $this->occupancy_percentage,
            'is_full' => $this->isFull(),

            // Assigned guests (when loaded)
            'assigned_guests' => SeatGuestResource::collection($this->whenLoaded('assignedGuests')),

            // Metadata
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
