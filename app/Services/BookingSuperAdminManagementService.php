<?php

namespace App\Services;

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
use App\Models\FormField;
use App\Models\OptionField;
use App\Models\User;
use App\Support\PermissionRules;
use App\Traits\AuditsConfigChanges;
use App\Traits\AuditsPermissionChanges;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Str;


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


    public function assignAdminRole(array $validated = []): mixed
    {
        try {

            // Before the transaction: a refusal's audit row would be rolled back inside it.
            $this->assertTargetManageable($this->grantTargetOf($validated));

            DB::beginTransaction();

            $user = $this->resolveAdminUser(validated: $validated);

            if (is_null($user)) {
                DB::rollBack();
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $permissionsBefore = $this->permissionNamesOf($user);

            // Each type answers one commander flag: is_admin (camp commander) or is_admin_ict (ICT service desk commander).
            $commanderFlags = ['is_admin' => RoleEnum::ADMIN, 'is_admin_ict' => RoleEnum::ADMIN_ICT];

            foreach ($validated['role_assignments'] as $assignment) {
                $bookingTypeId = (int) $assignment['booking_type_id'];

                foreach ($commanderFlags as $flagKey => $roleEnum) {
                    if (!array_key_exists($flagKey, $assignment)) {
                        continue;
                    }

                    $isGranted = (bool) $assignment[$flagKey];
                    $role = Role::where('id', $roleEnum->value)->first();
                    $permission = Permission::where('name', $roleEnum->toPermissionEnum()->keyForId($bookingTypeId))->first();

                    // Backstop of the request's rule: never grant a commander role on a type that does not have it.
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

            $this->cleanupRolePermissions(user: $user, rolePrefix: PermissionEnum::ADMIN->trimSuffix());
            $this->cleanupRolePermissions(user: $user, rolePrefix: PermissionEnum::ADMIN_ICT->trimSuffix());
            $this->auditPermissionChange($user, $permissionsBefore, $validated['reason'] ?? null);
            DB::commit();
            return $this->getAdminsWithPermission(identifier: $user->personal_number);
        } catch (DomainError $e) {
            // A refusal, not a failure: nothing changed and the answer is the rule's own.
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e->getMessage());          
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** Admin users paginated, searched by personal number or full-name prefix. */
    public function getAdmins(?string $identifier = null): mixed
    {
        try {

            $query = User::role([RoleEnum::ADMIN->value, RoleEnum::ADMIN_ICT->value])
                ->manageableBy(Auth::user())
                ->select('uuid', 'full_name', 'personal_number');

            if (!is_null($identifier)) {
                $identifier = str_replace(' ', '', $identifier);

                if (ctype_digit($identifier)) {
                    if (strlen($identifier) < self::MIN_LEN || strlen($identifier) > self::MAX_LEN) {
                        return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                    }
                    $query->where('personal_number', 'like', $identifier . '%');
                } else {
                    $query->whereRaw("REPLACE(full_name, ' ', '') LIKE ?", [$identifier . '%']);
                }
            }

            $admins = $query->paginate(PaginationEnum::PER_PAGE->value);
            $admins = $admins->map(function ($admin): array {
                return [
                    'uuid' => $admin->uuid,
                    'full_name' => $admin->full_name,
                    'personal_number' => $admin->personal_number,
                ];
            });
            return $admins->toArray();
     
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
       
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** In-house booking types with the user's is_admin flag for each. @return array|HttpStatusCodeEnum */
    public function getAdminPermissions(string $userUuid): array|HttpStatusCodeEnum
    {
        try {

            $user = User::where('uuid', $userUuid)->with(['roles', 'permissions'])
                ->where('is_deleted', false)->first();

            // A super admin is not shown, like a person that does not exist.
            if (!$user || !$user->isManageableBy(Auth::user())) {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }


            $bookingTypes = BookingType::where('is_outsource', false)
                ->where('id', '!=', BookingTypeEnum::EQUIPMENT_BOOKING->getBookingTypeId())
                ->with('roles')
                ->get();

            $userPermissions = $user->getAllPermissions()->pluck('name');

            // Ids of types that actually have the ADMIN role (infosec/ICT types do not).
            $typesWithAdmin = BookingTypeHasRole::query()
                ->where('role_id', RoleEnum::ADMIN->value)
                ->pluck('booking_type_id')
                ->map(fn($id) => (int) $id)
                ->all();

            // Ids of types with an ICT service desk commander (the ICT route's owner): the ICT types only.
            $typesWithIctAdmin = BookingTypeHasRole::query()
                ->where('role_id', RoleEnum::ADMIN_ICT->value)
                ->pluck('booking_type_id')
                ->map(fn($id) => (int) $id)
                ->all();

            $result = $bookingTypes->map(function ($bookingType) use ($userPermissions, $typesWithAdmin, $typesWithIctAdmin): array {
                $bookingTypeId = (int) $bookingType['id'];
                $hasAdmin = in_array($bookingTypeId, $typesWithAdmin, true);

                return [
                    'booking_type_id' => $bookingTypeId,
                    'name' => $bookingType['name'],
                    'display_name' => 'ניהול ' . $bookingType['display_name'],
                    'icon' => $bookingType['icon'] ?? null,
                    // null = role does not exist for this type → frontend shows —
                    // true/false = role exists, checkbox reflects the current grant
                    'is_admin' => $hasAdmin
                        ? $userPermissions->contains(PermissionEnum::ADMIN->value . $bookingTypeId)
                        : null,
                    // null = the type has no ICT commander (every camp type) → the screen shows —
                    'is_admin_ict' => in_array($bookingTypeId, $typesWithIctAdmin, true)
                        ? $userPermissions->contains(PermissionEnum::ADMIN_ICT->value . $bookingTypeId)
                        : null,
                ];
            });

            return [
                'role_options' => [
                    'admin' => RoleEnum::ADMIN->value,
                    'admin_ict' => RoleEnum::ADMIN_ICT->value,
                ],
                'user' => [
                    'full_name' => $user->full_name,
                    'personal_number' => $user->personal_number,
                ],
                'permissions' => $result->toArray()
            ];
        } catch (\Exception $e) {
            Log::error($e->getMessage()); 
            $this->storageService->logToS3();
      
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** The unit's selectable form fields (with options) for a booking type route name. @return array|HttpStatusCodeEnum */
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
                // A handler field's choices are the route's machinery (the רמ'ד תו'ב options are a shared mobile
                // contract), an org-driven field (options_source) has no option rows, and a field that is not a
                // choice list (the declaration CHECKBOX) takes no options at all - none is edited here.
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
            // The stable code of the option (e.g. a clearance level), when the screen sends one; an existing code is kept otherwise.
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

            // An input option holds a typed value, so only text or number fields can have it.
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
                // A field whose choices all carry codes (the clearance levels) compares codes, not names: a new choice needs one too.
                $coded = OptionField::query()->where('form_field_id', $formFieldId)->where('is_active', true)->whereNull('option_field_id');

                if ($code === null && $coded->exists() && !$coded->clone()->whereNull('code')->exists()) {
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
                // Options made here take ids from the web-created band: 1-10000 mirror the mobile app's option ids.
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
            // Roll back a transaction this method left open (e.g. a failed audit row); the caller's own stays.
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

    /** Upserts a unit's booking type statement; a null $showTime keeps the current value. @return array|HttpStatusCodeEnum */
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

    /** Options as they are now (id => name and parent), for the audit row. @return array<int, array{name: string, parent_id: ?int}> */
    private function optionSnapshot(int $formFieldId): array
    {
        // Archived options are out of the list (see discardOption), which tells the mobile app they went.
        return OptionField::query()
            ->where('form_field_id', $formFieldId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'name', 'option_field_id'])
            ->mapWithKeys(fn (OptionField $option): array => [(int) $option->id => ['name' => (string) $option->name, 'parent_id' => $option->option_field_id === null ? null : (int) $option->option_field_id]])
            ->all();
    }

    /**
     * Audits the options added, renamed, moved or removed, not the whole list.
     * @param array<int, array{name: string, parent_id: ?int}> $before optionSnapshot() before the change
     */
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

    /**
     * Queues one file for the mobile app with the option changes of the request; an option out of the list but still stored was archived.
     * @param array<int, array{name: string, parent_id: ?int}> $before @param array<int, array{name: string, parent_id: ?int}> $after
     */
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

            // What the mobile app needs to draw a new option as this system has it.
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

    /** The unit's booking type statement as it is now, for the audit row; empty when none. @return array<string, mixed> */
    private function statementSnapshot(int $unitId, int $bookingTypeId): array
    {
        $statement = BookingTypeHasStatement::query()->where('unit_id', $unitId)->where('booking_type_id', $bookingTypeId)->first();

        return $statement === null ? [] : [
            'statement' => $statement->statement,
            'is_active' => (bool) $statement->is_active,
            'show_time' => $statement->show_time?->value,
        ];
    }

    /** Finds the user by uuid or personal number; creates one when no uuid is sent and none exists. */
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


        // A free-text option carries its typed value, so it always travels as an item.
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

            // Out-unit food: the sandwiches / trays choice is a select, the sensitivities are quantity items.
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


    /** Recursively creates or updates options and their children. */
    public function syncOptionRecursively(array $options, ?int $formFieldId = null, ?int $parentId = null): void
    {
        
        try {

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
                $option = OptionField::where('id', $optionId)->first(); 
            }
            
            // The stable code of the option, when the node carries one (an existing code is kept otherwise).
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
                // Options made here take ids from the web-created band: 1-10000 mirror the mobile app's option ids.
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

    /** Remove a role from the user if they hold no permissions for it. */
    private function cleanupRolePermissions(User $user, string $rolePrefix): void
    {

        $role = Role::where('name', $rolePrefix)->first();

        if ($role) {

            // Parsed, not a prefix match: "admin_" must not count "admin_ict_20" (nor "approver_" count "vice_approver_3").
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
            ? OptionField::where('id',$data['option_id'])->first() ?? null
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
            // Options made here take ids from the web-created band: 1-10000 mirror the mobile app's option ids.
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

    /**
     * Archives the option when a booking chose it (deleting would delete those bookings' values; history is never altered), else deletes it.
     */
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
                $query->whereIn('id', [RoleEnum::ADMIN->value, RoleEnum::ADMIN_ICT->value]);
            })
                ->when($identifier, function ($query, $identifier) {
                    $query->where(function ($q) use ($identifier) {
                        $q->where('personal_number', 'like', $identifier . '%')
                            ->orWhere('full_name', 'like', $identifier . '%');
                    });
                })
                ->with([
                    'roles',
                    'permissions' => function ($query) {
                        $query->where(function ($q) {
                            $q->where('name', 'like', PermissionEnum::ADMIN->value . '%');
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

    /**
     * Options nobody edits on this screen: a handler field's (the route's machinery - the רמ'ד תו'ב choices are a
     * shared mobile contract), and an org-driven field's (options_source - its choices live in the org tables).
     */
    private function refuseManagedField(int $formFieldId): ?HttpStatusCodeEnum
    {
        $field = FormField::query()->find($formFieldId);

        if ($field === null) {
            return HttpStatusCodeEnum::NOT_FOUND;
        }

        // 2026-12-01: a field not DEFINED as a choice list (רשימת בחירה) can never gain options - a checkbox is
        // binary and a text field takes a typed value, so their "choices" would be nonsense the form never shows.
        return $field->isMobileOwned() || $field->isHandlerField() || $field->options_source !== null
            || !in_array((int) $field->field_type_id, FieldTypeEnum::choiceListTypeIds(), true)
            ? HttpStatusCodeEnum::FORBIDDEN
            : null;
    }

    /**
     * Renames a field's Hebrew label - the one edit the settings screen allows on fields that are NOT choice lists
     * (typed inputs and the Vatican-filled fields), and on choice lists too. Only the label: the machinery
     * (field_name, type, rules, autofill) never moves, and the shared mobile contract's fields are untouchable.
     */
    public function updateFieldLabel(int $formFieldId, string $displayName): array|HttpStatusCodeEnum
    {
        try {
            $field = FormField::query()->find($formFieldId);

            if ($field === null) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            if ($field->isMobileOwned()) {
                return HttpStatusCodeEnum::FORBIDDEN;
            }

            $displayName = trim($displayName);

            if ($displayName === '') {
                return HttpStatusCodeEnum::BAD_REQUEST;
            }

            $before = (string) $field->field_display_name;
            $field->update(['field_display_name' => $displayName]);

            app(AuditService::class)->record([
                'action' => 'config.field.rename',
                'entity_type' => 'form_field',
                'entity_id' => (string) $field->id,
                'unit_id' => $field->unit_id,
                'booking_type_id' => $field->booking_type_id,
                'before' => ['field_display_name' => $before],
                'after' => ['field_display_name' => $displayName],
            ], Auth::user());

            return ['form_field_id' => (int) $field->id, 'field_display_name' => $displayName];
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** Where the uploaded הנחיות ביטחון המידע PDF lives in the bucket; GET /requester/infosec-guidelines serves it first. */
    public const INFOSEC_GUIDELINES_KEY = 'infosec-guidelines/guidelines.pdf';

    /** Stores the real regulations PDF the commanders upload - from then on every requester reads it instead of the placeholder. */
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

}
