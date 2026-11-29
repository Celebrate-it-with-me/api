<?php

namespace App\Http\Requests\app\Seating;

use Illuminate\Validation\Rule;

/** Shared rules of the Seating 1.5 board writes: ids must be live guests of the event. */
abstract class BoardRequest extends SeatingRequest
{
    protected function guestRule(): array
    {
        return ['integer', Rule::exists('guests', 'id')->where('event_id', $this->event()->id)->whereNull('deleted_at')];
    }

    public function version(): ?string
    {
        $version = $this->input('version');

        return is_string($version) && $version !== '' ? $version : null;
    }
}
