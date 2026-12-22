<?php

namespace App\Services;

use App\Domain\Workflow\Workflow;
use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\FormSectionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Enums\SystemReferenceEnum;
use App\Exceptions\DomainError;
use App\Models\Booking;
use App\Models\BookingRestrictionDate;
use App\Models\BookingTypeHasStatement;
use App\Models\BookingValue;
use App\Models\Department;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\SystemReference;
use App\Models\User;
use App\Support\AccessScope;
use App\Support\AttachmentGuidance;
use App\Traits\CancelsBookingsOnRestrictionDates;
use Carbon\Carbon;

class SettingsService
{
    use CancelsBookingsOnRestrictionDates;

    public function __construct(private readonly AuditService $audit)
    {
    }

    /** Mirrors BookingSuperAdminManagementService::refuseManagedField, so the screen offers only what the server accepts. */
    private function canManageOptions(FormField $field): bool
    {
        return !$field->isMobileOwned()
            && !BookingTypeEnum::isMobileSyncedId((int) $field->booking_type_id)
            && !$field->isHandlerField()
            && $field->options_source === null
            && in_array((int) $field->field_type_id, FieldTypeEnum::choiceListTypeIds(), true);
    }

    /**
     * One booking type of one unit: its form, references and the people who run it. With a department of that unit
     * (2026-12-13, the service-areas screen per department), `managers` and `open_count` are that department's - see
     * managers() and Booking::scopeOfDepartments() - and everything else stays the unit's.
     */
    public function view(AccessScope $scope, int $unitId, int $bookingTypeId, ?int $departmentId = null): array
    {
        if (!$scope->canManageSettings($unitId, $bookingTypeId)) {
            $this->audit->denied('config.view', 'settings', "{$unitId}:{$bookingTypeId}", 'no_permission', $scope->user, ['unit_id' => $unitId, 'booking_type_id' => $bookingTypeId]);

            throw new DomainError('אין לך הרשאה לצפות בהגדרות תחום זה', 403);
        }

        if ($departmentId !== null && !Department::query()->whereKey($departmentId)->where('unit_id', $unitId)->exists()) {
            throw new DomainError('המחלקה אינה שייכת ליחידה שנבחרה', 422);
        }

        $fields = FormField::query()
            ->where('unit_id', $unitId)
            ->where('booking_type_id', $bookingTypeId)
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $usedBy = BookingValue::query()
            ->whereIn('form_field_id', $fields->modelKeys())
            ->selectRaw('form_field_id, COUNT(DISTINCT booking_id) AS bookings')
            ->groupBy('form_field_id')
            ->pluck('bookings', 'form_field_id');

        // A camp form belongs to the mobile app: nothing of it is edited from the web.
        $campType = BookingTypeEnum::isMobileSyncedId($bookingTypeId);

        return [
            'system_references' => SystemReference::query()
                ->where('unit_id', $unitId)
                ->where('booking_type_id', $bookingTypeId)
                ->orderBy('id')
                ->get()
                ->map(fn (SystemReference $reference): array => [
                    'id' => $reference->id,
                    'name' => $reference->name,
                    'title' => $reference->title,
                    'description' => $reference->description,
                    'field_type_id' => $reference->field_type_id,
                    // false from a save until the system references export writes it; null for a type the app does not get.
                    'is_exported' => $campType ? (bool) $reference->is_exported : null,
                    'value' => SystemReferenceEnum::isRestrictionDatesReference($bookingTypeId, (int) $reference->id)
                        ? array_replace($reference->decodedValue(), ['dates' => SystemReferenceEnum::getBookingRestrictionDates($bookingTypeId)])
                        : $reference->decodedValue(),
                ])
                ->all(),
            'form_fields' => $fields->map(fn (FormField $field): array => [
                'id' => $field->id,
                'parent_id' => $field->form_field_id,
                'field_name' => $field->field_name,
                'field_display_name' => $field->field_display_name,
                'field_type_id' => (int) $field->field_type_id,
                'is_required' => $field->is_required,
                'editable' => $field->editable,
                'position' => (int) $field->position,
                'section' => $field->sectionEnum()->value,
                'col_span' => (int) ($field->col_span ?? 1),
                'lookup_source' => $field->lookup_source,
                'autofill_key' => $field->autofill_key,
                'hint' => $field->hint,
                'help_url' => $field->help_url,
                'autofill_locked' => (bool) ($field->autofill_locked ?? true),
                'depends_on' => $field->depends_on,
                'version' => (int) $field->version,
                'used_by' => (int) ($usedBy[$field->id] ?? 0),
                'is_custom' => $field->isCustom(),
                'can_rename' => !$campType && !$field->isMobileOwned(),
                // The same line as renaming: a field the mobile app owns keeps the shape both sides agreed on.
                'can_edit_required' => !$campType && !$field->isMobileOwned(),
                'can_manage_options' => $this->canManageOptions($field),
            ])->all(),
            'can_edit_guidelines' => BookingSuperAdminManagementService::mayEditGuidelines($scope->user),
            'allows_attachments' => BookingTypeEnum::allowsRequesterAttachments($bookingTypeId),
            'attachments_required' => AttachmentGuidance::isRequiredFor($bookingTypeId),
            'can_edit_attachments_required' => BookingSuperAdminManagementService::mayEditAttachmentsRequired($scope->user, $bookingTypeId),
            // The blank form the requester downloads, fills by hand and scans back. A type with no note asks for none.
            'attachments_note' => AttachmentGuidance::noteFor($bookingTypeId),
            'attachments_template_url' => AttachmentGuidance::templateUrlFor($bookingTypeId),
            'sections' => FormSectionEnum::rows(),
            'options' => OptionField::query()
                ->whereIn('form_field_id', $fields->modelKeys())
                ->where('is_active', true)
                ->orderBy('id')
                ->get(['id', 'form_field_id', 'option_field_id', 'name', 'category_name', 'has_category', 'gender', 'code'])
                ->map(fn (OptionField $option): array => [
                    'id' => $option->id,
                    'form_field_id' => $option->form_field_id,
                    'parent_id' => $option->option_field_id,
                    'name' => $option->name,
                    'code' => $option->code,
                    'category_name' => $option->category_name,
                    'has_category' => $option->has_category,
                    'gender' => $option->gender,
                ])
                ->all(),
            'statement' => BookingTypeHasStatement::query()
                ->where('unit_id', $unitId)
                ->where('booking_type_id', $bookingTypeId)
                ->first(['id', 'statement', 'is_active', 'show_time']),
            'department_id' => $departmentId,
            'managers' => $this->managers($unitId, $bookingTypeId, $departmentId),
            'open_count' => Booking::query()
                ->where('unit_id', $unitId)
                ->where('booking_type_id', $bookingTypeId)
                ->whereNotIn('status_id', StatusBookingEnum::terminalIds())
                ->when($departmentId !== null, fn ($query) => $query->ofDepartments([$departmentId]))
                ->count(),
            'can_edit_global' => $scope->can('config.global'),
            // The operation settings and the blocked dates: the save writes the person's own unit, so only there.
            'can_edit_references' => $unitId === (int) $scope->user->unit_id && $scope->canManageSettings($unitId, $bookingTypeId),
            'has_blocking_dates' => BookingTypeEnum::hasRestrictionDates($bookingTypeId),
        ];
    }

    public function restrictionImpact(AccessScope $scope, int $systemReferenceId, array $dates): array
    {
        $reference = SystemReference::query()->findOrFail($systemReferenceId);

        if (!$scope->canManageSettings((int) $reference->unit_id, (int) $reference->booking_type_id)) {
            $this->audit->denied('config.restriction_impact', 'system_reference', $systemReferenceId, 'no_permission', $scope->user);

            throw new DomainError('אין לך הרשאה לנהל הגדרות בתחום זה', 403);
        }

        if (!SystemReferenceEnum::isRestrictionDatesReference((int) $reference->booking_type_id, (int) $reference->id)) {
            throw new DomainError('הגדרה זו אינה רשימת תאריכים חסומים', 422);
        }

        $dates = array_values(array_unique(array_map(
            fn ($date): string => is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : throw new DomainError('תאריך אינו תקין', 422),
            $dates
        )));

        $existing = BookingRestrictionDate::query()
            ->where('booking_type_id', $reference->booking_type_id)
            ->get()
            ->map(fn (BookingRestrictionDate $restriction): string => Carbon::parse($restriction->date)->toDateString())
            ->all();

        $newDates = array_values(array_diff($dates, $existing));

        return [
            'new_dates' => $newDates,
            'affected_count' => Booking::query()
                ->whereIn('id', $this->findBookingIdsOnRestrictedDates((int) $reference->booking_type_id, $newDates))
                ->count(),
        ];
    }

    /**
     * The people of the unit who hold a role on the booking type. With a department, a role held for ONE department
     * only - the control officers (RoleEnum::controlOfficerRoles(), the רמ"ד תו"ב) - counts only for a person of that
     * department; every other role serves the whole unit and is shown for each of its departments. A person left with
     * no role there is not listed.
     */
    private function managers(int $unitId, int $bookingTypeId, ?int $departmentId = null): array
    {
        $prefixes = [PermissionEnum::ADMIN, PermissionEnum::APPROVER, PermissionEnum::VICE_APPROVER, PermissionEnum::TRANSPORTATION_CONTROL_OFFICER, PermissionEnum::OUT_UNIT_FOOD_CONTROL_OFFICER];

        foreach (app(Workflow::class)->routeFor($bookingTypeId)?->roles() ?? [] as $role) {
            $prefixes[] = $role->toPermissionEnum();
        }

        $names = array_map(fn (PermissionEnum $permission): string => $permission->value . $bookingTypeId, $prefixes);

        $departmentOnly = $departmentId === null
            ? []
            : array_map(fn (RoleEnum $role): string => $role->toPermissionEnum()->value . $bookingTypeId, RoleEnum::controlOfficerRoles());

        return User::query()
            ->where('unit_id', $unitId)
            ->where('is_deleted', false)
            ->whereHas('permissions', fn ($permissions) => $permissions->whereIn('name', $names))
            ->with('permissions')
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $user): array => [
                'uuid' => $user->uuid,
                'full_name' => $user->full_name,
                'personal_number' => $user->personal_number,
                'roles' => $user->permissions
                    ->pluck('name')
                    ->filter(fn (string $name): bool => in_array($name, $names, true))
                    ->reject(fn (string $name): bool => in_array($name, $departmentOnly, true) && (int) $user->department_id !== $departmentId)
                    ->map(fn (string $name): string => rtrim(substr($name, 0, -strlen((string) $bookingTypeId)), '_'))
                    ->values()
                    ->all(),
            ])
            ->filter(fn (array $manager): bool => $manager['roles'] !== [])
            ->values()
            ->all();
    }
}
