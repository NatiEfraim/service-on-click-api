<?php

namespace App\Services;

use App\Domain\Workflow\Workflow;
use App\Enums\StatusBookingEnum;
use App\Enums\SupplierDetailEnum;
use App\Exceptions\DomainError;
use App\Models\Booking;
use App\Models\BookingSupplierDetail;
use App\Models\RequiredSupplierDetail;
use App\Models\Unit;
use App\Models\User;
use App\Support\AccessScope;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierDetailService
{
    private const CHUNK = 1000;

    public function __construct(private readonly AuditService $audit)
    {
    }

    public static function isApprovedOrCompleted(StatusBookingEnum $status): bool
    {
        return in_array($status, [StatusBookingEnum::APPROVED, StatusBookingEnum::COMPLETED], true);
    }

    public static function goWithMove(Booking $booking, StatusBookingEnum $target): bool
    {
        return self::isApprovedOrCompleted($target) && $booking->statusEnum() !== StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL;
    }

    public static function waitingText(array $missing): string
    {
        return 'לפני הסיום מפקד התחום צריך למלא: ' . implode(', ', array_map(fn (SupplierDetailEnum $detail): string => $detail->label(), $missing));
    }

    public function mayFill(AccessScope $scope, Booking $booking): bool
    {
        $bookingTypeId = (int) $booking->booking_type_id;

        if (SupplierDetailEnum::ofBookingType($bookingTypeId) === []) {
            return false;
        }

        $flags = Workflow::roleFlags($scope->actingPermissionsFor($booking), $bookingTypeId);

        return $flags['isApprover'] || $flags['isAdmin'];
    }

    public function forManager(AccessScope $scope, Booking $booking): ?array
    {
        $details = SupplierDetailEnum::ofBookingType((int) $booking->booking_type_id);

        if ($details === []) {
            return null;
        }

        $saved = $booking->supplierDetails;
        $required = $this->requiredOf((int) $booking->unit_id, (int) $booking->booking_type_id);

        return [
            'can_edit' => self::isApprovedOrCompleted($booking->statusEnum()) && $this->mayFill($scope, $booking),
            'fields' => array_map(fn (SupplierDetailEnum $detail): array => [
                'name' => $detail->value,
                'label' => $detail->label(),
                'kind' => $detail->kind(),
                'max_length' => $detail->maxLength(),
                'is_required' => in_array($detail, $required, true),
                'value' => $saved?->valueOf($detail),
            ], $details),
            'updated_by' => $saved?->user?->full_name,
            'updated_at' => $saved?->updated_at?->toIso8601String(),
        ];
    }

    public function forRequester(Booking $booking): ?array
    {
        $details = SupplierDetailEnum::ofBookingType((int) $booking->booking_type_id);

        if ($details === [] || !self::isApprovedOrCompleted($booking->stationStatus())) {
            return null;
        }

        $filled = array_filter($details, fn (SupplierDetailEnum $detail): bool => $booking->supplierDetails?->valueOf($detail) !== null);

        return array_values(array_map(fn (SupplierDetailEnum $detail): array => [
            'name' => $detail->value,
            'label' => $detail->label(),
            'kind' => $detail->kind(),
            'value' => $booking->supplierDetails->valueOf($detail),
        ], $filled));
    }

    public function missingToClose(Collection $bookings): array
    {
        $required = RequiredSupplierDetail::query()
            ->get()
            ->groupBy(fn (RequiredSupplierDetail $row): string => "{$row->unit_id}:{$row->booking_type_id}");

        $approved = $bookings->filter(fn (Booking $booking): bool => $booking->statusEnum() === StatusBookingEnum::APPROVED
            && $required->has("{$booking->unit_id}:{$booking->booking_type_id}"));

        $saved = [];

        foreach (array_chunk($approved->modelKeys(), self::CHUNK) as $chunk) {
            foreach (BookingSupplierDetail::query()->whereIn('booking_id', $chunk)->get() as $row) {
                $saved[(int) $row->booking_id] = $row;
            }
        }

        $missing = [];

        foreach ($approved as $booking) {
            $names = $required->get("{$booking->unit_id}:{$booking->booking_type_id}")->pluck('name')->all();
            $empty = $this->emptyOf($this->requiredAmong((int) $booking->booking_type_id, $names), $saved[$booking->id] ?? null, []);

            if ($empty !== []) {
                $missing[$booking->id] = $empty;
            }
        }

        return $missing;
    }

    public function assertMove(AccessScope $scope, Booking $booking, StatusBookingEnum $target, array $typed): void
    {
        $mayFill = $this->mayFill($scope, $booking);

        if ($typed !== [] && (!$mayFill || !self::goWithMove($booking, $target))) {
            throw new DomainError('את הפרטים הנוספים ממלא מפקד התחום, באישור הסופי ואחריו', 403);
        }

        $errors = $this->errorsOf($booking, $typed);

        if ($target === StatusBookingEnum::COMPLETED) {
            $missing = $this->emptyOf($this->requiredOf((int) $booking->unit_id, (int) $booking->booking_type_id), $booking->supplierDetails, $typed);

            if ($missing !== [] && !$mayFill) {
                throw new DomainError(self::waitingText($missing), 422);
            }

            foreach ($missing as $detail) {
                $errors["supplier_details.{$detail->value}"][] = "יש למלא {$detail->label()} לפני סיום הקריאה";
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public function write(Booking $booking, array $typed, User $user): ?array
    {
        if ($typed === []) {
            return null;
        }

        $row = BookingSupplierDetail::query()->firstOrNew(['booking_id' => $booking->id]);
        $before = [];
        $after = [];

        foreach (SupplierDetailEnum::ofBookingType((int) $booking->booking_type_id) as $detail) {
            if (!array_key_exists($detail->value, $typed)) {
                continue;
            }

            $value = $this->cleaned($detail, $typed[$detail->value]);

            if ($value === $row->valueOf($detail)) {
                continue;
            }

            $before[$detail->label()] = $row->valueOf($detail);
            $after[$detail->label()] = $value;
            $row->setAttribute($detail->value, $value);
        }

        if ($after === []) {
            return null;
        }

        $row->fill(['user_id' => $user->id])->save();
        $booking->setRelation('supplierDetails', $row);

        return ['before' => $before, 'after' => $after];
    }

    public function save(AccessScope $scope, int $serial, array $typed): array
    {
        $this->assertMayEdit($scope, Booking::query()->where('serial_number', $serial)->first(), $serial, audit: true);

        return DB::transaction(function () use ($scope, $serial, $typed): array {
            $booking = Booking::query()->where('serial_number', $serial)->lockForUpdate()->first();

            $this->assertMayEdit($scope, $booking, $serial, audit: false);

            $errors = $this->errorsOf($booking, $typed);

            if ($booking->statusEnum() === StatusBookingEnum::COMPLETED) {
                foreach ($this->emptiedAfterClosing($booking, $typed) as $detail) {
                    $errors["supplier_details.{$detail->value}"][] = "{$detail->label()} הוא שדה חובה, ואי אפשר למחוק אותו אחרי שהקריאה נסגרה";
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $changes = $this->write($booking, $typed, $scope->user) ?? throw new DomainError('לא בוצע שינוי', 422);

            $this->audit->record([
                'action' => 'booking.values.update',
                'entity_type' => 'booking',
                'entity_id' => $serial,
                'booking_serial' => $serial,
                'unit_id' => $booking->unit_id,
                'booking_type_id' => $booking->booking_type_id,
                ...$changes,
            ], $scope->user);

            return ['changed' => array_keys($changes['after']), 'message' => 'הפרטים נשמרו'];
        });
    }

    public function settings(int $unitId, int $bookingTypeId): array
    {
        $required = $this->requiredOf($unitId, $bookingTypeId);

        return array_map(fn (SupplierDetailEnum $detail): array => [
            'name' => $detail->value,
            'label' => $detail->label(),
            'can_be_required' => $detail->canBeRequired(),
            'is_required' => in_array($detail, $required, true),
        ], SupplierDetailEnum::ofBookingType($bookingTypeId));
    }

    public function maySetRequired(AccessScope $scope, int $unitId, int $bookingTypeId): bool
    {
        return SupplierDetailEnum::ofBookingType($bookingTypeId) !== []
            && ($scope->isSuperAdmin() || ($unitId === (int) $scope->user->unit_id && in_array($bookingTypeId, $scope->adminOfBookingTypeIds(), true)));
    }

    public function setRequired(AccessScope $scope, int $unitId, int $bookingTypeId, string $name, bool $isRequired): array
    {
        $detail = SupplierDetailEnum::tryFrom($name);

        if ($detail === null || !in_array($detail, SupplierDetailEnum::ofBookingType($bookingTypeId), true) || !Unit::query()->whereKey($unitId)->exists()) {
            throw new DomainError('הפרט הזה אינו קיים בתחום', 422);
        }

        if (!$this->maySetRequired($scope, $unitId, $bookingTypeId)) {
            $this->audit->denied('config.supplier_details.required', 'booking_type', $bookingTypeId, 'no_permission', $scope->user, ['unit_id' => $unitId, 'booking_type_id' => $bookingTypeId]);

            throw new DomainError('מפקד המחנה של התחום קובע אילו פרטים הם חובה', 403);
        }

        if (!$detail->canBeRequired()) {
            throw new DomainError("{$detail->label()} הוא תמיד רשות", 422);
        }

        DB::transaction(function () use ($scope, $unitId, $bookingTypeId, $detail, $isRequired): void {
            $row = ['unit_id' => $unitId, 'booking_type_id' => $bookingTypeId, 'name' => $detail->value];

            $changed = $isRequired
                ? RequiredSupplierDetail::query()->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()])
                : RequiredSupplierDetail::query()->where($row)->delete();

            if ($changed === 0) {
                return;
            }

            $this->audit->record([
                'action' => 'config.supplier_details.required',
                'entity_type' => 'booking_type',
                'entity_id' => $bookingTypeId,
                'unit_id' => $unitId,
                'booking_type_id' => $bookingTypeId,
                'before' => [$detail->label() => !$isRequired],
                'after' => [$detail->label() => $isRequired],
            ], $scope->user);
        });

        return $this->settings($unitId, $bookingTypeId);
    }

    private function assertMayEdit(AccessScope $scope, ?Booking $booking, int $serial, bool $audit): void
    {
        if ($booking === null || !$scope->canSee($booking)) {
            throw new DomainError('הקריאה לא ניתנת לביצוע.', 404);
        }

        if (!$this->mayFill($scope, $booking)) {
            $audit && $this->audit->denied('booking.values.update', 'booking', $serial, 'no_permission', $scope->user, [
                'booking_serial' => $serial,
                'unit_id' => $booking->unit_id,
                'booking_type_id' => $booking->booking_type_id,
            ]);

            throw new DomainError('את הפרטים הנוספים ממלא מפקד התחום', 403);
        }

        if (!self::isApprovedOrCompleted($booking->statusEnum())) {
            throw new DomainError('אפשר למלא את הפרטים הנוספים מהאישור הסופי ואילך', 422);
        }
    }

    private function errorsOf(Booking $booking, array $typed): array
    {
        $details = SupplierDetailEnum::ofBookingType((int) $booking->booking_type_id);
        $errors = [];

        foreach ($typed as $name => $value) {
            $detail = SupplierDetailEnum::tryFrom((string) $name);

            if ($detail === null || !in_array($detail, $details, true)) {
                throw new DomainError('אחד או יותר מהפרטים שנשלחו אינו שייך לתחום', 422);
            }

            $error = $this->textOf($value) === '' ? null : $detail->errorFor($this->textOf($value));

            if ($error !== null) {
                $errors["supplier_details.{$name}"][] = $error;
            }
        }

        return $errors;
    }

    private function emptiedAfterClosing(Booking $booking, array $typed): array
    {
        return array_filter(
            $this->requiredOf((int) $booking->unit_id, (int) $booking->booking_type_id),
            fn (SupplierDetailEnum $detail): bool => array_key_exists($detail->value, $typed)
                && $this->cleaned($detail, $typed[$detail->value]) === null
                && $booking->supplierDetails?->valueOf($detail) !== null,
        );
    }

    private function emptyOf(array $details, ?BookingSupplierDetail $saved, array $typed): array
    {
        return array_values(array_filter($details, fn (SupplierDetailEnum $detail): bool => (array_key_exists($detail->value, $typed)
            ? $this->cleaned($detail, $typed[$detail->value])
            : $saved?->valueOf($detail)) === null));
    }

    private function requiredOf(int $unitId, int $bookingTypeId): array
    {
        if (SupplierDetailEnum::ofBookingType($bookingTypeId) === []) {
            return [];
        }

        return $this->requiredAmong($bookingTypeId, RequiredSupplierDetail::query()->where('unit_id', $unitId)->where('booking_type_id', $bookingTypeId)->pluck('name')->all());
    }

    private function requiredAmong(int $bookingTypeId, array $names): array
    {
        return array_values(array_filter(
            SupplierDetailEnum::ofBookingType($bookingTypeId),
            fn (SupplierDetailEnum $detail): bool => $detail->canBeRequired() && in_array($detail->value, $names, true),
        ));
    }

    private function cleaned(SupplierDetailEnum $detail, mixed $value): ?string
    {
        $text = $this->textOf($value);

        return $text === '' ? null : ($detail->clean($text) ?: null);
    }

    private function textOf(mixed $value): string
    {
        return is_scalar($value) ? trim((string) preg_replace(['/\s+/u', '/\p{C}+/u'], [' ', ''], (string) $value)) : '';
    }
}
