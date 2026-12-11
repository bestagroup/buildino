<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreGuestVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'guest' => [
                'required',
                'array',
            ],

            'guest.first_name' => [
                'required',
                'string',
                'max:255',
            ],

            'guest.last_name' => [
                'required',
                'string',
                'max:255',
            ],

            'guest.mobile' => [
                'nullable',
                'string',
                'max:20',
            ],

            'guest.national_code' => [
                'nullable',
                'string',
                'max:20',
            ],

            'guest.vehicle_plate' => [
                'nullable',
                'string',
                'max:255',
            ],

            'expected_entry_at' => [
                'required',
                'date',
            ],

            'description' => [
                'nullable',
                'string',
                'max:5000',
            ],
        ];
    }

}
