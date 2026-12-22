<?php

namespace App\Services;

use App\Domain\Config\FormFieldRules;
use App\Domain\Config\OptionChangeSet;
use App\Enums\BookingTypeEnum;
use App\Enums\FormFieldEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\PaginationEnum;
use App\Enums\PayloadSectionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatementShowTimeEnum;
use App\Enums\UnitEnum;
use App\Exceptions\DomainError;
use App\Http\Resources\IndexSelectsResource;
use App\Http\Resources\SelectOptionResource;
use App\Http\Resources\UserWithPermissionIconResource;
use App\Models\BookingTypeHasRole;
use App\Models\BookingTypeHasStatement;
use App\Models\BookingType;
use App\Models\BookingValue;
use App\Models\Department;
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\Unit;
use App\Models\User;
use App\Support\AttachmentGuidance;
use App\Support\PermissionRules;
use App\Traits\AuditsConfigChanges;
use App\Traits\AuditsPermissionChanges;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Str;
use App\Support\PeopleSearch;


class BookingSuperAdminManagementService
{
    use AuditsConfigChanges;
    use AuditsPermissionChanges;

    protected array $selectedFieldTypeIds;
    const MIN_LEN = 1;
    const MAX_LEN = 9;


    public function __construct(private readonly StorageService $storageService)
    {
        $this->selectedFieldTypeIds = [FieldTypeEnum::SELECT->value, FieldTypeEnum::RADIO->value, FieldTypeEnum::CHECKBOX->value, FieldTypeEnum::MULTI_SELECT->value];
    }


    /**
     * The commander flags of the super admin's screen, keyed by the payload flag they arrive under. One source of
     * truth: the request class validates against it and assignAdminRole writes from it.
     *
     * @return array<string, RoleEnum>
     */
    public static function commanderFlags(): array
    {
        $flags = [];

        foreach (RoleEnum::commanderRoles() as $commander) {
            $flags['is_' . $commander->toSpatieRoleName()] = $commander;
        }

        return $flags;
    }

    public function assignAdminRole(array $validated = []): mixed
    {
        try {

            $this->assertTargetManageable($this->grantTargetOf($validated));

            DB::beginTransaction();

            $user = $this->resolveAdminUser(validated: $validated);

            if (is_null($user)) {
                DB::rollBack();
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $permissionsBefore = $this->permissionNamesOf($user);

            $commanderFlags = self::commanderFlags();

            foreach ($validated['role_assignments'] as $assignment) {
                $bookingTypeId = (int) $assignment['booking_type_id'];

                foreach ($commanderFlags as $flagKey => $roleEnum) {
                    if (!array_key_exists($flagKey, $assignment)) {
                        continue;
                    }

                    $isGranted = (bool) $assignment[$flagKey];
                    $role = Role::where('id', $roleEnum->value)->first();
                    $permission = Permission::where('name', $roleEnum->toPermissionEnum()->keyForId($bookingTypeId))->first();

                    if (!$role || ($isGranted && (!$permission || !app(PermissionRules::class)->hasLink($roleEnum->value, $bookingTypeId)))) {
                        DB::rollBack();
                        return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                    }

                    if ($isGranted) {
                        $user->assignRole($role);
                        $user->givePermissionTo($permission);
                    } elseif ($permission) {
                        $user->revokePermissionTo($permission);
                    }
                }
            }

            foreach ($commanderFlags as $roleEnum) {
                $this->cleanupRolePermissions(user: $user, rolePrefix: $roleEnum->toPermissionEnum()->trimSuffix());
            }

            $this->auditPermissionChange($user, $permissionsBefore, $validated['reason'] ?? null);
            DB::commit();
            return $this->getAdminsWithPermission(identifier: $user->personal_number);
        } catch (DomainError $e) {
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());          
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** The three system commanders, and the super admins - whom the super admin sees and nobody changes (2026-12-21). */
    public function getAdmins(?string $identifier = null, array $filters = []): HttpStatusCodeEnum|LengthAwarePaginator
    {
        try {

            $query = User::role(array_map(fn (RoleEnum $role): int => $role->value, [RoleEnum::SUPER_ADMIN, ...RoleEnum::commanderRoles()]))
                ->listedFor(Auth::user())
                ->where('is_deleted', false)
                // id / unit_id / department_id must be selected or Eloquent cannot match the eager-loaded relations.
                ->with(['roles', 'unit:id,internal_name,name', 'department:id,name'])
                ->select('id', 'uuid', 'full_name', 'personal_number', 'unit_id', 'department_id', 'is_exported_role');

            \App\Support\PeopleFilter::apply($query, $filters);

            if (!is_null($identifier)) {
                $squashed = implode('', PeopleSearch::words($identifier));

                // A number longer than any personal number or ID number is a mistake, not a search.
                if (ctype_digit($squashed) && (strlen($squashed) < self::MIN_LEN || strlen($squashed) > self::MAX_LEN)) {
                    return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                }

                // Any part of the name or of the numbers, best matches first (2026-12-13) - the rule of /users and get-approvers.
                PeopleSearch::apply($query, $identifier);
            }

            return $query->paginate(PaginationEnum::PER_PAGE->value)->through(function (User $admin): array {
                return [
                    'uuid' => $admin->uuid,
                    'full_name' => $admin->full_name,
                    'personal_number' => $admin->personal_number,
                    'unit_id' => $admin->unit_id === null ? null : (int) $admin->unit_id,
                    'unit_name' => $admin->relationLoaded('unit') ? $admin->unit?->displayName() : null,
                    'department_id' => $admin->department_id === null ? null : (int) $admin->department_id,
                    'department_name' => $admin->relationLoaded('department') ? $admin->department?->name : null,
                    'is_exported_role' => (bool) $admin->is_exported_role,
                    'is_super_admin' => $admin->isSuperAdmin(),
                    'can_manage' => !$admin->isSuperAdmin(),
                    'is_exported_role' => (bool) $admin->is_exported_role,
                ];
            });
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
       
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function getAdminPermissions(string $userUuid): array|HttpStatusCodeEnum
    {
        try {

            $user = User::where('uuid', $userUuid)->with(['roles', 'permissions', 'unit', 'department'])
                ->where('is_deleted', false)->first();

            if (!$user || !$user->isManageableBy(Auth::user())) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }


            $bookingTypes = BookingType::where('is_outsource', false)
                ->where('id', '!=', BookingTypeEnum::EQUIPMENT_BOOKING->getBookingTypeId())
                ->with('roles')
                ->get();

            $userPermissions = $user->getAllPermissions()->pluck('name');

            $commanderFlags = self::commanderFlags();

            // Which types each commander role is linked to at all; a type its system does not own answers null.
            $typesByCommander = collect($commanderFlags)->map(fn (RoleEnum $commander): array => BookingTypeHasRole::query()
                ->where('role_id', $commander->value)
                ->pluck('booking_type_id')
                ->map(fn ($id): int => (int) $id)
                ->all())->all();

            $result = $bookingTypes->map(function ($bookingType) use ($userPermissions, $commanderFlags, $typesByCommander): array {
                $bookingTypeId = (int) $bookingType['id'];

                $flags = [];

                foreach ($commanderFlags as $flagKey => $commander) {
                    // null = the role does not exist for this type → the frontend shows —
                    $flags[$flagKey] = in_array($bookingTypeId, $typesByCommander[$flagKey], true)
                        ? $userPermissions->contains($commander->toPermissionEnum()->value . $bookingTypeId)
                        : null;
                }

                return [
                    'booking_type_id' => $bookingTypeId,
                    'name' => $bookingType['name'],
                    'display_name' => 'ניהול ' . $bookingType['display_name'],
                    'icon' => $bookingType['icon'] ?? null,
                    ...$flags,
                ];
            });

            $canEditUnit = Auth::user()?->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName()) ?? false;

            return [
                'role_options' => collect(RoleEnum::commanderRoles())
                    ->mapWithKeys(fn (RoleEnum $commander): array => [$commander->toSpatieRoleName() => $commander->value])
                    ->all(),
                'user' => [
                    'uuid' => $user->uuid,
                    'full_name' => $user->full_name,
                    'personal_number' => $user->personal_number,
                    'unit_id' => $user->unit_id === null ? null : (int) $user->unit_id,
                    'unit_name' => $user->unit?->displayName(),
                    'department_id' => $user->department_id === null ? null : (int) $user->department_id,
                    'department_name' => $user->department?->name,
                ],
                'can_edit_unit' => $canEditUnit,
                'units' => $canEditUnit ? $this->unitOptions() : [],
                'permissions' => $result->toArray(),
            ];
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
      
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    private function unitOptions(): array
    {
        $departmentsByUnit = Department::query()->where('is_active', true)->orderBy('name')
            ->get(['id', 'unit_id', 'name'])->groupBy('unit_id');

        return Unit::query()->where('is_deleted', false)->orderBy('id')->get(['id', 'name', 'internal_name'])
            ->map(fn (Unit $unit): array => [
                'id' => (int) $unit->id,
                'name' => $unit->displayName(),
                'departments' => ($departmentsByUnit[$unit->id] ?? collect())
                    ->map(fn (Department $department): array => [
                        'id' => (int) $department->id,
                        'name' => $department->name,
                    ])->values()->all(),
            ])->values()->all();
    }

    public function indexSelects(int $unitId, string $bookingType): array|HttpStatusCodeEnum
    {
        try {

            $bookingTypeId = BookingTypeEnum::getBookingTypeIdFromRouteName($bookingType);

            if (is_null($bookingTypeId)) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $bookingTypeRecord = BookingTypeEnum::getBookingTypeRecord($bookingTypeId);

            if (!$bookingTypeRecord) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

          
            $relations = [
                'fieldType',
                'optionField.childOptionField',

                'childFormFields.fieldType',
                'childFormFields.optionField.childOptionField',

                'childFormFields.childFormFields.fieldType',
                'childFormFields.childFormFields.optionField.childOptionField',

                'childFormFields.childFormFields.childFormFields.fieldType',
                'childFormFields.childFormFields.childFormFields.optionField.childOptionField',
            ];

            $fields = FormFieldEnum::getSelectableRootFormFields(
                unitId: $unitId,
                bookingTypeId: $bookingTypeRecord->id,
                relations: $relations
            )
                ->reject(fn ($field) => $field->isMobileOwned() || $field->isHandlerField() || $field->options_source !== null
                    || !in_array((int) $field->field_type_id, FieldTypeEnum::choiceListTypeIds(), true))
                ->values();

    
            return (new IndexSelectsResource([
                'fields' => $fields,
                'booking_type' => $bookingTypeRecord,
            ]))->resolve();

        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** The form field with its options. */
    public function getSelectOptions(int $formFieldId): array|HttpStatusCodeEnum
    {
        try {

            $formField = FormField::query()
                ->where('id', $formFieldId)
                ->first();

            if (!$formField) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            $optionFields = OptionField::query()
                ->with([
                    'fieldType',
                    'parentOptionField',

                    'childOptionField.fieldType',
                    'childOptionField.childOptionField.fieldType',
                    'childOptionField.childOptionField.childOptionField.fieldType',
                ])
                ->where('form_field_id', $formFieldId)
                ->where('is_active', true)
                ->whereNull('option_field_id')
                ->get();

            return SelectOptionResource::collection($optionFields)
                ->resolve();
 
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }


    /** Options of a form field, optionally filtered by parent. */
    public function getOptions(int $formFieldId=null,int $optionFieldId=null): array|HttpStatusCodeEnum
    {
        try {


 
            $optionFields = OptionField::with([
                'fieldType',
    
            ])
            ->withCount('childOptionField')
                ->where('form_field_id', $formFieldId)
                ->where('is_active', true)
                ->get();
         
            if (is_null($optionFieldId)) {

                $result = $optionFields
                    ->filter(fn($option) => is_null($option->option_field_id))
                    ->map(function ($option) {
                        return [
                            'option_id' => $option->id,
                            'option_name' => $option->name,
                            'code' => $option->code,
                            'field_type' => [
                                'id' =>$option->fieldType?->id,
                                'name' =>$option->fieldType?->name,
                            ],
                            'field_type_id' => $option->fieldType?->id,
                            'has_category' => $option->has_category,
                            'has_children' => $option->child_option_field_count > 0, 
                            'form_field_id' => $option->form_field_id,
                            'parent_option_id' => $option->option_field_id,
                        ];
                    });

            } else {

                $result = $optionFields
                    ->filter(fn($option) => $option->option_field_id === $optionFieldId)
                    ->map(function ($option) {
                        return [
                            'option_id' => $option->id,
                            'option_name' => $option->name,
                            'field_type' => [
                                'id' =>$option->fieldType?->id,
                                'name' =>$option->fieldType?->name,
                            ],
                            'field_type_id' => $option->fieldType?->id,
                            'has_category' => $option->has_category,
                            'has_children' => $option->child_option_field_count > 0, 
                            'form_field_id' => $option->form_field_id,
                            'parent_option_id' => $option->option_field_id,
                        ];
                    });
            }

            return $result->values()->toArray();
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function getStatement(int $bookingTypeId): mixed
    {
        try {
            return BookingTypeHasStatement::where('booking_type_id', $bookingTypeId)
                ->select('id', 'statement', 'is_active', 'show_time')->first();
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }


    public function getSiblingsOptions(int $optionFieldId): array|HttpStatusCodeEnum
    {
        try {

            $optionField = OptionField::where('id', $optionFieldId)->first();

            if (is_null($optionField->option_field_id)) {
                $siblings = OptionField::with(['fieldType'])
                    ->where('form_field_id', $optionField->form_field_id)
                    ->where('is_active', true)
                    ->whereNull('option_field_id')
                    ->get();

                $formFieldName = FormField::where('id', $optionField->form_field_id)->first()->name;

                $parent = [
                    'id' => null,
                    'name' => $formFieldName,
                ];

            } else {

                $siblings = OptionField::with(['fieldType'])
                    ->where('option_field_id', $optionField->option_field_id)
                    ->where('form_field_id', $optionField->form_field_id)
                    ->where('is_active', true)
                    ->get();

                $parentOptionField = OptionField::where('id', $optionField->option_field_id)
                    ->where('form_field_id', $optionField->form_field_id)
                    ->first();

                $parent = [
                    'id' => $parentOptionField->id,
                    'name' => $parentOptionField->name,
                ];
            }

            $data = $siblings->map(function ($sibling) {
                return [
                    'option_id' => $sibling->id,
                    'option_name' => $sibling->name,
                    'field_type' => optional($sibling->fieldType)->name ?? null,
                    'field_type_id' => $sibling->field_type_id,
                    'has_category' => (bool) $sibling->has_category,
                    'form_field_id' => $sibling->form_field_id,
                    'parent_option_id' => $sibling->option_field_id,
                ];
            });

            return [
                'parent' => $parent,
                'siblings' => $data->toArray(),
            ];


        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function updateSelectOptions(int $formFieldId, array $fieldOptions = []): array|HttpStatusCodeEnum
    {
        if ($refused = $this->refuseManagedField($formFieldId)) {
            return $refused;
        }
        try {

            $SelectedFieldTypes = [
                FieldTypeEnum::SELECT->value,
                FieldTypeEnum::RADIO->value,
                FieldTypeEnum::CHECKBOX->value,
                FieldTypeEnum::MULTI_SELECT->value,
            ];

            DB::beginTransaction();

            $optionsBefore = $this->optionSnapshot($formFieldId);

            $this->assertOptionTreeOwnership($formFieldId, $fieldOptions, true);
            foreach ($fieldOptions as $optionData) {
                $this->saveOrUpdateOptionRecursively(data: $optionData, formFieldId: $formFieldId,parentId: null,SelectedFieldTypes: $SelectedFieldTypes);
            }

            $this->auditOptionChange('config.options.update', $formFieldId, $optionsBefore);

            DB::commit();
            return HttpStatusCodeEnum::OK;

        } catch (DomainError $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            DB::rollBack();
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** Syncs the option tree of a form field. */
    public function updateOptions(int $formFieldId, array $fieldOptions = []): array|HttpStatusCodeEnum
    {
        if ($refused = $this->refuseManagedField($formFieldId)) {
            return $refused;
        }
        try {
           
            DB::beginTransaction();
            $optionsBefore = $this->optionSnapshot($formFieldId);
            $roots = $fieldOptions['option_fields'] ?? $fieldOptions ?? [];
            if (!is_array($roots))
                $roots = [];

            $this->assertOptionTreeOwnership($formFieldId, $roots);
            foreach ($roots as $node) {
                $this->syncOptionRecursively(options: $node, formFieldId: $formFieldId, parentId: null);
            }

            $this->auditOptionChange('config.options.update', $formFieldId, $optionsBefore);

            DB::commit();
            return HttpStatusCodeEnum::OK;

        } catch (DomainError $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            DB::rollBack();
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }


    public function updateOption(int $formFieldId, array $fieldOptions = []): Collection|HttpStatusCodeEnum|OptionField|array
    {
        if ($refused = $this->refuseManagedField($formFieldId)) {
            return $refused;
        }
        $transactionLevel = DB::transactionLevel();

        try {

            $formField = FormField::query()
                ->where('id', $formFieldId)
                ->first();

            if (!$formField) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            $optionId = $fieldOptions['option_id'] ?? null;
            $optionName = $fieldOptions['option_name'] ?? null;
            $fieldTypeId = $fieldOptions['field_type_id'] ?? null;
            $parentOptionId = $fieldOptions['parent_option_id'] ?? null;
            $hasCategory = (int) ($fieldOptions['has_category'] ?? 0);
            $codeProvided = array_key_exists('code', $fieldOptions);
            $code = $codeProvided ? (trim((string) $fieldOptions['code']) === '' ? null : trim((string) $fieldOptions['code'])) : null;


            DB::beginTransaction();

            $optionsBefore = $this->optionSnapshot($formFieldId);
            $option = null;

            if (!empty($optionId)) {
                $option = OptionField::query()
                    ->where('id', $optionId)
                    ->where('form_field_id', $formFieldId)
                    ->first();

                if (!$option) {
                    DB::rollBack();
                    return HttpStatusCodeEnum::NOT_FOUND;
                }
            }

            $parentOption = null;

            if (!is_null($parentOptionId)) {
                $parentOption = OptionField::query()
                    ->where('id', $parentOptionId)
                    ->where('form_field_id', $formFieldId)
                    ->first();

                if (!$parentOption) {
                    DB::rollBack();

                    return HttpStatusCodeEnum::BAD_REQUEST;
                }
            }

            $hasChildren = $option
                ? $option->childOptionField()->exists()
                : false;

            $resolvedFieldTypeId = $this->resolveOptionFieldTypeId(
                fieldTypeId: $fieldTypeId,
                hasCategory: $hasCategory,
                hasChildren: $hasChildren,
            );

            if (
                $option
                && (int) $resolvedFieldTypeId === FieldTypeEnum::TEXT->value
                && $hasChildren
            ) {
                DB::rollBack();

                return HttpStatusCodeEnum::CONFLICT;
            }

            $isInputProvided = array_key_exists('is_input', $fieldOptions);
            $requestedIsInput = $isInputProvided ? (bool) $fieldOptions['is_input'] : null;

            if (
                $requestedIsInput === true
                && !in_array((int) $resolvedFieldTypeId, [FieldTypeEnum::TEXT->value, FieldTypeEnum::NUMBER->value], true)
            ) {
                DB::rollBack();

                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $payloadSectionId = $this->resolveOptionPayloadSectionId(
                formField: $formField,
                hasCategory: $hasCategory,
                hasChildren: $hasChildren,
                fieldTypeId: $resolvedFieldTypeId,
                isInput: $requestedIsInput,
            );

            $isInput = $isInputProvided
                ? $requestedIsInput
                : (int) $payloadSectionId === PayloadSectionEnum::ITEMS->value;

            if ($option) {
                $option->update([
                    'name' => trim($optionName),
                    'has_category' => $hasCategory,
                    'field_type_id' => $resolvedFieldTypeId,
                    'option_field_id' => $parentOptionId,
                    'form_field_id' => $formFieldId,
                    'payload_section_id' => $payloadSectionId,
                    'is_input' => $isInput,
                    ...($codeProvided ? ['code' => $code] : []),
                ]);
            } else {
                // A code names a root choice for the export contract, and only a root: not one of the 65 child
                // choices in the system carries one. So the demand is made of a new root alone - asking it of a
                // child made the nested choices of the ביטחון מידע form (1009, 1012, 1013, the only fields whose
                // roots are all coded) impossible to add at all.
                $coded = OptionField::query()->where('form_field_id', $formFieldId)->where('is_active', true)->whereNull('option_field_id');

                if ($code === null && $parentOptionId === null && $coded->exists() && !$coded->clone()->whereNull('code')->exists()) {
                    DB::rollBack();

                    throw new DomainError('יש להגדיר קוד לאפשרות בשדה זה', 422);
                }

                $option = new OptionField([
                    'uuid' => Str::uuid(),
                    'name' => trim($optionName),
                    'has_category' => $hasCategory,
                    'field_type_id' => $resolvedFieldTypeId,
                    'option_field_id' => $parentOptionId,
                    'form_field_id' => $formFieldId,
                    'payload_section_id' => $payloadSectionId,
                    'is_input' => $isInput,
                    'code' => $code,
                ]);
                $option->id = OptionField::nextWebCreatedId();
                $option->save();
            }


            if (!is_null($parentOptionId)) {
                $this->convertParentOptionToWrapper(
                    parentOptionId: (int) $parentOptionId,
                    formFieldId: $formFieldId,
                );
            }

            $this->auditOptionChange('config.options.update', $formFieldId, $optionsBefore);

            DB::commit();

            return [
                'option_id' => $option->id,
                'uuid' => $option->uuid,
                'option_name' => $option->name,
                'code' => $option->code,
                'field_type_id' => $option->field_type_id,
                'has_category' => (bool) $option->has_category,
                'form_field_id' => $option->form_field_id,
                'parent_option_id' => $option->option_field_id,
                'payload_section_id' => $option->payload_section_id,
                'is_input' => (bool) $option->is_input,
            ];

        } catch (DomainError $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }

            throw $e;
        } catch (\Exception $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }

            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }


    public function removeSelectOptions(int $formFieldId, array $fieldOptions = []): array|HttpStatusCodeEnum
    {
        if ($refused = $this->refuseManagedField($formFieldId)) {
            return $refused;
        }
        try {
    
            $SelectedFieldTypes = [
                FieldTypeEnum::SELECT->value,
                FieldTypeEnum::RADIO->value,
                FieldTypeEnum::CHECKBOX->value,
                FieldTypeEnum::MULTI_SELECT->value,
            ];

            DB::beginTransaction();

            $optionsBefore = $this->optionSnapshot($formFieldId);

            foreach ($fieldOptions as $optionData) {
                $this->removeOptionRecursively(data: $optionData, formFieldId: $formFieldId,SelectedFieldTypes: $SelectedFieldTypes);
            }

            $this->auditOptionChange('config.options.remove', $formFieldId, $optionsBefore);

            DB::commit();
            return HttpStatusCodeEnum::OK;

        } catch (DomainError $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }


    public function removeOption(int $formFieldId, array $fieldOptions = []): array|HttpStatusCodeEnum
    {
        if ($refused = $this->refuseManagedField($formFieldId)) {
            return $refused;
        }
        $transactionLevel = DB::transactionLevel();

        try {

            DB::beginTransaction();

            $optionsBefore = $this->optionSnapshot($formFieldId);
            $fieldOptions = [$fieldOptions];

            foreach ($fieldOptions as $optionData) {

                $res= $this->removeLeafOption($formFieldId,$optionData['option_id']);
                if ($res!= HttpStatusCodeEnum::OK) {
                    DB::rollBack();
                    return HttpStatusCodeEnum::CONFLICT;
                }
            }

            $this->auditOptionChange('config.options.remove', $formFieldId, $optionsBefore);

            DB::commit();
            return HttpStatusCodeEnum::OK;

        } catch (DomainError $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }

            throw $e;
        } catch (\Exception $e) {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack();
            }

            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    public function updateStatement(
        int $unitId,
        int $bookingTypeId,
        ?string $statement,
        bool $isActive = false,
        ?StatementShowTimeEnum $showTime = null,
    ): array|HttpStatusCodeEnum
    {
        try {

            if (is_null($statement)&& $isActive) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            DB::beginTransaction();

            $statementBefore = $this->statementSnapshot($unitId, $bookingTypeId);

            BookingTypeHasStatement::updateOrCreate(
                [
                    'unit_id' => $unitId,
                    'booking_type_id' => $bookingTypeId,

                ],
                array_filter([
                    'is_active' => $isActive,
                    'statement' => $statement ?? 'לא קיימת הצהרה',
                    'show_time' => $showTime,
                ], fn($value) => !is_null($value))
            );

            $this->auditConfigChange(
                action: 'config.statement.update',
                entityType: 'booking_type_statement',
                entityId: "{$unitId}:{$bookingTypeId}",
                before: $statementBefore,
                after: $this->statementSnapshot($unitId, $bookingTypeId),
                unitId: $unitId,
                bookingTypeId: $bookingTypeId,
            );

            $statementAfter = $this->statementSnapshot($unitId, $bookingTypeId);

            if ($statementBefore !== $statementAfter) {
                $this->queueConfigChange('statement', 'update', ['unit_id' => $unitId, 'booking_type_id' => $bookingTypeId, 'data' => $statementAfter]);
            }

            DB::commit();

            return HttpStatusCodeEnum::OK;
        } catch (DomainError $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    private function optionSnapshot(int $formFieldId): array
    {
        return OptionField::query()
            ->where('form_field_id', $formFieldId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'option_field_id'])
            ->mapWithKeys(fn (OptionField $option): array => [(int) $option->id => ['name' => (string) $option->name, 'parent_id' => $option->option_field_id === null ? null : (int) $option->option_field_id]])
            ->all();
    }

    private function auditOptionChange(string $action, int $formFieldId, array $before): void
    {
        $after = $this->optionSnapshot($formFieldId);
        $field = FormField::query()->find($formFieldId, ['id', 'unit_id', 'booking_type_id', 'field_name']);

        $this->auditConfigChange(
            action: $action,
            entityType: 'form_field',
            entityId: $formFieldId,
            before: array_filter($before, fn (array $option, int $id): bool => ($after[$id] ?? null) !== $option, ARRAY_FILTER_USE_BOTH),
            after: array_filter($after, fn (array $option, int $id): bool => ($before[$id] ?? null) !== $option, ARRAY_FILTER_USE_BOTH),
            unitId: $field?->unit_id === null ? null : (int) $field->unit_id,
            bookingTypeId: $field?->booking_type_id === null ? null : (int) $field->booking_type_id,
        );

        if ($field !== null) {
            $this->queueOptionChanges($field, $before, $after);
        }
    }

    private function queueOptionChanges(FormField $field, array $before, array $after): void
    {
        $removedIds = array_keys(array_diff_key($before, $after));
        $stillStored = $removedIds === [] ? [] : OptionField::query()->whereIn('id', $removedIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $changes = OptionChangeSet::between($before, $after, $stillStored);

        if ($changes === []) {
            return;
        }

        $created = OptionField::query()
            ->whereIn('id', array_column(array_filter($changes, fn (array $change): bool => $change['op'] === 'create'), 'id'))
            ->get()
            ->keyBy('id');

        $this->queueConfigChanges(array_map(function (array $change) use ($field, $created): array {
            $data = $change['data'];

            if ($change['op'] === 'create' && ($option = $created->get($change['id'])) !== null) {
                $data += [
                    'category_name' => $option->category_name,
                    'has_category' => (bool) $option->has_category,
                    'field_type_id' => (int) $option->field_type_id,
                    'is_input' => (bool) $option->is_input,
                    'payload_section_id' => (int) $option->payload_section_id,
                    'gender' => (int) $option->gender,
                ];
            }

            return [
                'entity' => 'option_field',
                'op' => $change['op'],
                'unit_id' => (int) $field->unit_id,
                'booking_type_id' => (int) $field->booking_type_id,
                'field_key' => $field->field_name,
                'option_path' => $change['option_path'],
                'data' => $data,
            ];
        }, $changes));
    }

    private function statementSnapshot(int $unitId, int $bookingTypeId): array
    {
        $statement = BookingTypeHasStatement::query()->where('unit_id', $unitId)->where('booking_type_id', $bookingTypeId)->first();

        return $statement === null ? [] : [
            'statement' => $statement->statement,
            'is_active' => (bool) $statement->is_active,
            'show_time' => $statement->show_time?->value,
        ];
    }

    private function resolveAdminUser(array $validated): ?User
    {
        if (!empty($validated['uuid'])) {
            return User::with(['roles', 'permissions'])
                ->where('uuid', $validated['uuid'])
                ->first();
        }

        $personalNumber = $validated['personal_number'] ?? null;
        $unitId = $validated['unit_id'] ?? null;

        if (is_null($personalNumber) || is_null(UnitEnum::tryFrom((int) $unitId))) {
            return null;
        }

        $user = User::with(['roles', 'permissions'])
            ->where('personal_number', $personalNumber)
            ->first();

        if (!is_null($user)) {
            return $user;
        }

        $user = User::create([
            'uuid' => (string) Str::uuid(),
            'full_name' => $validated['full_name'] ?? null,
            'personal_number' => $personalNumber,
            'phone' => $validated['phone'] ?? null,
            'unit_id' => (int) $unitId,
            'is_deleted' => false,
        ]);

        return $user->load(['roles', 'permissions']);
    }

    private function resolveOptionFieldTypeId(
        mixed $fieldTypeId,
        int $hasCategory,
        bool $hasChildren,
    ): int {
        if (!is_null($fieldTypeId) && is_numeric($fieldTypeId)) {
            return (int) $fieldTypeId;
        }

        if ($hasCategory === 1 || $hasChildren) {
            return FieldTypeEnum::SELECT->value;
        }

        return FieldTypeEnum::TEXT->value;
    }

    private function resolveOptionPayloadSectionId(
        FormField $formField,
        int $hasCategory,
        bool $hasChildren,
        int $fieldTypeId,
        ?bool $isInput = null,
    ): int {

        if (
            $hasCategory === 1
            || $hasChildren
            || $this->isWrapperOptionFieldType($fieldTypeId)
        ) {
            return PayloadSectionEnum::NONE->value;
        }


        if ($isInput === true) {
            return PayloadSectionEnum::ITEMS->value;
        }

        return match ((int) $formField->booking_type_id) {

            BookingTypeEnum::CAR_BOOKING->getBookingTypeId(),
            BookingTypeEnum::CAR_MAINTENANCE_BOOKING->getBookingTypeId(),
            BookingTypeEnum::IN_UNIT_FOOD_BOOKING->getBookingTypeId(),
            BookingTypeEnum::CONSTRUCTION_BOOKING->getBookingTypeId(),
            BookingTypeEnum::TRANSPORTATION_BOOKING->getBookingTypeId()
            => PayloadSectionEnum::SELECTS->value,

            BookingTypeEnum::OUT_UNIT_FOOD_BOOKING->getBookingTypeId()
            => in_array((int) $formField->id, [
                FormFieldEnum::OUT_UNIT_SANDWICHES->getFormFieldId(),
                FormFieldEnum::OUT_UNIT_TRAYS->getFormFieldId(),
            ], true)
                ? PayloadSectionEnum::SELECTS->value
                : PayloadSectionEnum::ITEMS->value,

            BookingTypeEnum::EQUIPMENT_BOOKING_MALE->getBookingTypeId(),
            BookingTypeEnum::EQUIPMENT_BOOKING_FEMALE->getBookingTypeId()
            => PayloadSectionEnum::ITEMS->value,

            default => PayloadSectionEnum::NONE->value,
        };
    }
    private function isWrapperOptionFieldType(int $fieldTypeId): bool
    {
        return in_array($fieldTypeId, [
            FieldTypeEnum::SELECT->value,
            FieldTypeEnum::MULTI_SELECT->value,
        ], true);
    }

    private function convertParentOptionToWrapper(
        int $parentOptionId,
        int $formFieldId,
    ): void {
        $parent = OptionField::query()
            ->where('id', $parentOptionId)
            ->where('form_field_id', $formFieldId)
            ->first();

        if (!$parent) {
            return;
        }

        $parent->update([
            'has_category' => true,
            'field_type_id' => FieldTypeEnum::SELECT->value,
            'payload_section_id' => PayloadSectionEnum::NONE->value,
            'is_input' => false,
        ]);
    }



    /** Turns the parent into a leaf when its last child is deleted. */
    private function updateParentAfterChildDelete(int $parentOptionId=null, int $formFieldId=null): bool
    {


        $parentOption = OptionField::where('id', $parentOptionId)
            ->where('form_field_id', $formFieldId)
            ->first();

        if (!$parentOption) {
            return true;
        }

        $stillHasChildren = OptionField::where('option_field_id', $parentOptionId)
            ->where('form_field_id', $formFieldId)
            ->where('is_active', true)
            ->exists();

        if (!$stillHasChildren) {
            $parentOption->update([
                'has_category' => false,
                'field_type_id' => FieldTypeEnum::TEXT->value, 
            ]);
        }
        return true;


    }


    /** Removes a leaf option (no children) and updates its parent. */
    public function removeLeafOption(int $formFieldId, int $optionId): HttpStatusCodeEnum
    {
        try {

            $optionField = OptionField::where('id', $optionId)
                ->where('form_field_id', $formFieldId)
                ->first();

            if (!$optionField) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $parentOptionField = OptionField::where('id', $optionField->option_field_id)
                ->where('form_field_id', $formFieldId)
                ->first();

            if (!$parentOptionField) {
                $hasOtherRootOptions = OptionField::where('form_field_id', $formFieldId)
                    ->whereNull('option_field_id')
                    ->exists();
                if (is_null($hasOtherRootOptions)) {
                    return HttpStatusCodeEnum::CONFLICT;
                }
                $this->discardOption($optionField);
                return HttpStatusCodeEnum::OK;
            }

            $parentOptionId = $optionField->option_field_id;

            $this->discardOption($optionField);

            if (!is_null($parentOptionId)) {
                $this->updateParentAfterChildDelete($parentOptionId, $formFieldId);
            }

            return HttpStatusCodeEnum::OK;

        } catch (\Exception $e) {
              Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }


    private function ownedOption(?int $formFieldId, mixed $id): OptionField
    {
        if (!$formFieldId || filter_var($id, FILTER_VALIDATE_INT) === false) {
            throw new DomainError('Invalid option ownership', 422);
        }
        $option = OptionField::query()->where('form_field_id', $formFieldId)->find($id);
        if (!$option) {
            throw new DomainError('Invalid option ownership', 422);
        }
        return $option;
    }

    /** Validate the final graph before writing; moves inside this field remain allowed. */
    private function assertOptionTreeOwnership(int $formFieldId, array $nodes, bool $explicitParents = false): void
    {
        $parents = [];
        $walk = function (array $nodes, int|string|null $parent = null) use (&$walk, &$parents, $formFieldId, $explicitParents): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    throw new DomainError('Invalid option tree', 422);
                }
                $id = isset($node['option_id']) ? (int) $this->ownedOption($formFieldId, $node['option_id'])->id : 'new:' . count($parents);
                if (array_key_exists($id, $parents)) {
                    throw new DomainError('Duplicate option in tree', 422);
                }
                $explicit = isset($node['parent_option_id']) ? (int) $this->ownedOption($formFieldId, $node['parent_option_id'])->id : null;
                if ($parent !== null && $explicit !== null && $explicit !== $parent) {
                    throw new DomainError('Conflicting option parent', 422);
                }
                // The legacy updater retains existing parents rather than moving existing options.
                $parents[$id] = $explicitParents && is_int($id)
                    ? $this->ownedOption($formFieldId, $id)->option_field_id
                    : ($explicitParents ? ($explicit ?? $parent) : $parent);
                $children = $node['option_fields'] ?? [];
                if (!is_array($children)) {
                    throw new DomainError('Invalid option tree', 422);
                }
                $walk($children, $id);
            }
        };
        $walk($nodes);
        foreach (array_keys($parents) as $id) {
            $visited = [];
            while ($id !== null) {
                if (isset($visited[$id])) {
                    throw new DomainError('Cyclic option ancestry', 422);
                }
                $visited[$id] = true;
                $id = array_key_exists($id, $parents) ? $parents[$id] : $this->ownedOption($formFieldId, $id)->option_field_id;
            }
        }
    }

    /** Recursively creates or updates options and their children. */
    public function syncOptionRecursively(array $options, ?int $formFieldId = null, ?int $parentId = null): void
    {
        
        try {

            if ($parentId !== null) {
                $this->ownedOption($formFieldId, $parentId);
            }
            $children = $options['option_fields'] ?? [];
            $hasChildren = is_array($children) && count($children) > 0;
            $hasCategory = (int) ($options['has_category'] ?? 0);
            $optionName = $options['option_name'] ?? null;
            $optionId = $options['option_id'] ?? null;

            $fieldType = ($hasCategory === 1 && $hasChildren)
                ? FieldTypeEnum::SELECT->value
                : FieldTypeEnum::TEXT->value;

            $option = null;
            if (!empty($optionId)) {
                $option = $this->ownedOption($formFieldId, $optionId);
            }
            
            $code = array_key_exists('code', $options) ? (trim((string) $options['code']) === '' ? null : trim((string) $options['code'])) : null;

            if ($option) {
                $option->update([
                    'name' => $optionName ?? $option->name,
                    'field_type_id' => $fieldType,
                    'has_category' => $hasCategory,
                    'form_field_id' => $formFieldId,
                    'option_field_id' => $parentId,
                    ...(array_key_exists('code', $options) ? ['code' => $code] : []),
                ]);
            } else {
                $option = new OptionField([
                    'uuid' => Str::uuid(),
                    'name' => $optionName,
                    'field_type_id' => $fieldType,
                    'has_category' => $hasCategory,
                    'form_field_id' => $formFieldId,
                    'option_field_id' => $parentId,
                    'code' => $code,
                ]);
                $option->id = OptionField::nextWebCreatedId();
                $option->save();
            }

            if ($hasChildren) {
                foreach ($children as $childNode) {
                    $this->syncOptionRecursively($childNode, $formFieldId, $option->id);
                }
            }

        } catch (\Exception $e) {
            Log::error('Error in BookingSuperAdminManagementService: syncOptionFields function:' . $e->getMessage());
            throw $e;
        }
    }

    private function cleanupRolePermissions(User $user, string $rolePrefix): void
    {

        $role = Role::where('name', $rolePrefix)->first();

        if ($role) {

            $hasPermissions = $user->permissions->contains(function ($permission) use ($rolePrefix) {
                $parsed = PermissionEnum::parsePermissionName($permission->name);

                return $parsed !== null && $parsed['permission']->trimSuffix() === $rolePrefix;
            });

            if (!$hasPermissions) {
                $user->removeRole($role);
            }
        }
    }

    /** Builds the option tree with a 'category_fields' key. */
    private function buildOptionFieldTreeFromService($option): array
    {
        $optionData = [
            'option_id' => $option->id,
            'option_name' => $option->name,
            'field_type' => $option->fieldType?->name,
            'has_category' => $option->has_category,
        ];

        if (!is_null($option->option_field_id)) {
            $optionData['parent_option_id'] = $option->option_field_id;
        }

        if ($option->category_name) {
            $optionData['category_name'] = $option->category_name;
        }

        if ($option->has_category && $option->childOptionField->isNotEmpty()) {
            $optionData['option_fields'] = $option->childOptionField->map(function ($childOption) {
                return $this->buildOptionFieldTreeFromService($childOption);
            })->filter()->values()->all();
        }

        return $optionData;
    }


    private function saveOrUpdateOptionRecursively(array $data =[], int $formFieldId, ?int $parentId = null,array $SelectedFieldTypes=[]): void
    {

        $data['option_field_id'] = $data['parent_option_id'] ?? $parentId;
        $option = isset($data['option_id'])
            ? $this->ownedOption($formFieldId, $data['option_id'])
            : null;
    

        if (is_null($option)) {
          $option = new OptionField([
                'uuid' => Str::uuid(),
                'name' => $data['option_name'],
                'form_field_id' => $formFieldId,
                'has_category' => $data['has_category'] ?? false,
                'option_field_id' => $data['option_field_id'],
                'field_type_id' => $data['has_category'] && isset($data['option_fields']) ? FieldTypeEnum::SELECT->value : FieldTypeEnum::TEXT->value
            ]);
            $option->id = OptionField::nextWebCreatedId();
            $option->save();

        }else {
            $option->update([
                'name' => $data['option_name']?? $option->name,
                'has_category' => $data['has_category'] ?? false,
                'field_type_id' => $data['has_category'] && isset($data['option_fields']) ? FieldTypeEnum::SELECT->value : FieldTypeEnum::TEXT->value
            ]); 
        }

        if (
            $data['has_category']
            &&
            isset($data['option_fields'])
            &&
            is_array($data['option_fields'])
            && in_array($option->field_type_id,$this->selectedFieldTypeIds)
        ) { 
            foreach ($data['option_fields'] as $childData) {
             
                $this->saveOrUpdateOptionRecursively(
                    data: $childData,
                    formFieldId: $formFieldId,
                    parentId: $option->id,
                    SelectedFieldTypes: $SelectedFieldTypes
                );
            }
        }
  
        return;
    }


    private function removeOptionRecursively(array $data = [], int $formFieldId, array $SelectedFieldTypes = [], ?int $parentId = null): mixed
    {


        $data['option_field_id'] = $data['parent_option_id'] ?? $parentId;

        $optionField = OptionField::with([
            'fieldType',
            'parentOptionField',
            'childOptionField.fieldType',
            'childOptionField.childOptionField',
        ])->where('id', $data['option_id'])->where('form_field_id', $formFieldId)->first();

        if (is_null($optionField)) {
            return true;
        }
        $hasChildren = $optionField->childOptionField()->exists();

    if ($hasChildren) {
        return false;
    }
       

        if (in_array($optionField->field_type_id, $this->selectedFieldTypeIds, true)) {
            foreach ($optionField->childOptionField as $child) {
                $this->removeOptionRecursively(
                    data: [
                        'option_id' => $child->id,
                        'parent_option_id' => $optionField->id,
                    ],
                    formFieldId: $formFieldId,
                    SelectedFieldTypes: $SelectedFieldTypes,
                    parentId: $optionField->id
                );
            }
        }
        $parentOptionId = $optionField->option_field_id;
        $this->discardOption($optionField);
        if (!is_null($parentOptionId)) {
            $this->updateParentAfterChildDelete($parentOptionId, $formFieldId);
        }
        return true;
    }

    private function discardOption(OptionField $option): void
    {
        if (BookingValue::query()->where('option_field_id', $option->id)->exists()) {
            $option->update(['is_active' => false]);

            return;
        }

        $option->delete();
    }

    private function getAdminsWithPermission(?string $identifier = null): HttpStatusCodeEnum|\Illuminate\Http\Resources\Json\AnonymousResourceCollection|array
    {
        try {

            $users = User::whereHas('roles', function ($query) {
                $query->whereIn('id', array_map(fn (RoleEnum $commander): int => $commander->value, RoleEnum::commanderRoles()));
            })
                ->when($identifier, function ($query, $identifier) {
                    $query->where(function ($q) use ($identifier) {
                        $q->where('personal_number', 'like', $identifier . '%')
                            ->orWhere('full_name', 'like', $identifier . '%');
                    });
                })
                ->with([
                    'roles',
                    'unit:id,internal_name,name',
                    'department:id,name',
                    'permissions' => function ($query) {
                        $query->where(function ($q) {
                            foreach (PermissionEnum::commanderPrefixes() as $commanderPrefix) {
                                $q->orWhere('name', 'like', $commanderPrefix . '%');
                            }
                        });
                    }
                ])->paginate(PaginationEnum::PER_PAGE->value);

            return UserWithPermissionIconResource::collection($users);
        } catch (\Exception $e) {
               Log::error($e->getMessage()); 
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    private function refuseManagedField(int $formFieldId): ?HttpStatusCodeEnum
    {
        $field = FormField::query()->find($formFieldId);

        if ($field === null) {
            return HttpStatusCodeEnum::NOT_FOUND;
        }

        // A camp form belongs to the mobile app: none of its options are edited from the web.
        return $field->isMobileOwned() || BookingTypeEnum::isMobileSyncedId((int) $field->booking_type_id)
            || $field->isHandlerField() || $field->options_source !== null
            || !in_array((int) $field->field_type_id, FieldTypeEnum::choiceListTypeIds(), true)
            ? HttpStatusCodeEnum::FORBIDDEN
            : null;
    }

    /**
     * The two things about a field the commander of a form decides: what the person filling it in reads, and
     * whether they have to fill it. Either may be sent on its own; sending both changes both in one go.
     *
     * A camp form belongs to the mobile app and is not edited from the web, not even by the super admin.
     */
    public function updateFieldLabel(int $formFieldId, string $displayName, ?bool $isRequired = null): array|HttpStatusCodeEnum
    {
        try {
            $field = FormField::query()->find($formFieldId);

            if ($field === null) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            if ($field->isMobileOwned() || BookingTypeEnum::isMobileSyncedId((int) $field->booking_type_id)) {
                return HttpStatusCodeEnum::FORBIDDEN;
            }

            $displayName = trim($displayName);

            if ($displayName === '') {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $before = (string) $field->field_display_name;
            $beforeRequired = (bool) $field->is_required;
            $renamed = $displayName !== $before;
            $requiredChanged = $isRequired !== null && $isRequired !== $beforeRequired;

            if (!$renamed && !$requiredChanged) {
                return $this->fieldAnswer($field);
            }

            if ($renamed) {
                $error = FormFieldRules::validateLabel($displayName, $this->labelSiblings($field), (int) $field->id);

                if ($error !== null) {
                    throw new DomainError($error, 422);
                }
            }

            $field->update([
                ...($renamed ? ['field_display_name' => $displayName] : []),
                ...($requiredChanged ? ['is_required' => $isRequired] : []),
            ]);

            if ($renamed) {
                app(AuditService::class)->record([
                    'action' => 'config.field.rename',
                    'entity_type' => 'form_field',
                    'entity_id' => (string) $field->id,
                    'unit_id' => $field->unit_id,
                    'booking_type_id' => $field->booking_type_id,
                    'before' => ['field_display_name' => $before],
                    'after' => ['field_display_name' => $displayName],
                ], Auth::user());

                // The mobile app knows the field by its name and must hear the new label.
                $this->queueConfigChange('form_field', 'update', [
                    'unit_id' => (int) $field->unit_id,
                    'booking_type_id' => (int) $field->booking_type_id,
                    'field_key' => $field->field_name,
                    'data' => ['field_display_name' => $displayName],
                ]);
            }

            if ($requiredChanged) {
                app(AuditService::class)->record([
                    'action' => 'config.field.required',
                    'entity_type' => 'form_field',
                    'entity_id' => (string) $field->id,
                    'unit_id' => $field->unit_id,
                    'booking_type_id' => $field->booking_type_id,
                    'before' => ['is_required' => $beforeRequired],
                    'after' => ['is_required' => $isRequired],
                ], Auth::user());
            }

            return $this->fieldAnswer($field->refresh());
        } catch (DomainError $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** What the screen needs back after either change. @return array{form_field_id: int, field_display_name: string, is_required: bool} */
    private function fieldAnswer(FormField $field): array
    {
        return [
            'form_field_id' => (int) $field->id,
            'field_display_name' => (string) $field->field_display_name,
            'is_required' => (bool) $field->is_required,
        ];
    }

    /**
     * The active fields of the same form, for the duplicate-name check.
     *
     * @return array<int, array{id: int, field_display_name: string}>
     */
    private function labelSiblings(FormField $field): array
    {
        return FormField::query()
            ->where('unit_id', $field->unit_id)
            ->where('booking_type_id', $field->booking_type_id)
            ->where('is_active', true)
            ->get(['id', 'field_display_name'])
            ->map(fn (FormField $row): array => ['id' => (int) $row->id, 'field_display_name' => (string) $row->field_display_name])
            ->all();
    }

    /** Who may replace the הנחיות PDF the requester opens. */
    public static function mayEditGuidelines(?User $user): bool
    {
        return $user !== null && (
            $user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())
            || $user->hasRole(RoleEnum::INFOSEC_OFFICER->toSpatieRoleName())
            || $user->hasAnyRole(array_map(fn (RoleEnum $commander): string => $commander->toSpatieRoleName(), RoleEnum::commanderRoles()))
        );
    }

    public const INFOSEC_GUIDELINES_KEY = 'infosec-guidelines/guidelines.pdf';

    public function uploadInfosecGuidelines(UploadedFile $file): HttpStatusCodeEnum
    {
        try {
            Storage::disk(config('filesystems.storage_service'))->put(self::INFOSEC_GUIDELINES_KEY, $file->get());

            app(AuditService::class)->record([
                'action' => 'config.guidelines.upload',
                'entity_type' => 'file',
                'entity_id' => self::INFOSEC_GUIDELINES_KEY,
                'after' => ['original_name' => $file->getClientOriginalName(), 'size' => $file->getSize()],
            ], Auth::user());

            return HttpStatusCodeEnum::OK;
        } catch (\Exception $e) {
            Log::error('Infosec guidelines upload failed: ' . $e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** Replace the blank form the requester of this booking type downloads, fills by hand and scans back in. */
    public function uploadFormTemplate(UploadedFile $file, int $bookingTypeId): HttpStatusCodeEnum
    {
        $key = AttachmentGuidance::templateKey($bookingTypeId);

        try {
            Storage::disk(config('filesystems.storage_service'))->put($key, $file->get());

            app(AuditService::class)->record([
                'action' => 'config.form_template.upload',
                'entity_type' => 'file',
                'entity_id' => $key,
                'booking_type_id' => $bookingTypeId,
                'after' => ['original_name' => $file->getClientOriginalName(), 'size' => $file->getSize()],
            ], Auth::user());

            return HttpStatusCodeEnum::OK;
        } catch (\Exception $e) {
            Log::error('Form template upload failed: ' . $e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** The super admin, or whoever holds the commander's or the ביטחון מידע officer's permission on the type. */
    public static function administersForm(?User $user, int $bookingTypeId): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
            return true;
        }

        $names = $user->validPermissionNames();

        return in_array(PermissionEnum::INFOSEC_OFFICER->keyForId($bookingTypeId), $names, true)
            || array_intersect(array_map(fn (string $prefix): string => $prefix . $bookingTypeId, PermissionEnum::commanderPrefixes()), $names) !== [];
    }

    /** Exactly when PUT update-attachments would accept the change: never on a camp type or one that takes no attachments. */
    public static function mayEditAttachmentsRequired(?User $user, int $bookingTypeId): bool
    {
        return BookingTypeEnum::allowsRequesterAttachments($bookingTypeId)
            && !BookingTypeEnum::isMobileSyncedId($bookingTypeId)
            && self::administersForm($user, $bookingTypeId);
    }

    /** Whether the requester of this type must attach a file. A web-form rule only: the mobile app is not told. */
    public function updateAttachmentsRequired(int $bookingTypeId, bool $isRequired): HttpStatusCodeEnum
    {
        try {
            $bookingType = BookingType::query()->find($bookingTypeId);

            if ($bookingType === null) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            if (BookingTypeEnum::isMobileSyncedId($bookingTypeId)) {
                return HttpStatusCodeEnum::FORBIDDEN;
            }

            if (!BookingTypeEnum::allowsRequesterAttachments($bookingTypeId)) {
                return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
            }

            $before = (bool) $bookingType->requires_attachment;

            if ($before !== $isRequired) {
                $bookingType->update(['requires_attachment' => $isRequired]);

                app(AuditService::class)->record([
                    'action' => 'config.attachments.required',
                    'entity_type' => 'booking_type',
                    'entity_id' => (string) $bookingTypeId,
                    'booking_type_id' => $bookingTypeId,
                    'before' => ['requires_attachment' => $before],
                    'after' => ['requires_attachment' => $isRequired],
                ], Auth::user());
            }

            return HttpStatusCodeEnum::OK;
        } catch (\Exception $e) {
            Log::error('Attachments-required update failed: ' . $e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

}
