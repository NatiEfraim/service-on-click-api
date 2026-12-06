<?php

namespace App\Http\Requests;

use App\Services\HatchUploadService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Only the shape of the request is settled here - how many files, how big altogether, and which card they belong to.
 * Whether a single file may be taken is HatchUploadService's to answer, one file at a time, so that one bad file
 * does not turn away the others sent with it.
 */
class UploadHatchFilesRequest extends FormRequest
{
    /** The route already allows the super admin alone. */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', 'string', 'in:' . implode(',', HatchUploadService::kinds())],
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*' => ['required', 'file', 'max:' . (int) (HatchUploadService::MAX_FILE_BYTES / 1024)],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $total = 0;

                foreach ((array) $this->file('files', []) as $file) {
                    $total += (int) $file->getSize();
                }

                if ($total > HatchUploadService::MAX_REQUEST_BYTES) {
                    $validator->errors()->add('files', 'סך כל הקבצים גדול מ-' . (int) (HatchUploadService::MAX_REQUEST_BYTES / 1024 / 1024) . 'MB');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'kind.required' => 'יש לציין לאיזה סוג ייבוא הקבצים שייכים',
            'kind.in' => 'סוג הייבוא אינו מוכר',
            'files.required' => 'לא נבחרו קבצים',
            'files.min' => 'לא נבחרו קבצים',
            'files.max' => 'אפשר להעלות עד 50 קבצים בבקשה אחת',
            'files.*.max' => 'קובץ גדול מ-' . (int) (HatchUploadService::MAX_FILE_BYTES / 1024 / 1024) . 'MB',
        ];
    }
}
