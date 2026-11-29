<?php

namespace App\Http\Requests\app\Seating;

use Illuminate\Validation\Validator;

/** One of `guest_ids`, `table_id` or `all: true`. `version` is mandatory for the last two (checked by the controller). */
class UnassignBoardRequest extends BoardRequest
{
    public function rules(): array
    {
        return [
            'guest_ids' => ['nullable', 'array', 'min:1', 'max:500'],
            'guest_ids.*' => $this->guestRule(),
            'table_id' => ['nullable', 'integer'],
            'all' => ['nullable', 'boolean'],
            'version' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $forms = (int) $this->filled('guest_ids') + (int) $this->filled('table_id') + (int) ($this->boolean('all'));
            if ($forms !== 1) {
                $v->errors()->add('guest_ids', __('seating.board.validation.one_unassign_form'));
            }
        });
    }

    public function needsVersion(): bool
    {
        return ! $this->filled('guest_ids');
    }
}
