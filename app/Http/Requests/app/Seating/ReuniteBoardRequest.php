<?php

namespace App\Http\Requests\app\Seating;

/** `party_id`, an optional `table_id` (the server picks one without it) and the `version` (checked by the controller). */
class ReuniteBoardRequest extends BoardRequest
{
    public function rules(): array
    {
        return [
            'party_id' => ['required', ...$this->guestRule()],
            'table_id' => ['nullable', 'integer'],
            'version' => ['nullable', 'string', 'max:64'],
        ];
    }
}
