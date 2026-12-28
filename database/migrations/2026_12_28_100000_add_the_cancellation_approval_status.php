<?php

use App\Enums\ActionTypeEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Models\ActionType;
use App\Models\BookingTypeHasStatus;
use App\Models\Status;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const STATUS = StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL;

    private const ACTION_TYPES = [
        ActionTypeEnum::REQUEST_BOOKING_CANCELLATION,
        ActionTypeEnum::APPROVE_BOOKING_CANCELLATION,
        ActionTypeEnum::REJECT_BOOKING_CANCELLATION,
    ];

    public function up(): void
    {
        if (!Status::query()->exists()) {
            return;
        }

        Status::unguarded(fn () => Status::query()->updateOrCreate(['id' => self::STATUS->value], [
            'name' => self::STATUS->getStatusName(),
            'display_name' => self::STATUS->getDashboardDisplayName(),
            'position' => self::STATUS->getPosition(),
        ]));

        $this->moveTheWebStatuses(0);

        foreach (self::ACTION_TYPES as $actionType) {
            $row = $actionType->toRow();
            ActionType::unguarded(fn () => ActionType::query()->updateOrCreate(['id' => $row['id']], $row));
        }

        foreach (BookingTypeEnum::cancellationApprovalBookingTypeIds() as $bookingTypeId) {
            BookingTypeHasStatus::query()->firstOrCreate(['booking_type_id' => $bookingTypeId, 'status_id' => self::STATUS->value]);
        }
    }

    public function down(): void
    {
        DB::table('bookings')->where('status_id', self::STATUS->value)->update([
            'status_id' => DB::raw('COALESCE(parked_status_id, ' . StatusBookingEnum::RECEIVED->value . ')'),
            'parked_status_id' => null,
        ]);

        DB::table('application_logs')->where('status_id', self::STATUS->value)->update(['status_id' => null]);
        DB::table('application_logs')->where('action_type_id', ActionTypeEnum::APPROVE_BOOKING_CANCELLATION->value)
            ->update(['action_type_id' => ActionTypeEnum::CANCEL_BOOKING_BY_USER->value]);
        DB::table('application_logs')->whereIn('action_type_id', array_map(fn (ActionTypeEnum $type): int => $type->value, self::ACTION_TYPES))
            ->update(['action_type_id' => ActionTypeEnum::UPDATE_BOOKING->value]);

        BookingTypeHasStatus::query()->where('status_id', self::STATUS->value)->delete();
        ActionType::query()->whereIn('id', array_map(fn (ActionTypeEnum $type): int => $type->value, self::ACTION_TYPES))->delete();
        Status::query()->whereKey(self::STATUS->value)->delete();

        $this->moveTheWebStatuses(-1);
    }

    private function moveTheWebStatuses(int $by): void
    {
        foreach (StatusBookingEnum::cases() as $status) {
            if ($status->isRouteStatus()) {
                Status::query()->whereKey($status->value)->update(['position' => $status->getPosition() + $by]);
            }
        }
    }
};
