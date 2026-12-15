<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncBookingTypesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'booking_type_ids' => ['present', 'array', 'max:200'],
            'booking_type_ids.*' => ['integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'booking_type_ids.present' => 'יש לשלוח את רשימת סוגי הקריאות (גם ריקה)',
            'booking_type_ids.array' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'booking_type_ids.max' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'booking_type_ids.*.integer' => 'אחד או יותר מסוגי הקריאות שנשלחו אינו תקין',
        ];
    }
}
