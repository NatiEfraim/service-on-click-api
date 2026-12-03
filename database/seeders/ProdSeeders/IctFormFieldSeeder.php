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

/**
 * Form fields for the תקשוב installation, fault and user-management types (ids 20-25), as the product's sheet (מחשוב.xlsx)
 * describes them: hints, a help link on the infosec declaration, person-lookup autofill on פתיחת משתמש (locked fields and an
 * editable phone), and the printer IP that depends on "מדפסת מחוברת". Uses updateOrCreate so the seeder is safe to re-run.
 * Options are in IctOptionFieldSeeder; the software and printer-model lists are a temporary five each until the product
 * owner sends the real ones.
 */
class IctFormFieldSeeder extends Seeder
{
    private const NETWORK_LABEL = 'רשת';

    private const PHONE_REGEX = PhoneNumber::RULE;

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

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('IctFormFieldSeeder failed: ' . $e->getMessage());
            throw $e;
        }
    }

    // ---------------------------------------------------------------------------
    // התקנות
    // ---------------------------------------------------------------------------

    private function seedSoftwareInstallFields(): void
    {
        $id = BookingTypeEnum::SOFTWARE_INSTALL_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'network', self::NETWORK_LABEL, FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור רשת'], position: 10);
        $this->computerName($id, 20);
        // a temporary list of five (IctOptionFieldSeeder) until the product owner sends the real one
        $this->create($id, 'software_name', 'שם התוכנה', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור תוכנה'], position: 30);
    }

    private function seedPrinterInstallFields(): void
    {
        $id = BookingTypeEnum::PRINTER_INSTALL_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        $this->create($id, 'network', self::NETWORK_LABEL, FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור רשת'], position: 10);
        $this->computerName($id, 20);
        // a temporary list of five (IctOptionFieldSeeder) until the product owner sends the real one
        $this->create($id, 'printer_model', 'דגם המדפסת', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור דגם מדפסת'], position: 30);
        $this->create($id, 'install_type', 'סוג ההתקנה', FieldTypeEnum::SELECT, true, ['required' => 'יש לבחור סוג התקנה'], position: 40);
        // the sheet: "אם מדובר על מדפסת מחוברת שימלאו" - shown and required only for a connected printer
        $this->create($id, 'printer_ip', 'כתובת IP של המדפסת', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין כתובת IP למדפסת מחוברת',
            'regex:/^(\d{1,3}\.){3}\d{1,3}$/' => 'יש להזין כתובת IP תקינה, לדוגמה 10.0.0.1',
        ], position: 50, dependsOn: ['field' => 'install_type', 'values' => ['מדפסת מחוברת']]);
    }

    // ---------------------------------------------------------------------------
    // תקלות
    // ---------------------------------------------------------------------------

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

    // ---------------------------------------------------------------------------
    // ניהול משתמשים
    // ---------------------------------------------------------------------------

    private function seedUserRenameFields(): void
    {
        $id = BookingTypeEnum::USER_RENAME_BOOKING->getBookingTypeId();
        if (!$id) {
            return;
        }

        // 2026-12-01 (the testers' note 2, resolved): the prefix is a CHOICE of two, never free text; the typed part
        // is only what comes after it. The two options live in IctOptionFieldSeeder - and, like any select options,
        // the admins may manage them on the settings screen.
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

        // 2026-12-01: the lookup key is the PERSONAL NUMBER (מ.א) - Vatican is keyed by it, so it finds people the
        // system never met. Typing it looks the person up and fills the fields below (מותיקן).
        $this->create($id, 'personal_number', 'מ.א', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין מספר אישי',
            'regex:/^\d{5,9}$/' => 'מספר אישי חייב להכיל 5 עד 9 ספרות',
        ], position: 10, lookupSource: 'person', hint: 'אע"צ - יש להוסיף את הקידומת 9 לפני המספר האישי');
        // מותיקן, נעול (locked once the person is found). Text, not a number: an ID number may start with 0.
        $this->create($id, 'personal_id', 'ת.ז', FieldTypeEnum::TEXT, true, [
            'required' => 'יש להזין מספר תעודת זהות',
            'regex:/^\d{9}$/' => 'תעודת זהות חייבת להכיל 9 ספרות בדיוק',
        ], position: 20, autofillKey: 'personal_id');
        $this->text($id, 'first_name', 'שם פרטי', 'יש להזין שם פרטי', position: 30, autofillKey: 'first_name');
        $this->text($id, 'last_name', 'שם משפחה', 'יש להזין שם משפחה', position: 40, autofillKey: 'last_name');
        // מותיקן, נעול - the rank object's name as Vatican serves it; for a person Vatican holds no rank for, the
        // lookup returns null and the screen asks the person to type it (דרגה לא התקבלה מהוותיקן - יש להזין ידנית).
        $this->text($id, 'rank', 'דרגה', 'יש להזין דרגה', position: 50, autofillKey: 'rank');
        // 2026-12-03: Vatican's population, mirrored by name (IctOptionFieldSeeder). It is what decides whether the
        // request waits for ביטחון מידע before the desk queue - see App\Domain\Workflow\InfosecGate.
        $this->create($id, 'service_type', 'סוג שירות', FieldTypeEnum::SELECT, true, [
            'required' => 'יש לבחור סוג שירות',
        ], position: 55, autofillKey: 'service_type');
        // מותיקן, ניתן לעריכה
        $this->create($id, 'phone', 'טלפון נייד', FieldTypeEnum::TEL, true, [
            'required' => 'יש להזין מספר טלפון',
            self::PHONE_REGEX => 'מספר טלפון לא תקין',
        ], position: 60, autofillKey: 'phone', autofillLocked: false);
        // 2026-12-01: the unit first, then a department OF THAT UNIT - both lists come LIVE from the org tables the
        // super admin manages (options_source), so the form always offers exactly what the org screen holds. The value
        // stored is the chosen display name (plain text).
        // מותיקן, נעול - the unit then a department OF THAT UNIT; Vatican's unit/division name prefills and locks the
        // select where it matches an org option (else it stays open for the requester to pick).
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
        // 2026-12-03: מותיקן but OPEN - a branch/section is often spelled with digits ("ענף 3", "מדור 12") and the
        // registry's own spelling is not always the one the requester needs. Only letters-and-digits free text is
        // asked of it (no regex beyond string/max), so 0-9 pass.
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
        // First person - the requester confirms for THEMSELF (the testers' note 4 on the forms).
        $this->create($id, 'permissions_removal_ack', 'אני מאשר/ת - בעת העברת היחידה יוסרו לי ההרשאות הקיימות', FieldTypeEnum::CHECKBOX, true, [
            'accepted' => 'יש לאשר את הסרת ההרשאות',
        ], position: 30);
    }

    // ---------------------------------------------------------------------------
    // תיקיות רשת
    // ---------------------------------------------------------------------------

    /**
     * 2026-12-03: every request here waits for ביטחון מידע before the desk queue (BookingTypeEnum::infosecGatedCases).
     * The field list is the one the requirements sheet implies; the product owner is still to confirm it.
     */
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

    // ---------------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------------

    private function computerName(int $bookingTypeId, int $position): void
    {
        $this->text($bookingTypeId, 'computer_name', 'שם מחשב', 'יש להזין שם מחשב', position: $position);
    }

    /** A required free-text field with the usual messages: letters, digits and punctuation up to $max characters. */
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

        // Every תקשוב field lives inside its own block (SystemDomainEnum::ICT->fieldRange()); a row outside it means
        // an un-renumbered database or a cross-system mixup - stop loudly instead of corrupting another id space.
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
            // An array: the model casts the column (json_encode here would double-encode it into a JSON string).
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
