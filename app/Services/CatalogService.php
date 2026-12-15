<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Domain\Workflow\TypeRoute;
use App\Enums\BookingStageEnum;
use App\Enums\FormSectionEnum;
use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasStatus;
use App\Models\Department;
use App\Models\DepartmentHasBookingType;
use App\Models\Status;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Support\AccessScope;
use App\Support\ViewAs;
use Illuminate\Database\Eloquent\Builder;

class CatalogService
{
    private const CAPABILITIES = [
        'audit.view', 'sync.view', 'sync.operate', 'sla.manage', 'config.global',
        'users.manage', 'dashboard.view', 'reports.view', 'targets.manage',
    ];

    public function me(AccessScope $scope): array
    {
        $user = $scope->user->loadMissing(['unit:id,name,internal_name', 'department:id,name']);

        return [
            'user' => [
                'uuid' => $user->uuid,
                'personal_number' => $user->personal_number,
                'personal_id' => $user->personal_id,
                'full_name' => $user->full_name,
                'unit_id' => $user->unit_id,
                'unit_name' => $user->unit?->displayName(),
                'department_id' => $user->department_id,
                'department_name' => $user->department?->name,
            ],
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $scope->permissions,
            'capabilities' => collect(self::CAPABILITIES)->mapWithKeys(fn (string $capability): array => [$capability => $scope->can($capability)])->all(),
            'is_super_admin' => $scope->isSuperAdmin(),
            // is_admin keeps its old meaning - מפקד מחנה. The other two name the commander of each web-only system,
            // and commanded_booking_types is what this person leads, whichever of the three they are.
            'is_admin' => $scope->isAdmin(),
            'is_ict_admin' => $scope->isIctAdmin(),
            'is_infosec_admin' => $scope->isInfosecAdmin(),
            'commanded_booking_types' => $scope->isSuperAdmin() ? $scope->allManageableBookingTypeIds() : $scope->commandedBookingTypeIds(),
            'is_handler_only' => $scope->isHandlerOnly(),
            'managed_booking_types' => $scope->isSuperAdmin() ? $scope->allManageableBookingTypeIds() : $scope->managedBookingTypeIds(),
            'dashboard_booking_types' => $scope->dashboardBookingTypeIds(),
            'route_booking_types' => $scope->isSuperAdmin() ? $scope->workflow()->routeTypeIds() : $scope->routeBookingTypeIds(),
            'route_owner_booking_types' => $scope->isSuperAdmin() ? $scope->workflow()->routeTypeIds() : $scope->routeOwnerBookingTypeIds(),

            // Always from the real permissions, so the banner can offer another role without first coming back,
            // and so the way out is on the screen even when the borrowed role reaches no screen at all. An empty
            // list is how the screen is told the feature is not on here, which is what production answers.
            'view_as_options' => ViewAs::isTurnedOn() ? ViewAs::optionsFor($scope->realScope()) : [],
            ...($scope->viewAs === null ? [] : ['view_as' => [
                ...$scope->viewAs->toArray(),
                'real_user' => [
                    'full_name' => $user->full_name,
                    'is_super_admin' => $scope->realScope()->isSuperAdmin(),
                    'roles' => $user->getRoleNames()->values()->all(),
                ],
            ]]),
        ];
    }

    public function catalog(AccessScope $scope): array
    {
        $unitsQuery = Unit::query()->where('is_deleted', false)->orderBy('id');
        $departmentsQuery = Department::query()->where('is_active', true)->orderBy('name');

        if (!$scope->isSuperAdmin()) {
            $unitsQuery->where('id', $scope->user->unit_id);
            $departmentsQuery->where('unit_id', $scope->user->unit_id);
        }

        $units = $unitsQuery->get();
        $departments = $departmentsQuery->get(['id', 'unit_id', 'name']);

        // The booking types the super admin linked to each unit and department on the organization screen
        // (2026-12-13) - what the service-areas screen shows a card for when a unit or a department is picked.
        $unitTypes = $this->linkedTypeIds(UnitHasBookingType::query()->whereIn('unit_id', $units->modelKeys()), 'unit_id');
        $departmentTypes = $this->linkedTypeIds(DepartmentHasBookingType::query()->whereIn('department_id', $departments->modelKeys()), 'department_id');

        return [
            'statuses' => Status::query()->orderBy('position')->get(['id', 'name', 'display_name', 'position'])->all(),
            'stages' => array_map(fn (BookingStageEnum $stage): array => ['id' => $stage->value, 'label' => $stage->label()], BookingStageEnum::cases()),
            'booking_types' => BookingType::query()->orderBy('id')->get(['id', 'name', 'display_name', 'icon', 'position'])->all(),
            'booking_type_statuses' => BookingTypeHasStatus::query()->orderBy('status_id')->get(['booking_type_id', 'status_id'])
                ->groupBy('booking_type_id')->map(fn ($rows) => $rows->pluck('status_id')->map(fn ($id): int => (int) $id)->values()->all())->all(),
            'units' => $units->map(fn (Unit $unit): array => [
                'id' => $unit->id,
                'code' => $unit->name,
                'name' => $unit->displayName(),
                'booking_type_ids' => $unitTypes[(int) $unit->id] ?? [],
            ])->all(),
            'departments' => $departments
                ->map(fn (Department $department): array => [
                    'id' => (int) $department->id,
                    'unit_id' => (int) $department->unit_id,
                    'name' => $department->name,
                    'is_shared' => DepartmentRules::isSharedWithMobile($department),
                    // A department offers what its own unit offers and the super admin left on it.
                    'booking_type_ids' => array_values(array_intersect(
                        $departmentTypes[(int) $department->id] ?? [],
                        $unitTypes[(int) $department->unit_id] ?? [],
                    )),
                ])->all(),
            'sections' => FormSectionEnum::rows(),
            'routes' => $this->routes($scope),
        ];
    }

    /** @return array<int, array<int, int>> owner id => its linked booking type ids, in id order */
    private function linkedTypeIds(Builder $query, string $ownerColumn): array
    {
        $links = [];

        foreach ($query->orderBy('booking_type_id')->get([$ownerColumn, 'booking_type_id']) as $link) {
            $links[(int) $link->{$ownerColumn}][] = (int) $link->booking_type_id;
        }

        return $links;
    }

    private function routes(AccessScope $scope): array
    {
        $workflow = $scope->workflow();
        $routes = [];

        if ($workflow->routeTypeIds() === []) {
            return $routes;
        }

        $labels = Status::query()->pluck('display_name', 'id');
        $roleRow = fn (RoleEnum $role): array => ['id' => $role->value, 'name' => $role->toSpatieRoleName(), 'label' => $role->getPermissionDisplayName()];

        foreach ($workflow->routeTypeIds() as $bookingTypeId) {
            /** @var TypeRoute $route */
            $route = $workflow->routeFor($bookingTypeId);

            $routes[$bookingTypeId] = [
                'key' => $route->key(),
                'initial_status_id' => $route->initialStatus(),
                'success_status_id' => $route->successStatus(),
                'status_ids' => $route->statusIds(),
                'steps' => array_map(fn (int $statusId): array => ['status_id' => $statusId, 'label' => $labels[$statusId] ?? (string) $statusId], $route->steps()),
                'sections' => FormSectionEnum::rows(),
                'requester_role' => $roleRow($route->requesterRole()),
                'owner_role' => $roleRow($route->ownerRole()),
                'roles' => array_map($roleRow, $route->roles()),
            ];
        }

        return $routes;
    }
}
