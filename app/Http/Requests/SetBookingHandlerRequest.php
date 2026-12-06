<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SetBookingHandlerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'handler_uuid' => ['present', 'nullable', 'uuid'],
            'version' => ['required', 'integer', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $generic = 'אחד או יותר מהנתונים שנשלחו אינו תקין.';

        return [
            'handler_uuid.present' => $generic,
            'handler_uuid.uuid' => $generic,
            'version.required' => $generic,
            'version.integer' => $generic,
            'version.min' => $generic,
        ];
    }
}
