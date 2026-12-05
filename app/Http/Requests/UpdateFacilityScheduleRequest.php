<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFacilityScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'confirmation_token' => ['sometimes', 'nullable', 'string', 'size:64'],
            'reservation_moves' => ['sometimes', 'array'],
            'reservation_moves.*.id' => ['required', 'integer', 'distinct', 'min:1'],
            'reservation_moves.*.facility_time_slot_id' => ['required', 'integer', 'min:1'],
            'reservation_moves.*.reservation_date' => ['required', 'date_format:Y-m-d'],
            'day_of_week' => ['sometimes', 'required', 'integer', 'between:0,6'],
            'start_time' => ['sometimes', 'required', 'date_format:H:i'],
            'end_time' => ['sometimes', 'required', 'date_format:H:i'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
