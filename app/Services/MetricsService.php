<?php

namespace App\Services;

use App\Domain\Metrics\BottleneckAnalyzer;
use App\Enums\BookingStageEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingTypeHasRole;
use App\Models\User;
use App\Support\AccessScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

class MetricsService
{
    public function __construct(
        private readonly StatusTimelineService $timeline,
        private readonly TargetClockService $targetClock,
        private readonly WorkflowCountService $workflowCounts,
    ) {
    }

    public function overview(AccessScope $scope): array
    {
        $workflow = $scope->workflow();

        $groups = $scope->applyToBookings(Booking::query())
            ->whereNotIn('status_id', StatusBookingEnum::terminalIds())
            ->select('booking_type_id', 'status_id', 'parked_status_id', DB::raw('COUNT(*) AS total'))
            ->groupBy('booking_type_id', 'status_id', 'parked_status_id')
            ->get();

        $awaitingMe = 0;
        $byType = [];
        $byTypeStage = [];

        foreach ($groups as $group) {
            $bookingTypeId = (int) $group->booking_type_id;
            $total = (int) $group->total;
            $position = $group->positionStatus();
            $stage = $workflow->stageOf($position, $bookingTypeId);

            $byType[$bookingTypeId] = ($byType[$bookingTypeId] ?? 0) + $total;
            $byTypeStage[$bookingTypeId][$stage->value] = ($byTypeStage[$bookingTypeId][$stage->value] ?? 0) + $total;

            if ($stage !== BookingStageEnum::CLOSED && $workflow->waitsFor($position, $scope->actingPermissions, $bookingTypeId, $group->holdStatus())) {
                $awaitingMe += $total;
            }
        }

        return [
            'awaiting_me' => ['count' => $awaitingMe],
            'by_type' => $byType,
            'by_type_stage' => $byTypeStage,
            'workflow' => $this->workflowCounts->of($scope, $scope->dashboardBookingTypeIds()),
        ];
    }

    private function holders(AccessScope $scope, array $roles, int $bookingTypeId, ?int $unit): int
    {
        $permissionNames = Permission::query()
            ->whereIn('name', array_map(fn (RoleEnum $role): string => $role->toPermissionEnum()->keyForId($bookingTypeId), $roles))
            ->pluck('name')
            ->all();

        if ($permissionNames === []) {
            return 0;
        }

        return User::query()->permission($permissionNames)
            ->where('is_deleted', false)
            ->when(!$scope->isSuperAdmin(), fn ($query) => $query->where('unit_id', $scope->user->unit_id))
            ->when($unit, fn ($query) => $query->where('unit_id', $unit))
            ->count();
    }

    public function bottlenecks(AccessScope $scope, array $filters): array
    {
        $days = max(1, min(365, (int) ($filters['days'] ?? 30)));
        $from = now()->subDays($days)->getTimestamp();
        $previousFrom = $from - $days * 86400;
        $types = !empty($filters['types']) ? array_values(array_filter(array_map('intval', explode(',', (string) $filters['types'])))) : null;
        $unit = !empty($filters['unit']) && $scope->isSuperAdmin() ? (int) $filters['unit'] : null;

        $visible = $scope->applyToBookings(Booking::query())
            ->when($types, fn ($query) => $query->whereIn('booking_type_id', $types))
            ->when($unit, fn ($query) => $query->where('unit_id', $unit))
            ->openOrMovedSince(Carbon::createFromTimestamp($previousFrom))
            ->get();

        $all = $this->timeline->intervals($visible, $previousFrom);
        $intervals = [];
        $previousIntervals = [];

        foreach ($all as $interval) {
            if ($interval['left_at'] !== null && $interval['left_at'] < $from) {
                $previousIntervals[] = $interval;

                continue;
            }

            $intervals[] = $interval;
        }

        $stages = (new BottleneckAnalyzer(
            $scope->workflow(),
            $this->targetClock->stageTargets($visible->pluck('booking_type_id')->unique()->map(fn ($id): int => (int) $id)->all()),
            $this->targetClock->statesBySerial($visible),
        ))->analyze($intervals, time());
        $previous = collect((new BottleneckAnalyzer($scope->workflow()))->analyze($previousIntervals, $from))->pluck('median_hours', 'stage');

        foreach ($stages as &$stage) {
            $stage['prev_median_hours'] = $previous[$stage['stage']] ?? null;
        }

        unset($stage);

        $terminal = StatusBookingEnum::terminalIds();
        $bookingTypeNames = BookingType::query()->pluck('display_name', 'id');

        $byType = $visible
            ->reject(fn (Booking $booking): bool => in_array((int) $booking->status_id, $terminal, true))
            ->groupBy(fn (Booking $booking): string => $booking->booking_type_id . '|' . $scope->workflow()->stageOf($booking->positionStatus(), (int) $booking->booking_type_id)->value)
            ->map(function ($group, string $key) use ($bookingTypeNames): array {
                [$bookingTypeId, $stage] = explode('|', $key);

                return [
                    'booking_type_id' => (int) $bookingTypeId,
                    'label' => $bookingTypeNames[(int) $bookingTypeId] ?? $bookingTypeId,
                    'stage' => $stage,
                    'stage_label' => BookingStageEnum::from($stage)->label(),
                    'open' => $group->count(),
                ];
            })
            ->sortByDesc('open')
            ->values();

        $handlers = collect($intervals)
            ->filter(fn (array $interval): bool => $interval['left_at'] !== null && $interval['handler'])
            ->groupBy('handler')
            ->map(fn ($group, string $name): array => [
                'name' => $name,
                'transitions' => $group->count(),
                'median_hours' => BottleneckAnalyzer::percentile($group->map(fn (array $interval): float => ($interval['left_at'] - $interval['entered_at']) / 3600)->all(), 50),
            ])
            ->sortByDesc('transitions')
            ->values()
            ->take(12)
            ->all();

        $domainHandlers = BookingTypeHasRole::query()
            ->whereIn('role_id', [RoleEnum::INFOSEC_OFFICER->value])
            ->get(['booking_type_id', 'role_id'])
            ->mapWithKeys(fn (BookingTypeHasRole $link): array => [(int) $link->booking_type_id => RoleEnum::from((int) $link->role_id)]);

        $pools = $byType
            ->filter(fn (array $row): bool => BookingStageEnum::from($row['stage'])->actingRoles() !== [])
            ->map(function (array $row) use ($scope, $unit, $domainHandlers): array {
                $stage = BookingStageEnum::from($row['stage']);
                $role = $domainHandlers[$row['booking_type_id']]
                    ?? ($stage === BookingStageEnum::CONTROL_OFFICER ? RoleEnum::controlOfficerRoleForBookingType((int) $row['booking_type_id']) : null);
                $roles = $role === null ? $stage->actingRoles() : [$role];
                $holders = $this->holders($scope, $roles, $row['booking_type_id'], $unit);

                if ($holders === 0 && $stage === BookingStageEnum::BARBER) {
                    $roles = [RoleEnum::APPROVER];
                    $holders = $this->holders($scope, $roles, $row['booking_type_id'], $unit);
                }

                $label = implode(' / ', array_map(fn (RoleEnum $role): string => $role->getPermissionDisplayName(), $roles));

                return [...$row, 'role' => $label, 'holders' => $holders, 'per_holder' => $holders ? round($row['open'] / $holders, 1) : null];
            })
            ->values()
            ->all();

        $closed = $visible->filter(fn (Booking $booking): bool => in_array((int) $booking->status_id, $terminal, true) && $booking->statusSince()->getTimestamp() >= $from);
        $rate = fn (array $statusIds): ?float => $closed->count() ? round(100 * $closed->whereIn('status_id', $statusIds)->count() / $closed->count(), 1) : null;

        return [
            'window_days' => $days,
            'stages' => $stages,
            'by_type' => $byType->all(),
            'handlers' => $handlers,
            'pools' => $pools,
            'rates' => [
                'closed' => $closed->count(),
                'completed_pct' => $rate($scope->workflow()->completedStatusIds()),
                'rejected_pct' => $rate([StatusBookingEnum::REJECTED->value]),
                'canceled_by_user_pct' => $rate([StatusBookingEnum::CANCELED_BY_USER->value]),
                'canceled_by_approver_pct' => $rate([StatusBookingEnum::CANCELED_BY_APPROVER->value, StatusBookingEnum::CANCELED_BY_BARBER->value, StatusBookingEnum::CANCELED_BY_CHANGING_TIME->value]),
            ],
            'definitions' => 'זמן בשלב = מהכניסה לסטטוס ועד המעבר הבא ביומן הפעולות. חציון ו-P90 על מעברים שהושלמו בחלון. חומרה רק לשלבים שהוגדר להם יעד. גורם מטפל = מי שביצע בפועל את המעבר הבא.',
        ];
    }
}
