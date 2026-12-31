<?php

namespace App\Http\Requests;

use App\Domain\Org\OrgRules;
use App\Models\Unit;
use App\Models\User;
use App\Services\AuditService;
use App\Services\UserService;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    private const PERSONAL_NUMBER_REGEX = '/^\d{7,8}$/';

    public function authorize(): bool
    {
        if (Auth::user()?->isSuperAdmin()) {
            return true;
        }

        $personalNumber = trim((string) $this->input('personal_number'));

        app(AuditService::class)->denied('user.create', 'user', $personalNumber === '' ? null : mb_substr($personalNumber, 0, 20), 'no_permission', Auth::user(), ['unit_id' => Auth::user()?->unit_id]);

        return false;
    }

    protected function prepareForValidation(): void
    {
        if (!Auth::user()?->hasRole('super_admin')) {
            $this->merge(['unit_id' => Auth::user()?->unit_id]);
        }

        $this->merge([
            'personal_number' => trim((string) $this->input('personal_number')),
            'personal_id' => trim((string) $this->input('personal_id')) ?: null,
            'full_name' => trim((string) $this->input('full_name')),
            'phone' => PhoneNumber::clean($this->input('phone')),
        ]);
    }

    public function fromVatican(): array
    {
        return $this->vaticanAnswer() ?? [];
    }

    public function returningPerson(): ?User
    {
        return once(fn (): ?User => $this->vaticanAnswer() === [] ? User::inactiveWithNumber((string) $this->input('personal_number')) : null);
    }

    private function vaticanAnswer(): ?array
    {
        return once(function (): ?array {
            $personalNumber = (string) $this->input('personal_number');

            return preg_match(self::PERSONAL_NUMBER_REGEX, $personalNumber) === 1 ? app(UserService::class)->newUserFromVatican($personalNumber) : [];
        });
    }

    public function rules(): array
    {
        $fromVatican = $this->fromVatican();

        return [
            'personal_number' => [
                'required',
                'regex:' . self::PERSONAL_NUMBER_REGEX,
                Rule::unique('users', 'personal_number')->ignore($this->returningPerson()?->id),
                $this->refuseWhileVaticanIsSilent(...),
                $this->refuseTakenIdNumber(...),
            ],
            'personal_id' => isset($fromVatican['personal_id']) ? ['nullable'] : ['nullable', $this->refuseTypedIdNumber(...)],
            'full_name' => isset($fromVatican['full_name']) ? ['nullable'] : ['required', 'max:30', "regex:/^[א-ת'\-\s]+$/u"],
            'phone' => isset($fromVatican['phone']) ? ['nullable'] : ['nullable', PhoneNumber::RULE],
            'unit_id' => ['bail', 'required', 'integer', Rule::exists('units', 'id')->where('in_system', true), $this->refuseUnitThatIsNotReady(...)],
            'department_id' => [
                'nullable',
                'integer',
                Rule::exists('departments', 'id')->where(fn ($query) => $query->where('unit_id', $this->input('unit_id'))->where('is_active', true)),
            ],
        ];
    }

    private function refuseWhileVaticanIsSilent(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->vaticanAnswer() === null) {
            $fail('לא ניתן לגשת ל-Vatican כרגע, נסו שוב בעוד כמה דקות');
        }
    }

    private function refuseTakenIdNumber(string $attribute, mixed $value, Closure $fail): void
    {
        $personalId = $this->fromVatican()['personal_id'] ?? null;

        if ($personalId === null) {
            return;
        }

        $holder = User::query()->where('personal_id', $personalId)->whereNotNull('personal_number')->where('personal_number', '!=', $value)->value('personal_number');

        if ($holder !== null) {
            $fail("משתמש עם אותה תעודת זהות כבר קיים במערכת, במספר אישי {$holder}");
        }
    }

    private function refuseTypedIdNumber(string $attribute, mixed $value, Closure $fail): void
    {
        $returning = $this->returningPerson();
        $refusal = filled($returning?->personal_id) && $returning->personal_id !== $value
            ? 'למספר האישי הזה כבר שמורה תעודת זהות אחרת. כדי להשאיר אותה יש להשאיר את השדה ריק'
            : User::refusalForIdNumber((string) $value, $returning);

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    private function refuseUnitThatIsNotReady(string $attribute, mixed $value, Closure $fail): void
    {
        $refusal = Unit::query()->find((int) $value)?->refusalForPeople();

        if ($refusal !== null) {
            $fail($refusal);
        }
    }

    public function messages(): array
    {
        return [
            'personal_number.required' => 'מספר אישי אינו תקין',
            'personal_number.regex' => 'מספר אישי אינו תקין',
            'personal_number.unique' => 'משתמש עם מספר אישי זה כבר קיים',
            'full_name.required' => 'שם מלא הוא שדה חובה ואינו יכול לעלות על 30 תווים',
            'full_name.max' => 'שם מלא הוא שדה חובה ואינו יכול לעלות על 30 תווים',
            'full_name.regex' => 'שם מלא יכול להכיל אותיות בעברית בלבד',
            'phone.regex' => 'מספר טלפון אינו תקין (נייד 05, קו 02/03/04/08/09 או 07)',
            'unit_id.required' => 'יש לבחור יחידה',
            'unit_id.integer' => 'יש לבחור יחידה',
            'unit_id.exists' => OrgRules::UNIT_NOT_CREATED,
            'department_id.integer' => 'המחלקה אינה שייכת ליחידה שנבחרה',
            'department_id.exists' => 'המחלקה אינה שייכת ליחידה שנבחרה',
        ];
    }
}
