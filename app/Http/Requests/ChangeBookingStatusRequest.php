<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ChangeBookingStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }

    public function rules(): array
    {
        return [
            'status_id' => ['required', 'integer'],
            'version' => ['required', 'integer', 'min:1'],
            'comment' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'values' => ['nullable', 'array', 'max:20'],
            'values.*' => ['nullable', 'string', 'max:1000'],
            'supplier_details' => ['nullable', 'array', 'max:10'],
            'supplier_details.*' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'status_id.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'status_id.integer' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'version.required' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'version.integer' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'version.min' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'comment.string' => 'ההערה אינה תקינה.',
            'comment.max' => 'ההערה ארוכה מדי.',
            'idempotency_key.max' => 'מפתח הפעולה ארוך מדי.',
            'values.array' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'values.max' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'values.*.string' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'values.*.max' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'supplier_details' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
            'supplier_details.*' => 'אחד או יותר מהנתונים שנשלחו אינו תקין.',
        ];
    }
}
