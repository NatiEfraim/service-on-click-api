<?php

namespace Database\Seeders\ProdSeeders;

use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\SystemDomainEnum;
use App\Enums\UnitEnum;
use App\Models\FormField;
use App\Support\PhoneNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class IctFormFieldSeeder extends Seeder
{
    private const NETWORK_LABEL = 'רשת';

    private const PHONE_REGEX = PhoneNumber::RULE;

    private const COMPUTER_NAME_OR_IP_REGEX = 'regex:/^(?:(?:AI0099a?|AI0058|AI5095|AI5000)-[A-Za-z0-9]{4,7}|(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d))$/i';

    public function run(): void
    {
        try {
            DB::beginTransaction();

            $this->seedSoftwareInstallFields();
            $this->seedPrinterInstallFields();
            $this->seedEmailFaultFields();
            $this->seedUserRenameFields();
            $this->seedUserOpenFields();
            $this->seedUserMoveFields();
            $this->seedNetworkFoldersFields();
            $this->seedInstallationNotesFields();

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('IctFormFieldSeeder failed: ' . $e->getMessage());
            throw $e;
        }
    }

    private function seedSoftwareInstallFields(): void
    {
        $id = BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'network', self::NETWORK_LABEL, FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור רשת'], position: 10);
        $this->computerNameOrIp($id, 20);
        $this->create($id, 'software_name', 'שם התוכנה', FieldTypeEnum::MULTI_SELECT, true, [
            'required' => 'יש לבחור לפחות תוכנה אחת',
        ], position: 30, hint: 'ניתן לבחור יותר מתוכנה אחת');
    }

    private function seedPrinterInstallFields(): void
    {
        $id = BookingTypeEnum::PRINTER_INSTALL_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'network', self::NETWORK_LABEL, FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור רשת'], position: 10);
        $this->computerNameOrIp($id, 20);
        $this->create($id, 'printer_model', 'דגם המדפסת', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור דגם מדפסת'], position: 30);
        $this->create($id, 'install_type', 'סוג ההתקנה', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור סוג התקנה'], position: 40);
        $this->create($id, 'printer_ip', 'כתובת IP של המדפסת', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין כתובת IP למדפסת מחוברת',
            'regex:/^(\d{1,3}\.){3}\d{1,3}$/' => 'יש להזין כתובת IP תקינה, לדוגמה 10.0.0.1',
        ], position: 50, dependsOn: ['field' => 'install_type', 'values' => ['מדפסת מחוברת']]);
    }

    private function seedEmailFaultFields(): void
    {
        $id = BookingTypeEnum::EMAIL_FAULT_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->computerName($id, 10);
        $this->create($id, 'fault_type', 'סוג התקלה', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור סוג תקלה'], position: 20);
        $this->create($id, 'details', 'פירוט התקלה', FieldTypeEnum::TEXT_AREA, true, [
            'required' => 'יש לפרט את התקלה',
            'string' => 'פורמט אינו תקין',
        ], position: 30);
    }

    private function seedUserRenameFields(): void
    {
        $id = BookingTypeEnum::USER_RENAME_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'username_prefix', 'קידומת', FieldTypeEnum::SELECT, true, [
            'required' => 'יש לבחור קידומת',
        ], position: 5, hint: 'הקידומת שלפני שם המשתמש');
        $this->create($id, 'new_username', 'שם משתמש חדש', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין שם משתמש חדש',
            'string' => 'פורמט אינו תקין',
            'max:255' => 'ניתן להזין עד 255 תווים',
        ], position: 10, hint: 'ההמשך שאחרי הקידומת שנבחרה');
    }

    private function seedUserOpenFields(): void
    {
        $id = BookingTypeEnum::USER_OPEN_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'personal_number', 'מ.א', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין מספר אישי',
            'regex:/^\d{5,9}$/' => 'מספר אישי חייב להכיל 5 עד 9 ספרות',
        ], position: 10, lookupSource: 'person', hint: 'אע"צ - יש להוסיף את הקידומת 9 לפני המספר האישי');
        $this->create($id, 'personal_id', 'ת.ז', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין מספר תעודת זהות',
            'regex:/^\d{9}$/' => 'תעודת זהות חייבת להכיל 9 ספרות בדיוק',
        ], position: 20, autofillKey: 'personal_id');
        $this->text($id, 'first_name', 'שם פרטי', 'יש להזין שם פרטי', position: 30, autofillKey: 'first_name');
        $this->text($id, 'last_name', 'שם משפחה', 'יש להזין שם משפחה', position: 40, autofillKey: 'last_name');
        $this->text($id, 'rank', 'דרגה', 'יש להזין דרגה', position: 50, autofillKey: 'rank');
        $this->create($id, 'service_type', 'סוג שירות', FieldTypeEnum::SELECT, true, [
            'required' => 'יש לבחור סוג שירות',
        ], position: 55, autofillKey: 'service_type');
        $this->create($id, 'phone', 'טלפון נייד', FieldTypeEnum::TEL, true, [
            'required' => 'יש להזין מספר טלפון',
            self::PHONE_REGEX => 'מספר טלפון לא תקין',
        ], position: 60, autofillKey: 'phone', autofillLocked: false);
        $this->create($id, 'unit', 'יחידה', FieldTypeEnum::TEXT, true, [
            'required' => 'יש לבחור יחידה',
            'string' => 'פורמט אינו תקין',
            'max:100' => 'ניתן להזין עד 100 תווים',
        ], position: 65, optionsSource: 'units', autofillKey: 'unit');
        $this->create($id, 'department', 'מחלקה', FieldTypeEnum::TEXT, true, [
            'required' => 'יש לבחור מחלקה',
            'string' => 'פורמט אינו תקין',
            'max:100' => 'ניתן להזין עד 100 תווים',
        ], position: 70, optionsSource: 'unit_departments', dependsOn: ['field' => 'unit'], autofillKey: 'department');
        $this->text($id, 'branch', 'ענף', 'יש להזין ענף', position: 80, autofillKey: 'branch', autofillLocked: false);
        $this->text($id, 'section', 'מדור', 'יש להזין מדור', position: 90, autofillKey: 'section', autofillLocked: false);
        $this->text($id, 'role', 'תפקיד', 'יש להזין תפקיד', position: 100);
        $this->create($id, 'network', self::NETWORK_LABEL, FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור רשת'], position: 110);
        $this->create($id, 'security_declaration', 'קראתי את הנחיות ביטחון המידע ואני מאשר/ת', FieldTypeEnum::CHECKBOX, true, [
            'accepted' => 'יש לאשר את הצהרת ביטחון המידע',
        ], position: 120, helpUrl: config('services.ict.infosec_guidelines_url'));
    }

    private function seedUserMoveFields(): void
    {
        $id = BookingTypeEnum::USER_MOVE_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->text($id, 'ou_upper', 'OU עליון', 'יש להזין OU עליון', position: 10);
        $this->text($id, 'ou_lower', 'OU תחתון', 'יש להזין OU תחתון', position: 20);
        $this->create($id, 'permissions_removal_ack', 'אני מאשר/ת - בעת העברת היחידה יוסרו לי ההרשאות הקיימות', FieldTypeEnum::CHECKBOX, true, [
            'accepted' => 'יש לאשר את הסרת ההרשאות',
        ], position: 30);
    }

    private function seedNetworkFoldersFields(): void
    {
        $id = BookingTypeEnum::NETWORK_FOLDERS_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'network', self::NETWORK_LABEL, FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור רשת'], position: 10);
        $this->text($id, 'folder_path', 'נתיב התיקייה', 'יש להזין את נתיב התיקייה', max: 500, position: 20);
        $this->create($id, 'access_type', 'סוג ההרשאה', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור סוג הרשאה'], position: 30);
        $this->create($id, 'justification', 'הצדקה לבקשה', FieldTypeEnum::TEXT_AREA, true, [
            'required' => 'יש לפרט את ההצדקה לבקשה',
            'string' => 'פורמט אינו תקין',
            'max:1000' => 'ניתן להזין עד 1000 תווים',
        ], position: 40);
    }

    private function seedInstallationNotesFields(): void
    {
        if ($id = BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId()) {
            $this->notes($id, 40);
        }

        if ($id = BookingTypeEnum::PRINTER_INSTALL_BOOKING->getBookingTypeId()) {
            $this->notes($id, 60);
        }
    }

    private function computerName(int $bookingTypeId, int $position): void
    {
        $this->text($bookingTypeId, 'computer_name', 'שם מחשב', 'יש להזין שם מחשב', position: $position);
    }

    private function computerNameOrIp(int $bookingTypeId, int $position): void
    {
        $this->create($bookingTypeId, 'computer_name', 'שם המחשב או כתובת IP', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין שם מחשב או כתובת IP',
            'string' => 'פורמט אינו תקין',
            self::COMPUTER_NAME_OR_IP_REGEX => 'שם המחשב חייב להתחיל ב-AI0099, AI0099a, AI0058, AI5095 או AI5000, ואחריו מקף ו-4 עד 7 אותיות באנגלית או ספרות - או כתובת IP תקינה',
            'max:15' => 'ניתן להזין עד 15 תווים',
        ], position: $position, hint: 'למשל AI0099-1234, או כתובת IP כמו 10.0.0.1');
    }

    private function notes(int $bookingTypeId, int $position): void
    {
        $this->create($bookingTypeId, 'notes', 'הערות', FieldTypeEnum::TEXT_AREA, false, [
            'string' => 'פורמט אינו תקין',
            'max:2000' => 'ניתן להזין עד 2000 תווים',
        ], position: $position);
    }

    private function text(int $bookingTypeId, string $fieldName, string $displayName, string $requiredMessage, int $max = 255, int $position = 0, ?string $autofillKey = null, bool $autofillLocked = true): void
    {
        $this->create($bookingTypeId, $fieldName, $displayName, FieldTypeEnum::TEXT, true, [
            'required' => $requiredMessage,
            'string' => 'פורמט אינו תקין',
            "max:{$max}" => "ניתן להזין עד {$max} תווים",
        ], position: $position, autofillKey: $autofillKey, autofillLocked: $autofillLocked);
    }

    private function create(
        int $bookingTypeId,
        string $fieldName,
        string $displayName,
        FieldTypeEnum $fieldType,
        bool $required,
        array $validations = [],
        int $position = 0,
        ?string $hint = null,
        ?string $helpUrl = null,
        ?string $lookupSource = null,
        ?string $autofillKey = null,
        bool $autofillLocked = true,
        ?array $dependsOn = null,
        ?string $optionsSource = null,
    ): void {
        $formField = FormField::query()
            ->where('booking_type_id', $bookingTypeId)
            ->where('unit_id', UnitEnum::H->getUnitId())
            ->where('field_name', $fieldName)
            ->first();

        [$floor, $ceiling] = SystemDomainEnum::ICT->fieldRange();

        if ($formField && ((int) $formField->id < $floor || (int) $formField->id > $ceiling)) {
            throw new \RuntimeException(
                "IctFormFieldSeeder: field '{$fieldName}' sits at id {$formField->id}, outside the תקשוב block {$floor}-{$ceiling} - "
                . 'renumber first (docs/frontend-system-domains-guide.md).'
            );
        }

        if (!$formField) {
            $formField = new FormField([
                'booking_type_id' => $bookingTypeId,
                'unit_id' => UnitEnum::H->getUnitId(),
                'field_name' => $fieldName,
            ]);
            $formField->id = FormField::nextSeededIdFor(SystemDomainEnum::ICT);
        }

        $formField->fill([
            'field_display_name' => $displayName,
            'field_type_id' => $fieldType->getFieldTypeId(),
            'is_required' => $required,
            'field_validations' => empty($validations) ? null : $validations,
            'editable' => false,
            'is_input' => false,
            'position' => $position,
            'hint' => $hint,
            'help_url' => $helpUrl,
            'lookup_source' => $lookupSource,
            'autofill_key' => $autofillKey,
            'autofill_locked' => $autofillLocked,
            'depends_on' => $dependsOn,
            'options_source' => $optionsSource,
        ])->save();
    }
}
