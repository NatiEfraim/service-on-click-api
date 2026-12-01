<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** The whole set of booking-type ids a unit or a department is wired to; what is sent replaces what was there. */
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
            // An empty list is legal: it clears every assignment. Whether each id names a booking type is OrgService's check.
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
