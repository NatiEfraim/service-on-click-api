<?php

use App\Enums\BookingTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasStatus;
use App\Models\Status;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        if (BookingType::query()->whereKey($this->link()['booking_type_id'])->doesntExist() || Status::query()->whereKey($this->link()['status_id'])->doesntExist()) {
            return;
        }

        BookingTypeHasStatus::query()->firstOrCreate($this->link());
    }

    public function down(): void
    {
        BookingTypeHasStatus::query()->where($this->link())->delete();
    }

    private function link(): array
    {
        return [
            'booking_type_id' => BookingTypeEnum::BARBER_BOOKING->getBookingTypeId(),
            'status_id' => StatusBookingEnum::CANCELED_BY_APPROVER->value,
        ];
    }
};
