<?php

namespace App\Services;

use App\Domain\Org\VaticanPlacement;
use App\Domain\Workflow\InfosecGate;
use App\Domain\Workflow\Workflow;
use App\Enums\ActionTypeEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\FormSectionEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Exceptions\DomainError;
use App\Http\Middleware\ApplyViewAs;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Resources\RequesterFormResource;
use App\Models\ApplicationLog;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingTypeHasRole;
use App\Models\BookingValue;
use App\Models\Comment;
use App\Models\File;
use App\Models\FormField;
use App\Models\GroupBookingType;
use App\Models\OptionField;
use App\Models\Image;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Support\MultiChoice;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RequesterService
{
    private ?array $requesterRolesByType = null;

    public function __construct(
        private readonly StorageService $storageService,
        private readonly PersonLookupService $personLookup,
        private readonly AuditService $audit,
    ) {
    }

    // GET /requester/catalog

    public function getCatalog(): array
    {
        /** @var User $user */
        $user = Auth::user();

        $availableIds = $this->availableBookingTypeIds($user);

        // Booking types that belong to a topic-group (infosec / ICT).
        $topicGroups = GroupBookingType::whereNotNull('topic')
            ->with(['bookingTypes'])
            ->get();

        $topicTypeIds = $topicGroups->flatMap(fn ($g) => $g->bookingTypes->pluck('id'))->unique()->all();

        // Build the topic tree (filtered to available ids).
        $topics = $this->buildTopicTree($topicGroups, $availableIds);

        // Everything else is a plain domain.
        $domainIds = array_diff($availableIds, $topicTypeIds);
        $domains = BookingType::whereIn('id', $domainIds)->orderBy('position')->get();

        return [
            'topics' => $topics,
            'domains' => $domains->map(fn ($bt) => [
                'id' => $bt->id,
                'name' => $bt->name,
                'display_name' => $bt->display_name,
                'icon' => $bt->icon,
                'position' => $bt->position,
            ])->values(),
        ];
    }

    // GET /requester/form/{bookingTypeId}

    public function getFormDetails(int $bookingTypeId): ?AnonymousResourceCollection
    {
        /** @var User $user */
        $user = Auth::user();

        $fields = FormField::where('booking_type_id', $bookingTypeId)
            ->where('unit_id', $user->unit_id)
            ->whereNull('form_field_id')
            ->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))
            ->section(FormSectionEnum::REQUESTER)
            ->with([
                'fieldType',
                'optionField.fieldType',
                'childFormFields.fieldType',
                'childFormFields.optionField.fieldType',
            ])
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return RequesterFormResource::collection($fields);
    }

    // GET /requester/person-lookup

    public function lookupPerson(User $user, int $bookingTypeId, string $personalNumber): array
    {
        $result = $this->personLookup->byPersonalNumber($personalNumber);

        $this->audit->record([
            'action' => 'person.lookup',
            'entity_type' => 'person',
            'entity_id' => $personalNumber,
            'unit_id' => $user->unit_id,
            'booking_type_id' => $bookingTypeId,
            'after' => ['found' => $result['found'], 'available' => $result['available'], 'source' => $result['source']],
        ], $user);

        // The classification never reaches the browser: it is the server's own input to InfosecGate, not a form value.
        $person = $result['person'] === null ? null : array_diff_key($result['person'], ['clearance_level' => true]);

        // The unit the form's departments are limited to: the same answer the booking check gives, so the form never offers a department the server rejects.
        if ($person !== null) {
            $person['unit_id'] = $this->personUnitId($bookingTypeId, $personalNumber, $person['unit'] ?? null);
        }

        return ['found' => $result['found'], 'available' => $result['available'], 'person' => $person];
    }

    private function personUnitId(int $bookingTypeId, string $personalNumber, ?string $vaticanUnit): ?int
    {
        $local = \App\Models\User::query()->where('personal_number', $personalNumber)->where('is_deleted', false)->orderBy('id')->first();

        if ($local !== null && $local->unit_id !== null) {
            return (int) $local->unit_id;
        }

        $name = trim((string) $vaticanUnit);

        if ($name === '') {
            return null;
        }

        $unit = \App\Http\Resources\RequesterFormResource::wiredUnits($bookingTypeId)
            ->first(fn (\App\Models\Unit $row): bool => $row->displayName() === $name || $row->name === $name);

        return $unit === null ? null : (int) $unit->id;
    }

    public function hasPersonLookup(int $bookingTypeId, ?int $unitId): bool
    {
        return FormField::query()
            ->where('booking_type_id', $bookingTypeId)
            ->where('unit_id', $unitId)
            ->where('lookup_source', 'person')
            ->where('is_active', true)
            ->exists();
    }

    // POST /bookings/{bookingTypeId}

    /**
     * createBooking() behind the Idempotency-Key header: a resend of the same request (the first answer was lost)
     * gets the booking already made. The key is claimed first, so a resend that arrives while the first one is still
     * running waits on the unique index and then reads its result.
     */
    public function createBookingOnce(StoreBookingRequest $request, int $bookingTypeId): Booking
    {
        $key = (string) $request->header('Idempotency-Key');

        if ($key === '') {
            return $this->createBooking($request, $bookingTypeId);
        }

        if (strlen($key) > 80) {
            throw new DomainError('מפתח הפעולה ארוך מדי.', 422);
        }

        $userId = (int) Auth::id();
        $hash = hash('sha256', (string) json_encode([
            'booking.create', $bookingTypeId, $request->input('values'), $request->input('option_values'), $request->input('comment'),
            array_map(fn ($file): array => [$file->getClientOriginalName(), $file->getSize()], array_values($request->file('files', []))),
        ]));

        try {
            return DB::transaction(function () use ($request, $bookingTypeId, $userId, $key, $hash): Booking {
                $id = DB::table('idempotency_keys')->insertGetId([
                    'user_id' => $userId, 'key' => $key, 'request_hash' => $hash, 'response' => '{}',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $booking = $this->createBooking($request, $bookingTypeId);
                DB::table('idempotency_keys')->where('id', $id)->update(['response' => json_encode(['booking_id' => $booking->id])]);

                return $booking;
            });
        } catch (UniqueConstraintViolationException $e) {
            $row = DB::table('idempotency_keys')->where('user_id', $userId)->where('key', $key)->first();

            // Another unique index was hit (the key was never taken): that is its own error.
            if ($row === null) {
                throw $e;
            }

            if ($row->request_hash !== $hash) {
                throw new DomainError('מפתח הפעולה כבר שימש לבקשה אחרת', 422);
            }

            return Booking::with(['bookingType', 'status'])->findOrFail(json_decode($row->response, true)['booking_id']);
        }
    }

    public function createBooking(StoreBookingRequest $request, int $bookingTypeId): Booking
    {
        /** @var User $user */
        $user = Auth::user();
        $unitId = (int) $user->unit_id;

        $uploadedKeys = [];

        try {
            return DB::transaction(function () use ($request, $bookingTypeId, $user, $unitId, &$uploadedKeys): Booking {
                $webOnly = BookingTypeEnum::isWebOnlyId($bookingTypeId);

                $fields = FormField::where('booking_type_id', $bookingTypeId)
                    ->where('unit_id', $unitId)
                    ->get()
                    ->keyBy('id');

                [$values, $lookup, $person] = $this->applyPersonLookup($fields, $request->input('values', []));

                // The gate reads the looked-up person, never the browser: it must run after the lookup and before the status.
                $gate = $this->infosecGate($bookingTypeId, $fields, $values, $person);
                $initialStatus = app(Workflow::class)->initialStatus($bookingTypeId, $gate['required']);

                $booking = Booking::create([
                    'unit_id' => $unitId,
                    'booking_type_id' => $bookingTypeId,
                    'user_id' => $user->id,
                    'status_id' => $initialStatus->value,
                    'status_source' => 'web',
                    'status_changed_at' => now(),
                    'is_exported' => false,
                    'is_status_exported' => $webOnly,
                    'needs_infosec_approval' => $gate['required'],
                ]);

                $this->storeValues($booking, $values, $fields, $request->input('option_values', []));
                if (BookingTypeEnum::allowsRequesterAttachments($bookingTypeId)) {
                    $this->storeFiles($booking, $request->file('files', []), $uploadedKeys);
                }
                $this->storeComment($booking, $request->input('comment'));

                ApplicationLog::query()->create([
                    'booking_id' => $booking->id,
                    'action_type_id' => ActionTypeEnum::STORE_BOOKING->value,
                    'status_id' => $initialStatus->value,
                    'source' => 'web',
                    'correlation_id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'is_exported' => false,
                ]);

                $this->audit->record([
                    'action' => 'booking.create',
                    'entity_type' => 'booking',
                    'entity_id' => $booking->serial_number,
                    'booking_serial' => $booking->serial_number,
                    'unit_id' => $unitId,
                    'booking_type_id' => $bookingTypeId,
                    'after' => ['status_id' => $initialStatus->value, 'lookup' => $lookup, 'infosec_gate' => $gate['reason']],
                    'source' => 'web',
                ], $user);

                return $booking->load(['bookingType', 'status']);
            });
        } catch (\Throwable $e) {
            // Bucket objects are outside the transaction: remove completed uploads on any later failure.
            foreach ($uploadedKeys as $objectKey) {
                try {
                    if (!$this->storageService->deleteFile($objectKey)) {
                        Log::warning('RequesterService: could not clean up a rolled-back attachment');
                    }
                } catch (\Throwable $cleanupError) {
                    Log::warning('RequesterService: attachment cleanup failed: ' . $cleanupError->getMessage());
                }
            }

            throw $e;
        }
    }

    // GET /requester/counters

    public function getCounters(): array
    {
        $userId = Auth::id();
        $unitId = (int) Auth::user()->unit_id;

        $terminalIds = StatusBookingEnum::terminalIds();
        $doneIds = app(Workflow::class)->completedStatusIds();

        $bookings = Booking::where('user_id', $userId)
            ->where('unit_id', $unitId)
            ->get(['status_id']);

        $open = $bookings->whereNotIn('status_id', $terminalIds)->count();
        $done = $bookings->whereIn('status_id', $doneIds)->count();

        // "action" = waiting for the user (PENDING_FILE = 8).
        $actionIds = [StatusBookingEnum::PENDING_FILE->value];
        $action = $bookings->whereIn('status_id', $actionIds)->count();

        // "handling" = open but NOT waiting for the user.
        $handling = $bookings->whereNotIn('status_id', $terminalIds)
            ->whereNotIn('status_id', $actionIds)
            ->count();

        return compact('open', 'action', 'handling', 'done');
    }

    // Private helpers

    public function availableBookingTypeIds(User $user): array
    {
        $unitIds = UnitHasBookingType::where('unit_id', $user->unit_id)->pluck('booking_type_id')->map(fn ($id): int => (int) $id)->all();
        $requesterRolesByType = $this->requesterRolesByType();

        // "תצוגה כ...": the signed-in commander looking through a role sees what that role may open, not their own.
        $viewAs = $user->is(Auth::user()) ? ApplyViewAs::of(request()) : null;

        if ($viewAs !== null) {
            $permissionNames = $viewAs->permissionNames();
            $isSuperAdmin = $viewAs->isSuperAdmin();
            $hasSpecialRole = $viewAs->role !== RoleEnum::USER;
        } else {
            $permissionNames = $user->validPermissionNames();
            $isSuperAdmin = $user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName());
            $hasSpecialRole = $user->getRoleNames()->contains(fn (string $name): bool => $name !== RoleEnum::USER->toSpatieRoleName());
        }

        $topicTypeIds = ($hasSpecialRole || $isSuperAdmin)
            ? GroupBookingType::whereNotNull('topic')->with('bookingTypes:id')->get()->flatMap(fn ($group) => $group->bookingTypes->pluck('id'))->map(fn ($id): int => (int) $id)->all()
            : [];

        $handledTypeIds = [];

        foreach ($permissionNames as $permissionName) {
            $parsed = PermissionEnum::parsePermissionName($permissionName);

            // The ביטחון מידע / תקשוב people open the requests of the types they stand over; the camp commander keeps
            // the plain requester rule of their own types (the camp forms already name their requester role).
            if ($parsed !== null && in_array($parsed['permission'], [PermissionEnum::INFOSEC_OFFICER, PermissionEnum::ADMIN_ICT, PermissionEnum::ADMIN_INFOSEC], true)) {
                $handledTypeIds[] = $parsed['booking_type_id'];
            }
        }

        $permitted = [];

        foreach ($unitIds as $bookingTypeId) {
            $requesterRoles = $requesterRolesByType[$bookingTypeId] ?? [RoleEnum::USER];

            $holdsRequesterPermission = in_array($bookingTypeId, $handledTypeIds, true);

            foreach ($requesterRoles as $role) {
                if (in_array($role->toPermissionEnum()->keyForId($bookingTypeId), $permissionNames, true)) {
                    $holdsRequesterPermission = true;
                    break;
                }
            }

            $plainRequester = in_array(RoleEnum::USER, $requesterRoles, true);
            $isTopicType = in_array($bookingTypeId, $topicTypeIds, true);

            if ($holdsRequesterPermission || ($isTopicType && ($isSuperAdmin || ($hasSpecialRole && $plainRequester)))) {
                $permitted[] = $bookingTypeId;
            }
        }

        return $permitted;
    }

    private function requesterRolesByType(): array
    {
        if ($this->requesterRolesByType !== null) {
            return $this->requesterRolesByType;
        }

        $byType = [];

        foreach (BookingTypeHasRole::query()->get(['booking_type_id', 'role_id']) as $link) {
            $role = RoleEnum::tryFrom((int) $link->role_id);

            if ($role !== null && $role->isRequesterRole()) {
                $byType[(int) $link->booking_type_id][] = $role;
            }
        }

        return $this->requesterRolesByType = $byType;
    }

    private function buildTopicTree(
        \Illuminate\Database\Eloquent\Collection $topicGroups,
        array $availableIds,
    ): array {
        $tree = [];

        foreach ($topicGroups as $group) {
            $topic = $group->topic;

            if (!isset($tree[$topic])) {
                $tree[$topic] = [
                    'name' => $topic,
                    'display_name' => $this->topicDisplayName($topic),
                    'icon' => $group->icon,
                    'position' => $group->position,
                    'groups' => [],
                ];
            }

            $groupTypes = $group->bookingTypes
                ->filter(fn ($bt) => in_array($bt->id, $availableIds, true))
                ->map(fn ($bt) => [
                    'id' => $bt->id,
                    'name' => $bt->name,
                    'display_name' => $bt->display_name,
                    'description' => $bt->description,
                    'icon' => $bt->icon,
                    'position' => $bt->position,
                ])
                ->values();

            if ($groupTypes->isNotEmpty()) {
                $tree[$topic]['groups'][] = [
                    'id' => $group->id,
                    'name' => $group->name,
                    'display_name' => $group->display_name,
                    'position' => $group->position,
                    'booking_types' => $groupTypes,
                ];
            }
        }

        return array_values(array_filter($tree, fn ($t) => !empty($t['groups'])));
    }

    private function topicDisplayName(string $topic): string
    {
        return match ($topic) {
            'infosec' => 'ביטחון מידע',
            'ict' => 'תקשוב',
            default => $topic,
        };
    }

    /** @return array{0: array<int|string, mixed>, 1: ?string, 2: ?array<string, mixed>} values, what the lookup did, and the person it found */
    private function applyPersonLookup($fields, array $values): array
    {
        $lookupField = $fields->first(fn (FormField $field): bool => $field->lookup_source === 'person' && (bool) $field->is_active);

        if ($lookupField === null) {
            return [$values, null, null];
        }

        $personalNumber = trim((string) ($values[$lookupField->id] ?? $values[(string) $lookupField->id] ?? ''));

        if ($personalNumber === '') {
            return [$values, null, null];
        }

        $result = $this->personLookup->byPersonalNumber($personalNumber);

        if (!$result['found']) {
            return [$values, $result['available'] ? 'not_found' : 'unavailable', null];
        }

        foreach ($fields as $field) {
            $key = $field->autofill_key;

            if ($key === null || !(bool) $field->is_active || !($field->autofill_locked ?? true)) {
                continue;
            }

            $looked = $result['person'][$key] ?? null;

            if ($looked === null || $looked === '') {
                continue;
            }

            if ($field->options_source === VaticanPlacement::DEPARTMENTS) {
                $looked = VaticanPlacement::departmentFor($result['person']['unit'] ?? null, (string) $looked);

                if ($looked === null) {
                    continue;
                }
            }

            // what the requester chose.
            if (in_array((int) $field->field_type_id, FieldTypeEnum::selectedFieldTypeIds(), true)) {
                $optionId = OptionField::query()
                    ->where('form_field_id', $field->id)
                    ->whereNull('option_field_id')
                    ->where('is_active', true)
                    ->where('name', trim((string) $looked))
                    ->value('id');

                if ($optionId !== null) {
                    $values[$field->id] = (int) $optionId;
                }

                continue;
            }

            $values[$field->id] = $looked;
        }

        return [$values, 'found', $result['person']];
    }

    /**
     * Does this new request wait for ביטחון מידע? Decided here, on the server, from the person the registry returned.
     *
     * @return array{required: bool, reason: string}
     */
    private function infosecGate(int $bookingTypeId, $fields, array $values, ?array $person): array
    {
        // The rule itself lives in InfosecGate; this only spares the lookups on a type that never meets the gate.
        if (!in_array($bookingTypeId, BookingTypeEnum::infosecGatedIds(), true)) {
            return InfosecGate::decide(null, null, null);
        }

        $type = BookingTypeEnum::fromBookingTypeName((string) BookingType::query()->whereKey($bookingTypeId)->value('name'));

        return InfosecGate::decide($type, $person, $this->chosenOptionName($fields, $values, 'network'));
    }

    /** The NAME of the option chosen in a select, by field name; null when the form has no such field or nothing was picked. */
    private function chosenOptionName($fields, array $values, string $fieldName): ?string
    {
        $field = $fields->first(fn (FormField $candidate): bool => $candidate->field_name === $fieldName);

        if ($field === null) {
            return null;
        }

        $optionId = $values[$field->id] ?? $values[(string) $field->id] ?? null;

        if ($optionId === null || $optionId === '') {
            return null;
        }

        return OptionField::query()->whereKey((int) $optionId)->where('form_field_id', $field->id)->value('name');
    }

    private function storeValues(Booking $booking, array $values, $fields, array $typed = []): void
    {
        foreach ($values as $fieldId => $value) {
            $field = $fields->get((int) $fieldId);
            if (!$field) {
                continue;
            }

            if ($field->isHandlerField()) {
                continue;
            }

            // Upload fields (FILE/IMAGE) are handled separately.
            if (FieldTypeEnum::isUploadFieldTypeId((int) $field->field_type_id)) {
                continue;
            }

            if (!$this->dependsOnHolds($field, $fields, $values)) {
                continue;
            }

            if (MultiChoice::appliesTo($field)) {
                foreach (MultiChoice::optionIds($value) as $optionId) {
                    BookingValue::create([
                        'booking_id' => $booking->id,
                        'form_field_id' => $field->id,
                        'option_field_id' => $optionId,
                        'value' => null,
                    ]);
                }

                continue;
            }

            $optionFieldId = null;
            if ((int) $field->field_type_id === FieldTypeEnum::SELECT->value) {
                $optionFieldId = $value !== null ? (int) $value : null;
                $typedValue = trim((string) ($typed[$fieldId] ?? ''));
                $option = $optionFieldId ? OptionField::find($optionFieldId) : null;
                $isInput = $option && RequesterFormResource::asksForValue($option);
                $value = $isInput && $typedValue !== '' ? $typedValue : null;
            }

            BookingValue::create([
                'booking_id' => $booking->id,
                'form_field_id' => $field->id,
                'option_field_id' => $optionFieldId,
                'value' => $value === null ? null : (is_scalar($value) ? (string) $value : $value),
            ]);
        }
    }

    private function dependsOnHolds(FormField $field, $fields, array $values): bool
    {
        $condition = $field->depends_on;

        if (!is_array($condition) || !isset($condition['field'])) {
            return true;
        }

        $parent = $fields->first(fn (FormField $candidate): bool => $candidate->field_name === $condition['field']);
        $parentValue = $parent !== null ? (string) ($values[$parent->id] ?? $values[(string) $parent->id] ?? '') : '';
        $parentLabel = $parentValue !== '' ? (OptionField::query()->whereKey($parentValue)->value('name') ?? $parentValue) : '';
        $wanted = (array) ($condition['values'] ?? []);

        return $wanted === [] ? $parentValue !== '' : in_array($parentLabel, $wanted, true);
    }

    private function storeFiles(Booking $booking, array $files, array &$uploadedKeys): void
    {
        $folder = 'portal-uploads/' . $booking->uuid;

        foreach ($files as $uploadedFile) {
            $extension = strtolower($uploadedFile->getClientOriginalExtension());
            $originalName = Str::slug(pathinfo($uploadedFile->getClientOriginalName(), PATHINFO_FILENAME));
            $fileName = ($originalName ?: Str::uuid()) . '.' . $extension;

            $objectKey = $this->storageService->putLocalFileToBucket(
                $uploadedFile->getRealPath(),
                $fileName,
                $folder
            );
            $uploadedKeys[] = $objectKey;

            $isImage = in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);

            if ($isImage) {
                $image = Image::create([
                    'name' => Str::uuid(),
                    'display_name' => $uploadedFile->getClientOriginalName(),
                    'path' => $objectKey,
                    'file_name' => basename($objectKey),
                ]);
                DB::table('booking_has_images')->insert([
                    'booking_id' => $booking->id,
                    'image_id' => $image->id,
                    'form_field_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $file = File::create([
                    'name' => Str::uuid(),
                    'display_name' => $uploadedFile->getClientOriginalName(),
                    'path' => $objectKey,
                    'file_name' => basename($objectKey),
                ]);
                DB::table('booking_has_files')->insert([
                    'booking_id' => $booking->id,
                    'file_id' => $file->id,
                    'form_field_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    private function storeComment(Booking $booking, mixed $comment): void
    {
        $comment = is_string($comment) ? trim($comment) : '';

        if ($comment === '') {
            return;
        }

        Comment::create([
            'booking_id' => $booking->id,
            'user_id' => Auth::id(),
            'comment' => $comment,
        ]);
    }
}
