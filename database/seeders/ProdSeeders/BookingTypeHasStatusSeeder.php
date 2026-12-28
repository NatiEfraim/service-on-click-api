<?php

namespace Database\Seeders\ProdSeeders;

use App\Domain\Workflow\Routes\RouteRegistry;
use App\Enums\BookingTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasStatus;
use Illuminate\Database\Seeder;

class BookingTypeHasStatusSeeder extends Seeder
{
    private array $commonStatusIds = [
        StatusBookingEnum::RECEIVED->value,
        StatusBookingEnum::VICE_APPROVER_APPROVED->value,
        StatusBookingEnum::VICE_APPROVER_REJECTED->value,
        StatusBookingEnum::APPROVED->value,
        StatusBookingEnum::REJECTED->value,
        StatusBookingEnum::COMPLETED->value,
        StatusBookingEnum::CANCELED_BY_USER->value,
        StatusBookingEnum::CANCELED_BY_APPROVER->value,
    ];

    private array $barberStatusIds = [
        StatusBookingEnum::RECEIVED->value,
        StatusBookingEnum::CANCELED_BY_USER->value,
        StatusBookingEnum::CANCELED_BY_APPROVER->value,
        StatusBookingEnum::APPROVED_BY_BARBER->value,
        StatusBookingEnum::CANCELED_BY_BARBER->value,
        StatusBookingEnum::CANCELED_BY_CHANGING_TIME->value,
    ];

    public function run(): void
    {
        $bookingTypes = BookingType::query()->get(['id']);

        foreach ($bookingTypes as $bookingType) {
            $statusIds = array_values(array_unique($this->statusIdsByBookingType((int) $bookingType->id)));

            foreach ($statusIds as $statusId) {
                BookingTypeHasStatus::query()->updateOrCreate([
                    'booking_type_id' => $bookingType->id,
                    'status_id' => $statusId,
                ]);
            }

            BookingTypeHasStatus::query()
                ->where('booking_type_id', $bookingType->id)
                ->whereNotIn('status_id', $statusIds)
                ->delete();
        }
    }

    private function statusIdsByBookingType(int $bookingTypeId): array
    {
        if (($route = RouteRegistry::byBookingTypeId()[$bookingTypeId] ?? null) !== null) {
            return $route->statusIds();
        }

        if ($bookingTypeId === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId()) {
            return $this->barberStatusIds;
        }

        return [
            ...$this->commonStatusIds,
            ...$this->extraStatusIdsByBookingType($bookingTypeId),
        ];
    }

    private function extraStatusIdsByBookingType(int $bookingTypeId): array
    {
        $extra = [];

        if ($bookingTypeId === BookingTypeEnum::TRANSPORTATION_BOOKING->getBookingTypeId()) {
            $extra = [
                StatusBookingEnum::PENDING_FILE->value,
                StatusBookingEnum::PENDING_PROCESSING->value,
                StatusBookingEnum::PENDING_APPROVED->value,
            ];
        }

        if (in_array($bookingTypeId, BookingTypeEnum::controlOfficerBookingTypeIds(), true)) {
            $extra = [
                ...$extra,
                StatusBookingEnum::CONTROL_OFFICER_APPROVED->value,
                StatusBookingEnum::CONTROL_OFFICER_REJECTED->value,
            ];
        }

        if (in_array($bookingTypeId, BookingTypeEnum::waitingForExternalPartyBookingTypeIds(), true)) {
            $extra[] = StatusBookingEnum::WAITING_FOR_EXTERNAL_PARTY->value;
        }

        if (in_array($bookingTypeId, BookingTypeEnum::cancellationApprovalBookingTypeIds(), true)) {
            $extra[] = StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL->value;
        }

        return $extra;
    }
}
