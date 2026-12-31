<?php

namespace App\Services;

use App\Domain\Workflow\WorkflowMap;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Support\AccessScope;
use Illuminate\Database\Eloquent\Builder;

class WorkflowCountService
{
    public const DEFAULT_DAYS = 30;

    public function __construct(private readonly WorkflowMap $map)
    {
    }

    public function of(AccessScope $scope, array $bookingTypeIds, int $days = self::DEFAULT_DAYS): array
    {
        $since = now()->subDays($days);
        $base = fn (): Builder => $scope->applyToBookings(Booking::query())->whereIn('booking_type_id', $bookingTypeIds);

        $opened = $base()
            ->where('created_at', '>=', $since)
            ->selectRaw('booking_type_id, COUNT(*) AS total')
            ->groupBy('booking_type_id')
            ->toBase()
            ->pluck('total', 'booking_type_id');

        $groups = $base()
            ->openOrMovedSince($since)
            ->selectRaw('booking_type_id, status_id, ' . Booking::positionSql() . ' AS position_status_id, COUNT(*) AS total')
            ->groupBy('booking_type_id', 'status_id', 'position_status_id')
            ->toBase()
            ->get();

        $stations = [];

        foreach ($groups as $group) {
            $bookingTypeId = (int) $group->booking_type_id;
            $statusId = (int) $group->status_id;
            $station = $this->map->stationOf(StatusBookingEnum::from((int) $group->position_status_id), $bookingTypeId)->value;

            $stations[$bookingTypeId][$station][$statusId] = ($stations[$bookingTypeId][$station][$statusId] ?? 0) + (int) $group->total;
        }

        return [
            'window_days' => $days,
            'booking_types' => array_map(fn (int $bookingTypeId): array => [
                'booking_type_id' => $bookingTypeId,
                'opened' => (int) ($opened[$bookingTypeId] ?? 0),
                'stations' => (object) array_map(fn (array $statuses): object => (object) $statuses, $stations[$bookingTypeId] ?? []),
            ], $bookingTypeIds),
        ];
    }
}
