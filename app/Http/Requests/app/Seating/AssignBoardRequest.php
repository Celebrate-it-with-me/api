<?php

namespace App\Http\Requests\app\Seating;

use Illuminate\Validation\Validator;

/** `party_id` or `guest_ids` (exactly one), the target `table_id` and an optional `version`. */
class AssignBoardRequest extends BoardRequest
{
    public function rules(): array
    {
        return [
            'table_id' => ['required', 'integer'],
            'party_id' => ['nullable', ...$this->guestRule()],
            'guest_ids' => ['nullable', 'array', 'min:1', 'max:500'],
            'guest_ids.*' => $this->guestRule(),
            'version' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($this->filled('party_id') === $this->filled('guest_ids')) {
                $v->errors()->add('party_id', __('seating.board.validation.one_of_party_or_guests'));
            }
        });
    }
}
