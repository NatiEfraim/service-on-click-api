<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POST …/infosec-guidelines: the real הנחיות ביטחון המידע PDF (role check in the controller - the three commanders only). */
class UploadInfosecGuidelinesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'יש לצרף קובץ PDF',
            'file.file' => 'יש לצרף קובץ PDF',
            'file.mimes' => 'קובץ ההנחיות חייב להיות PDF',
            'file.max' => 'גודל קובץ מרבי הוא 10MB',
        ];
    }
}
