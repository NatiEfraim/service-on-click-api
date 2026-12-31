<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Domain\Sync\StatusConflictResolver;
use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\FieldTypeEnum;
use App\Enums\JsonModelTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Enums\UnitEnum;
use App\Jobs\ImportBookingJsonChunkJob;
use App\Models\ApplicationLog;
use App\Models\BarberBooking;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingValue;
use App\Models\Comment;
use App\Models\Department;
use App\Models\File;
use App\Models\FormField;
use App\Models\Image;
use App\Models\OptionField;
use App\Models\SyncConflict;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Support\JsonTimestamp;
use App\Traits\ReadsImportJsonFiles;
use App\Traits\ResolvesBarberSchedule;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportBookingService
{
    use ReadsImportJsonFiles, ResolvesBarberSchedule;

    private array $unitIdByBookingType = [];

    private ?int $barberSlotMinutes = null;

    private array $customFieldIds = [];

    private array $customOptionIds = [];

    private array $handlerOptionIds = [];

    private array $appOptionIds = [];

    private ?array $knownDepartmentIds = null;

    public function __construct(
        private readonly StorageService $storageService,
        private readonly UserService $userService,
        private readonly AttachmentService $attachmentService,
        private readonly AppOptionService $appOptionService,
    ) {
    }

    protected function jsonModelType(): JsonModelTypeEnum
    {
        return JsonModelTypeEnum::EXPORT_BOOKING;
    }

    protected function chunkSize(): int
    {
        return max(1, (int) config('app.import_json.booking_chunk_size', 100));
    }

    protected function makeChunkJob(array $rows, int $chunkIndex): object
    {
        return new ImportBookingJsonChunkJob($rows, $chunkIndex);
    }

    public function importChunk(array $bookingsChunk, int $chunkIndex): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0, 'values_skipped' => 0, 'comments_added' => 0, 'attachments_added' => 0];

        $serials = [];

        foreach ($bookingsChunk as $bookingData) {
            if (is_array($bookingData) && is_numeric($bookingData['serial_number'] ?? null)) {
                $serials[] = (int) $bookingData['serial_number'];
            }
        }

        $existingBookings = Booking::whereIn('serial_number', $serials)->get()->keyBy('serial_number')->all();
        $bookingTypeIds = array_flip(BookingType::pluck('id')->map(fn ($id) => (int) $id)->all());
        [$formFields, $optionFields] = $this->loadFormFields($bookingsChunk);

        $prepared = [];

        foreach ($bookingsChunk as $index => $bookingData) {
            $row = $this->prepareRow($bookingData, $existingBookings, $bookingTypeIds, $formFields, $optionFields);

            if (is_string($row)) {
                Log::warning("ImportBookingService: chunk {$chunkIndex} row {$index} skipped: {$row}.");
                $stats['skipped']++;
                continue;
            }

            $stats['values_skipped'] += $row['values_skipped'];
            $prepared[$index] = $row;
        }

        $unitIdByPersonalId = [];

        foreach ($prepared as $row) {
            foreach ([$row['owner_personal_id'], ...array_column($row['comments'], 'personal_id')] as $personalId) {
                if ($personalId !== null) {
                    $unitIdByPersonalId[$personalId] ??= $row['unit_id'];
                }
            }
        }

        $userIds = $this->userService->idsByPersonalId($unitIdByPersonalId);

        $failures = [];

        foreach ($prepared as $index => $row) {
            try {
                $saved = $this->saveRow($row, $userIds);
                $stats[$saved['outcome']]++;
                $stats['comments_added'] += $saved['comments_added'];
                $stats['attachments_added'] += $saved['attachments_added'];
            } catch (\Exception $e) {
                $stats['failed']++;
                $failures[] = "row {$index} (booking {$row['serial_number']}): " . $e->getMessage();
                Log::error("ImportBookingService: chunk {$chunkIndex} row {$index} failed: " . $e->getMessage());
            }
        }

        Log::info("ImportBookingService: chunk {$chunkIndex} done - " . count($bookingsChunk) . " rows: {$stats['created']} created, {$stats['updated']} updated, "
            . "{$stats['unchanged']} unchanged, {$stats['skipped']} skipped, {$stats['failed']} failed; {$stats['values_skipped']} values skipped, {$stats['comments_added']} comments added, {$stats['attachments_added']} files and images linked.");

        if ($failures !== []) {
            throw new \RuntimeException(count($failures) . ' of ' . count($bookingsChunk) . ' bookings could not be saved, the first: ' . $failures[0]);
        }

        return $stats;
    }

    public function importedData(int $perPage = 10, ?int $bookingTypeId = null, ?string $serialNumber = null): array
    {
        $page = Booking::query()
            ->with([
                'bookingType', 'status', 'user', 'comments.user', 'files', 'images',
                'bookingValue.formField', 'bookingValue.optionField',
                'applicationLog.actionType', 'applicationLog.user',
            ])
            ->when($bookingTypeId, fn ($query) => $query->where('booking_type_id', $bookingTypeId))
            ->when($serialNumber, fn ($query) => $query->where('serial_number', 'like', $serialNumber . '%'))
            ->orderBy('id')
            ->paginate($perPage);

        $barberSlots = BarberBooking::whereIn('booking_id', $page->getCollection()->pluck('id'))->get()->keyBy('booking_id');

        $page->through(fn (Booking $booking): array => [
            'serial_number' => $booking->serial_number,
            'uuid' => $booking->uuid,
            'booking_type' => ['id' => $booking->booking_type_id, 'name' => $booking->bookingType?->name, 'display_name' => $booking->bookingType?->display_name],
            'status' => ['id' => $booking->status_id, 'name' => $booking->status?->name, 'display_name' => $booking->status?->display_name],
            'unit_id' => $booking->unit_id,
            'owner' => ['personal_id' => $booking->user?->personal_id, 'personal_number' => $booking->user?->personal_number, 'full_name' => $booking->user?->full_name],
            'created_at' => Carbon::parse($booking->getRawOriginal('created_at'))->toDateTimeString(),
            'updated_at' => Carbon::parse($booking->getRawOriginal('updated_at'))->toDateTimeString(),
            'values' => $booking->bookingValue->map(fn (BookingValue $value): array => [
                'form_field_id' => $value->form_field_id,
                'field' => $value->formField?->field_display_name,
                'option_field_id' => $value->option_field_id,
                'option' => $value->optionField?->name,
                'value' => $value->value,
            ])->values()->all(),
            'comments' => $booking->comments->map(fn (Comment $comment): array => [
                'personal_id' => $comment->user?->personal_id,
                'comment' => $comment->comment,
            ])->values()->all(),
            'files' => $booking->files->pluck('name')->values()->all(),
            'images' => $booking->images->pluck('name')->values()->all(),
            'application_logs' => $booking->applicationLog->map(fn (ApplicationLog $log): array => [
                'action_type_id' => $log->action_type_id,
                'action' => $log->actionType?->type,
                'personal_id' => $log->user?->personal_id,
                'created_at' => Carbon::parse($log->getRawOriginal('created_at'))->toDateTimeString(),
            ])->values()->all(),
            'barber_slot' => $barberSlots->has($booking->id) ? $barberSlots->get($booking->id)->only(['date', 'start_time', 'end_time', 'is_deleted']) : null,
        ]);

        return [
            'totals' => [
                'bookings' => Booking::count(),
                'booking_values' => BookingValue::count(),
                'comments' => Comment::count(),
                'files' => File::count(),
                'images' => Image::count(),
                'application_logs' => ApplicationLog::count(),
                'barber_bookings' => BarberBooking::count(),
                'users' => User::count(),
            ],
            'bookings_by_type' => Booking::query()->selectRaw('booking_type_id, COUNT(*) as total')->groupBy('booking_type_id')->orderBy('booking_type_id')->pluck('total', 'booking_type_id')->all(),
            'bookings_by_status' => Booking::query()->selectRaw('status_id, COUNT(*) as total')->groupBy('status_id')->orderBy('status_id')->pluck('total', 'status_id')->all(),
            'application_logs_by_action' => ApplicationLog::query()->selectRaw('action_type_id, COUNT(*) as total')->groupBy('action_type_id')->orderBy('action_type_id')->pluck('total', 'action_type_id')->all(),
            'bookings' => $page,
        ];
    }

    private function prepareRow(mixed $bookingData, array $existingBookings, array $bookingTypeIds, array $formFields, array $optionFields): array|string
    {
        if (!is_array($bookingData)) {
            return 'row is not an object';
        }

        if (!is_numeric($bookingData['serial_number'] ?? null) || (int) $bookingData['serial_number'] <= 0) {
            return 'missing or invalid serial_number';
        }

        $serialNumber = (int) $bookingData['serial_number'];

        if (!is_numeric($bookingData['status_id'] ?? null) || !StatusBookingEnum::tryFrom((int) $bookingData['status_id'])) {
            return 'missing or unknown status_id ' . json_encode($bookingData['status_id'] ?? null);
        }

        $booking = $existingBookings[$serialNumber] ?? null;
        $bookingTypeId = is_numeric($bookingData['booking_type_id'] ?? null) ? (int) $bookingData['booking_type_id'] : null;
        $ownerPersonalId = null;

        if ($booking === null) {
            if ($bookingTypeId === null) {
                return "booking {$serialNumber} is not saved here and the row is only a change record";
            }

            if (!isset($bookingTypeIds[$bookingTypeId])) {
                return "unknown booking_type_id {$bookingTypeId}";
            }

            $ownerPersonalId = UserService::normalizePersonalId($bookingData['booking_owner_personal_id'] ?? null);

            if ($ownerPersonalId === null) {
                return 'missing or invalid booking_owner_personal_id';
            }
        } else {
            if ($bookingTypeId !== null && $bookingTypeId !== (int) $booking->booking_type_id) {
                return "booking {$serialNumber} is saved with booking type {$booking->booking_type_id}, the row says {$bookingTypeId}";
            }

            $bookingTypeId = (int) $booking->booking_type_id;
        }

        $createdAt = $this->timeOf($bookingData, 'created_at', $serialNumber);
        $updatedAt = $this->timeOf($bookingData, 'updated_at', $serialNumber) ?? $createdAt ?? now();
        $createdAt ??= $updatedAt;

        $recordDepartmentId = is_numeric($bookingData['department_id'] ?? null)
            ? DepartmentEnum::tryFrom((int) $bookingData['department_id'])?->value
            : null;

        $this->knownDepartmentIds ??= array_fill_keys(Department::query()->pluck('id')->map(fn ($id): int => (int) $id)->all(), true);

        if ($recordDepartmentId !== null && !isset($this->knownDepartmentIds[$recordDepartmentId])) {
            $recordDepartmentId = null;
        }

        [$values, $valuesSkipped] = $this->mapValues($bookingData['booking_values'] ?? null, $bookingTypeId, $serialNumber, $formFields, $optionFields, $recordDepartmentId);

        $departmentId = $this->departmentOfValues($values, $optionFields, $serialNumber, $recordDepartmentId);

        $unitId = $booking ? (int) $booking->unit_id : $this->unitIdOfNewBooking($bookingTypeId, $values, $formFields);

        if (!$unitId) {
            return "no unit found for booking type {$bookingTypeId}";
        }

        $comments = [];

        foreach ($this->listOf($bookingData['comments'] ?? null) as $comment) {
            $personalId = UserService::normalizePersonalId($comment['personal_id'] ?? null);

            if ($personalId === null || !is_string($comment['comment'] ?? null) || trim($comment['comment']) === '') {
                Log::warning("ImportBookingService: booking {$serialNumber}: a comment without text or with an invalid personal_id was skipped.");
                continue;
            }

            $comments[] = ['personal_id' => $personalId, 'comment' => $comment['comment']];
        }

        return [
            'booking' => $booking,
            'serial_number' => $serialNumber,
            'booking_type_id' => $bookingTypeId,
            'owner_personal_id' => $ownerPersonalId,
            'unit_id' => $unitId,
            'department_id' => $departmentId,
            'status_id' => (int) $bookingData['status_id'],
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'values' => $values,
            'values_skipped' => $valuesSkipped,
            'comments' => $comments,
            'files' => $this->attachmentNames($bookingData['files'] ?? null, $serialNumber),
            'images' => $this->attachmentNames($bookingData['images'] ?? null, $serialNumber),
            'barber' => $this->barberDateAndTime($values, $formFields),
        ];
    }

    private function attachmentNames(mixed $list, int $serialNumber): array
    {
        $names = [];

        foreach ($this->listOf($list) as $entry) {
            $name = is_array($entry) ? ($entry['path'] ?? null) : null;

            if (!AttachmentService::isValidName($name)) {
                Log::warning("ImportBookingService: booking {$serialNumber}: a file or image without a valid name was skipped.");
                continue;
            }

            if (AttachmentService::servedExtension($name) !== null) {
                $base = pathinfo($name, PATHINFO_FILENAME);
                if (AttachmentService::isValidName($base)) {
                    $name = $base;
                }
            }

            $names[] = $name;
        }

        return array_values(array_unique($names));
    }

    private function departmentOfValues(array $values, array $optionFields, int $serialNumber, ?int $recordDepartmentId): ?int
    {
        foreach ($values as $value) {
            $optionDepartmentId = $value['option_field_id'] === null ? null : ($optionFields[$value['option_field_id']]->department_id ?? null);

            if ($optionDepartmentId === null) {
                continue;
            }

            if ($recordDepartmentId !== null && $recordDepartmentId !== (int) $optionDepartmentId) {
                Log::warning("ImportBookingService: booking {$serialNumber}: department_id {$recordDepartmentId} differs from the chosen option's department {$optionDepartmentId}; the option's is kept.");
            }

            return (int) $optionDepartmentId;
        }

        return $recordDepartmentId;
    }

    private function mapValues(mixed $nodes, int $bookingTypeId, int $serialNumber, array $formFields, array $optionFields, ?int $departmentId = null): array
    {
        $nodes = $this->listOf($nodes);
        $categoryFieldIds = [];

        foreach ($nodes as $node) {
            if (!empty($node['form_field_id'])) {
                $categoryFieldIds[(int) $node['form_field_id']] = true;
            }
        }

        $rows = [];
        $officers = [];
        $skipped = 0;

        $skip = function (string $reason) use (&$skipped, $serialNumber): void {
            $skipped++;
            Log::warning("ImportBookingService: booking {$serialNumber}: value skipped: {$reason}.");
        };

        foreach ($nodes as $node) {
            $fieldId = (int) ($node['field_id'] ?? 0);

            $isCustom = is_string($node['field_name'] ?? null) && isset($this->customFieldIds[$node['field_name']]);

            if ($isCustom) {
                $fieldId = $this->customFieldIds[$node['field_name']];
            }

            $formField = $formFields[$fieldId] ?? null;

            if ($formField === null || (int) $formField->booking_type_id !== $bookingTypeId) {
                $skip("form field {$fieldId} is not a field of booking type {$bookingTypeId}");
                continue;
            }

            if (FieldTypeEnum::isUploadFieldTypeId((int) $formField->field_type_id)) {
                $skip("form field {$fieldId} is an upload field");
                continue;
            }

            $options = $this->listOf($node['option_fields'] ?? null);

            if ($options !== []) {
                $parentOptionIds = [];

                foreach ($options as $option) {
                    if (!empty($option['parent_option_id'])) {
                        $parentOptionIds[(int) $option['parent_option_id']] = true;
                    }
                }

                foreach ($options as $option) {
                    $optionId = (int) ($option['option_id'] ?? 0);

                    if ($isCustom && is_string($option['display_name'] ?? null)) {
                        $optionId = $this->customOptionIds[$fieldId . '|' . trim($option['display_name'])] ?? 0;
                    }

                    if (isset($parentOptionIds[$optionId])) {
                        continue;
                    }

                    $optionId = $this->appOptionIds[AppOptionService::key($this->optionOf($node, $option))] ?? $optionId;

                    if (!isset($optionFields[$optionId]) && $departmentId !== null && isset($this->handlerOptionIds["{$fieldId}|{$departmentId}"])) {
                        $optionId = $this->handlerOptionIds["{$fieldId}|{$departmentId}"];
                    }

                    $optionField = $optionFields[$optionId] ?? null;
                    $optionFormField = $optionField ? ($formFields[(int) $optionField->form_field_id] ?? null) : null;

                    if ($optionFormField === null || (int) $optionFormField->booking_type_id !== $bookingTypeId) {
                        $skip("option {$optionId} is not an option of booking type {$bookingTypeId}");
                        continue;
                    }

                    $key = "{$optionFormField->id}|{$optionId}";
                    $value = $option['value'] ?? null;

                    if ($formField->isMobileOwned()) {
                        $officers[$key][] = $this->chosenOfficers($option, $optionField);
                        $value = implode(', ', array_unique(array_filter($officers[$key]))) ?: null;
                    }

                    $rows[$key] = [
                        'form_field_id' => (int) $optionFormField->id,
                        'option_field_id' => $optionId,
                        'value' => $this->encodeValue($value),
                    ];
                }

                continue;
            }

            if (($node['value'] ?? null) !== null) {
                $rows["{$fieldId}|"] = ['form_field_id' => $fieldId, 'option_field_id' => null, 'value' => $this->encodeValue($node['value'])];
                continue;
            }

            if (!isset($categoryFieldIds[$fieldId])) {
                $rows["{$fieldId}|"] = ['form_field_id' => $fieldId, 'option_field_id' => null, 'value' => null];
            }
        }

        return [array_values($rows), $skipped];
    }

    private function chosenOfficers(array $option, OptionField $optionField): ?string
    {
        $officers = is_string($option['display_name'] ?? null) ? trim($option['display_name']) : '';

        return $officers === '' || $officers === trim((string) $optionField->name) ? null : $officers;
    }

    private function encodeValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode(is_scalar($value) ? (string) $value : $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function loadFormFields(array $bookingsChunk): array
    {
        $formFieldIds = [];
        $optionFieldIds = [];
        $appOptions = [];
        $customNames = [];
        $sentAt = null;

        foreach ($bookingsChunk as $bookingData) {
            if (!is_array($bookingData)) {
                continue;
            }

            $sentAt = max($sentAt, JsonTimestamp::parse($bookingData['updated_at'] ?? null));

            foreach ($this->listOf($bookingData['booking_values'] ?? null) as $node) {
                $formFieldIds[] = (int) ($node['field_id'] ?? 0);

                if (is_string($node['field_name'] ?? null) && str_starts_with($node['field_name'], FormField::CUSTOM_PREFIX)) {
                    $customNames[$node['field_name']] = true;
                }

                foreach ($this->listOf($node['option_fields'] ?? null) as $option) {
                    $optionFieldIds[] = (int) ($option['option_id'] ?? 0);
                    $appOptions[] = $this->optionOf($node, $option);
                }
            }
        }

        $this->customFieldIds = [];
        $this->customOptionIds = [];

        $optionFields = OptionField::whereIn('id', array_values(array_unique(array_filter($optionFieldIds))))->get(['id', 'name', 'form_field_id', 'department_id', 'updated_at'])->keyBy('id');

        $this->handlerOptionIds = [];

        foreach (OptionField::whereNotNull('department_id')->get(['id', 'name', 'form_field_id', 'department_id']) as $handlerOption) {
            $this->handlerOptionIds[$handlerOption->form_field_id . '|' . $handlerOption->department_id] = (int) $handlerOption->id;
            $optionFields->put($handlerOption->id, $handlerOption);
        }
        $formFieldIds = array_merge($formFieldIds, $optionFields->pluck('form_field_id')->all());

        $formFields = FormField::whereIn('id', array_values(array_unique(array_filter($formFieldIds))))
            ->get(['id', 'unit_id', 'booking_type_id', 'field_type_id', 'form_field_id', 'field_name'])
            ->keyBy('id');

        $this->appOptionIds = $this->appOptionService->savedIds($appOptions, $formFields, $optionFields, $sentAt);

        if ($customNames !== []) {
            $custom = FormField::whereIn('field_name', array_keys($customNames))->get(['id', 'unit_id', 'booking_type_id', 'field_type_id', 'form_field_id', 'field_name']);

            foreach ($custom as $field) {
                $this->customFieldIds[$field->field_name] = (int) $field->id;
                $formFields->put($field->id, $field);
            }

            foreach (OptionField::whereIn('form_field_id', $custom->modelKeys())->where('is_active', true)->get(['id', 'form_field_id', 'name']) as $option) {
                $this->customOptionIds[$option->form_field_id . '|' . $option->name] = (int) $option->id;
                $optionFields->put($option->id, $option);
            }
        }

        return [$formFields->all(), $optionFields->all()];
    }

    private function optionOf(array $node, array $option): array
    {
        return ['form_field_id' => (int) ($option['form_field_id'] ?? 0) ?: (int) ($node['field_id'] ?? 0)] + $option;
    }

    private function unitIdOfNewBooking(int $bookingTypeId, array $values, array $formFields): ?int
    {
        foreach ($values as $value) {
            $unitId = $formFields[$value['form_field_id']]->unit_id ?? null;

            if ($unitId) {
                return (int) $unitId;
            }
        }

        if (!array_key_exists($bookingTypeId, $this->unitIdByBookingType)) {
            $this->unitIdByBookingType[$bookingTypeId] = UnitHasBookingType::where('booking_type_id', $bookingTypeId)->value('unit_id')
                ?? UnitEnum::H->getUnitId();
        }

        return $this->unitIdByBookingType[$bookingTypeId];
    }

    private function saveRow(array $row, array $userIds): array
    {
        try {
            return DB::transaction(fn () => $this->saveBooking($row, $this->lockedBooking($row['booking']), $userIds));
        } catch (UniqueConstraintViolationException $e) {
            $booking = Booking::where('serial_number', $row['serial_number'])->first();

            if ($booking === null) {
                throw $e;
            }

            return DB::transaction(fn () => $this->saveBooking($row, $this->lockedBooking($booking), $userIds));
        }
    }

    private function lockedBooking(?Booking $booking): ?Booking
    {
        return $booking === null ? null : (Booking::query()->whereKey($booking->id)->lockForUpdate()->first() ?? $booking);
    }

    private function saveBooking(array $row, ?Booking $booking, array $userIds): array
    {
        $isNew = $booking === null;
        $statusChanged = false;

        if ($isNew) {
            $booking = new Booking();
            $booking->forceFill([
                'serial_number' => $row['serial_number'],
                'unit_id' => $row['unit_id'],
                'booking_type_id' => $row['booking_type_id'],
                'department_id' => $row['department_id'],
                'user_id' => $userIds[$row['owner_personal_id']],
                'status_id' => $row['status_id'],
                'ext_status_id' => $row['status_id'],
                'status_source' => 'external',
                'status_changed_at' => $row['updated_at'],
                'is_exported' => true,
                'is_status_exported' => true,
                'is_updated_value' => false,
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
            ])->save();
        } else {
            $statusChanged = $this->updateStatus($booking, $row['status_id'], $row['updated_at']);

            if ($booking->department_id === null && $row['department_id'] !== null) {
                $this->saveWithoutTouchingTimestamps($booking, ['department_id' => $row['department_id']]);
            }
        }

        $this->fillOwnerDepartment($booking, $row['department_id']);

        $valuesWritten = $this->saveValues($booking, $row['values'], $isNew, $row['updated_at']);

        if (!$isNew && $valuesWritten > 0) {
            $this->saveWithoutTouchingTimestamps($booking, ['version' => (int) $booking->version + 1]);
        }

        $commentsAdded = $this->saveComments($booking, $row['comments'], $userIds, $isNew, $row['updated_at']);

        $attachmentsAdded = $this->attachmentService->register($booking, $row['files'], $row['images']);

        if ((int) $booking->booking_type_id === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId()) {
            $this->saveBarberSlot($booking, $row['barber']);
        }

        $outcome = $isNew ? 'created' : (($statusChanged || $valuesWritten > 0 || $commentsAdded > 0 || $attachmentsAdded > 0) ? 'updated' : 'unchanged');

        return ['outcome' => $outcome, 'comments_added' => $commentsAdded, 'attachments_added' => $attachmentsAdded];
    }

    private function fillOwnerDepartment(Booking $booking, ?int $departmentId): void
    {
        if ($departmentId === null) {
            return;
        }

        $owner = User::query()->whereKey($booking->user_id)->whereNull('department_id')->where('is_deleted', false)->lockForUpdate()->first();

        if ($owner === null) {
            return;
        }

        if (DepartmentRules::heldRolesRequiringDepartment($owner) !== []) {
            return;
        }

        $department = Department::query()
            ->whereKey($departmentId)
            ->where('unit_id', $owner->unit_id)
            ->where('is_active', true)
            ->where('is_deleted', false)
            ->first();

        if ($department === null) {
            Log::warning("ImportBookingService: booking {$booking->serial_number}: department {$departmentId} is not an active department of its owner's unit; the owner stays without a department.");

            return;
        }

        $owner->forceFill(['department_id' => $department->id])->save();

        app(AuditService::class)->record([
            'actor_type' => 'system',
            'actor_id' => 'sync:import',
            'source' => 'automation',
            'action' => 'user.department.change',
            'entity_type' => 'user',
            'entity_id' => $owner->actorId(),
            'booking_serial' => $booking->serial_number,
            'unit_id' => $owner->unit_id,
            'before' => ['department_id' => null],
            'after' => ['department_id' => (int) $department->id],
            'reason' => 'נקבע לפי בחירת רמ"ד תו"ב בהזמנה שהגיעה מהאפליקציה',
        ]);
    }

    private function updateStatus(Booking $booking, int $statusId, Carbon $updatedAt): bool
    {
        $storedAt = $booking->statusSince();
        $asksToCancel = $statusId === StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL->value;
        $isAppointment = (int) $booking->booking_type_id === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId();

        $decisionWaiting = $booking->status_source !== 'external'
            && $booking->ext_status_id !== null
            && ($asksToCancel || (int) $booking->ext_status_id !== (int) $booking->status_id);

        $outcome = $decisionWaiting
            ? StatusConflictResolver::resolve((int) $booking->ext_status_id, (int) $booking->status_id, $statusId, $updatedAt->getTimestamp(), $storedAt->getTimestamp(), (string) $booking->status_source, $isAppointment)
            : StatusConflictResolver::APPLY;

        if ($outcome === StatusConflictResolver::KEEP) {
            app(RetiredBookingConflictService::class)->keepDecision($booking, $statusId, match (true) {
                $asksToCancel => RetiredBookingConflictService::CLOSED_HERE_REASON,
                $isAppointment => RetiredBookingConflictService::APPOINTMENT_CANCELED_REASON,
                default => RetiredBookingConflictService::DECIDED_HERE_REASON,
            });

            return false;
        }

        if ($outcome === StatusConflictResolver::CONFLICT && ($reason = app(RetiredBookingConflictService::class)->canceledWithItsOwner($booking)) !== null) {
            app(RetiredBookingConflictService::class)->keepDecision($booking, $statusId, $reason);

            return false;
        }

        switch ($outcome) {
            case StatusConflictResolver::CONFIRM:
                $this->saveWithoutTouchingTimestamps($booking, ['ext_status_id' => $statusId, 'status_source' => 'external', 'is_status_exported' => true]);
                $this->settleOpenConflict($booking, SyncConflict::CONFIRMED_BY_MOBILE, 'האפליקציה הציגה את הסטטוס שנקבע כאן', $statusId);

                return false;

            case StatusConflictResolver::CONFLICT:
                $this->openConflict($booking, $statusId, $updatedAt);

                return true;

            case StatusConflictResolver::APPLY:
                return $this->applyIncomingStatus($booking, $statusId, $updatedAt, $storedAt, $decisionWaiting);

            default:
                return false;
        }
    }

    private function applyIncomingStatus(Booking $booking, int $statusId, Carbon $updatedAt, Carbon $storedAt, bool $decisionWaiting): bool
    {
        $moves = (int) $booking->status_id !== $statusId;

        if (!$decisionWaiting && ($updatedAt->lt($storedAt) || (!$moves && $updatedAt->eq($storedAt)))) {
            return false;
        }

        if (!$moves) {
            $booking->forceFill(['updated_at' => $updatedAt, 'ext_status_id' => $statusId])->save();

            return true;
        }

        $internalStatusId = (int) $booking->status_id;

        $booking->forceFill([
            'status_id' => $statusId,
            'parked_status_id' => $booking->parkedStatusFor(StatusBookingEnum::from($statusId)),
            'updated_at' => $updatedAt,
            'ext_status_id' => $statusId,
            'status_source' => 'external',
            'status_changed_at' => $updatedAt,
            'is_status_exported' => true,
            'version' => (int) $booking->version + 1,
        ])->save();

        $booking->keepFurtherStation();

        if ($statusId === StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL->value) {
            $this->settleOpenConflict($booking, SyncConflict::SUPERSEDED_BY_MOBILE, 'המזמין ביקש לבטל את ההזמנה, והבקשה ממתינה לאישור מפקד התחום', $statusId);
        } elseif ($decisionWaiting) {
            $this->settleOpenConflict($booking, SyncConflict::SUPERSEDED_BY_MOBILE, 'הסטטוס שהגיע מהאפליקציה גובר על ההחלטה שנעשתה כאן', $statusId, $internalStatusId);
        }

        return true;
    }

    private function settleOpenConflict(Booking $booking, string $resolution, string $reason, int $statusId, ?int $overriddenStatusId = null): void
    {
        $conflict = SyncConflict::query()->where('booking_id', $booking->id)->where('state', SyncConflict::STATE_OPEN)->first();

        if ($conflict === null && $overriddenStatusId === null) {
            return;
        }

        $conflict?->update([
            'state' => SyncConflict::STATE_RESOLVED,
            'resolution' => $resolution,
            'resolved_by' => 'sync:import',
            'resolution_reason' => $reason,
            'resolved_at' => now(),
        ]);

        app(AuditService::class)->record([
            'actor_type' => 'system',
            'actor_id' => 'sync:import',
            'source' => 'automation',
            'action' => 'sync.conflict.auto_resolve',
            'entity_type' => 'booking',
            'entity_id' => $booking->serial_number,
            'booking_serial' => $booking->serial_number,
            'unit_id' => $booking->unit_id,
            'booking_type_id' => $booking->booking_type_id,
            'before' => ['internal_status_id' => $overriddenStatusId ?? (int) $conflict->internal_status_id],
            'after' => ['resolution' => $resolution, 'status_id' => $statusId],
            'reason' => $reason,
        ]);
    }

    private function openConflict(Booking $booking, int $externalStatusId, Carbon $changedAt): void
    {
        $conflict = SyncConflict::query()->firstOrCreate(
            ['booking_id' => $booking->id, 'state' => SyncConflict::STATE_OPEN],
            [
                'base_status_id' => $booking->ext_status_id,
                'internal_status_id' => $booking->status_id,
                'external_status_id' => $externalStatusId,
                'external_changed_at' => $changedAt,
            ]
        );

        if (!$conflict->wasRecentlyCreated) {
            $conflict->update(['external_status_id' => $externalStatusId, 'external_changed_at' => $changedAt]);
        }

        $before = ['internal_status_id' => (int) $booking->status_id];
        $this->saveWithoutTouchingTimestamps($booking, ['ext_status_id' => $externalStatusId]);

        app(AuditService::class)->record([
            'actor_type' => 'system',
            'actor_id' => 'sync:import',
            'source' => 'automation',
            'action' => 'sync.conflict.detected',
            'entity_type' => 'booking',
            'entity_id' => $booking->serial_number,
            'booking_serial' => $booking->serial_number,
            'unit_id' => $booking->unit_id,
            'booking_type_id' => $booking->booking_type_id,
            'before' => $before,
            'after' => ['external_status_id' => $externalStatusId],
            'result' => 'failed',
        ]);
    }

    private function saveWithoutTouchingTimestamps(Booking $booking, array $attributes): void
    {
        $booking->timestamps = false;
        $booking->forceFill($attributes)->save();
        $booking->timestamps = true;
    }

    private function saveValues(Booking $booking, array $values, bool $isNew, Carbon $at): int
    {
        if ($values === []) {
            return 0;
        }

        $saved = [];

        if (!$isNew) {
            foreach (DB::table('booking_values')->where('booking_id', $booking->id)->get(['id', 'form_field_id', 'option_field_id', 'value']) as $value) {
                $saved["{$value->form_field_id}|{$value->option_field_id}"] = $value;
            }
        }

        $corrected = [];

        if (!$isNew && $booking->is_updated_value) {
            $corrected = FormField::query()
                ->where('editable', true)
                ->whereIn('id', array_values(array_unique(array_column($values, 'form_field_id'))))
                ->pluck('id')
                ->flip()
                ->all();
        }

        $timestamp = $at->format('Y-m-d H:i:s');
        $inserts = [];
        $written = 0;

        foreach ($values as $value) {
            $key = "{$value['form_field_id']}|{$value['option_field_id']}";
            $current = $saved[$key] ?? null;

            if ($current === null) {
                $inserts[] = $value + ['booking_id' => $booking->id, 'created_at' => $timestamp, 'updated_at' => $timestamp];
                continue;
            }

            if (isset($corrected[(int) $value['form_field_id']])) {
                continue;
            }

            if (json_decode((string) $current->value, true) !== json_decode((string) $value['value'], true)) {
                DB::table('booking_values')->where('id', $current->id)->update(['value' => $value['value'], 'updated_at' => $timestamp]);
                $written++;
            }
        }

        if ($inserts !== []) {
            BookingValue::insert($inserts);
        }

        return $written + count($inserts);
    }

    private function saveComments(Booking $booking, array $comments, array $userIds, bool $isNew, Carbon $at): int
    {
        if ($comments === []) {
            return 0;
        }

        $saved = [];

        if (!$isNew) {
            foreach (Comment::where('booking_id', $booking->id)->get(['user_id', 'comment']) as $comment) {
                $key = $comment->user_id . '|' . $comment->comment;
                $saved[$key] = ($saved[$key] ?? 0) + 1;
            }
        }

        $timestamp = $at->format('Y-m-d H:i:s');
        $inserts = [];

        foreach ($comments as $comment) {
            $userId = $userIds[$comment['personal_id']];
            $key = $userId . '|' . $comment['comment'];

            if (($saved[$key] ?? 0) > 0) {
                $saved[$key]--;
                continue;
            }

            $inserts[] = [
                'booking_id' => $booking->id,
                'user_id' => $userId,
                'comment' => $comment['comment'],
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        if ($inserts !== []) {
            Comment::insert($inserts);
        }

        return count($inserts);
    }

    private function barberDateAndTime(array $values, array $formFields): array
    {
        $dateAndTime = ['date' => null, 'time' => null];

        foreach ($values as $value) {
            if ($value['option_field_id'] !== null || $value['value'] === null) {
                continue;
            }

            $fieldTypeId = (int) ($formFields[$value['form_field_id']]->field_type_id ?? 0);
            $decoded = json_decode($value['value'], true);

            if ($fieldTypeId === FieldTypeEnum::DATE->value) {
                $dateAndTime['date'] = $decoded;
            } elseif ($fieldTypeId === FieldTypeEnum::TIME->value) {
                $dateAndTime['time'] = $decoded;
            }
        }

        return $dateAndTime;
    }

    private function saveBarberSlot(Booking $booking, array $dateAndTime): void
    {
        $freed = StatusBookingEnum::from((int) $booking->status_id)->freesBarberSlot();

        $changes = ['is_deleted' => $freed];
        $date = is_string($dateAndTime['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateAndTime['date']) === 1 ? $dateAndTime['date'] : null;
        $start = is_string($dateAndTime['time']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $dateAndTime['time']) === 1 ? $dateAndTime['time'] : null;

        if ($date !== null) {
            $changes['date'] = $date;
        }

        if ($start !== null) {
            $this->barberSlotMinutes ??= $this->barberHaircutTime() + $this->barberCleanTime();

            $changes['start_time'] = $start;
            $changes['end_time'] = Carbon::createFromFormat('H:i', $start)->addMinutes($this->barberSlotMinutes)->format('H:i');
        }

        $slot = BarberBooking::where('booking_id', $booking->id)->first();

        if ($slot !== null) {
            $slot->update($changes);

            return;
        }

        if ($date === null || $start === null) {
            Log::warning("ImportBookingService: barber booking {$booking->serial_number} has no valid date and time, so it has no slot.");

            return;
        }

        BarberBooking::create($changes + ['booking_id' => $booking->id, 'user_id' => $booking->user_id]);
    }

    private function listOf(mixed $value): array
    {
        if (!is_array($value) || $value === []) {
            return [];
        }

        return array_values(array_filter(array_is_list($value) ? $value : [$value], 'is_array'));
    }

    private function timeOf(array $bookingData, string $key, int $serialNumber): ?Carbon
    {
        $value = $bookingData[$key] ?? null;
        $time = JsonTimestamp::parse($value);

        if ($time === null && $value !== null && $value !== '') {
            Log::warning("ImportBookingService: booking {$serialNumber}: {$key} " . json_encode($value) . ' is neither unix seconds nor "Y-m-d H:i:s" - read as missing.');
        }

        return $time;
    }
}
