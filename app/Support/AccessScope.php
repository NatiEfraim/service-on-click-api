<?php

namespace App\Support;

use App\Domain\Workflow\Workflow;
use App\Enums\BookingTypeEnum;
use App\Http\Middleware\ApplyViewAs;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\StatusBookingEnum;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

final class AccessScope
{
    public readonly array $permissions;

    public readonly array $actingPermissions;

    private ?array $actionableStatuses = null;

    private ?array $managed = null;

    public function __construct(
        public readonly User $user,
        private readonly ?Workflow $workflow = null,
        public readonly ?ViewAs $viewAs = null,
    ) {
        $this->permissions = $viewAs?->permissionNames() ?? $user->validPermissionNames();
        $this->actingPermissions = $viewAs?->permissionNames() ?? $user->workflowPermissionNames();
    }

    public static function forRequest(?User $user = null, ?Workflow $workflow = null): self
    {
        $user ??= Auth::user();

        if ($user === null) {
            throw new \LogicException('a scope was asked for outside an authenticated request');
        }

        return new self($user, $workflow, ApplyViewAs::of(request()));
    }

    public function realScope(): self
    {
        return $this->viewAs === null ? $this : new self($this->user, $this->workflow);
    }

    public function workflow(): Workflow
    {
        return $this->workflow ?? app(Workflow::class);
    }

    public function actingPermissionsFor(Booking $booking): array
    {
        return $this->user->permissionNamesForBooking($this->actingPermissions, $booking);
    }

    public function isSuperAdmin(): bool
    {
        return $this->viewAs !== null
            ? $this->viewAs->isSuperAdmin()
            : $this->user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName());
    }

    public function isAdmin(): bool
    {
        return $this->adminOfBookingTypeIds() !== [];
    }

    public function isCommander(): bool
    {
        return $this->commandedBookingTypeIds() !== [];
    }

    public function managedBookingTypeIds(): array
    {
        return $this->managed ??= array_values(array_unique([
            ...$this->bookingTypeIdsOf([...PermissionEnum::commanderPrefixes(), 'approver_', 'vice_approver_', 'transportation_control_officer_', 'out_unit_food_control_officer_', 'control_officer_', 'barber_']),
            ...$this->officerBookingTypeIds(),
            ...$this->routeBookingTypeIds(),
        ]));
    }

    public function officerBookingTypeIds(): array
    {
        return array_values(array_filter(
            $this->bookingTypeIdsOf([PermissionEnum::INFOSEC_OFFICER->value, PermissionEnum::ADMIN_INFOSEC->value]),
            fn (int $bookingTypeId): bool => !$this->isRouteType($bookingTypeId),
        ));
    }

    public function viewedBookingTypeIds(): array
    {
        if ($this->isSuperAdmin()) {
            return [];
        }

        return array_values(array_diff(
            $this->bookingTypeIdsOf([PermissionEnum::CONTROL_OFFICER->value]),
            $this->bookingTypeIdsOf([...PermissionEnum::commanderPrefixes(), 'approver_', 'vice_approver_', 'barber_']),
        ));
    }

    public function onlyViews(int $bookingTypeId): bool
    {
        return in_array($bookingTypeId, $this->viewedBookingTypeIds(), true);
    }

    public function commandedBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf(PermissionEnum::commanderPrefixes());
    }

    public function adminOfBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf([PermissionEnum::ADMIN->value]);
    }

    public function ictAdminOfBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf([PermissionEnum::ADMIN_ICT->value]);
    }

    public function isIctAdmin(): bool
    {
        return $this->ictAdminOfBookingTypeIds() !== [];
    }

    public function infosecAdminOfBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf([PermissionEnum::ADMIN_INFOSEC->value]);
    }

    public function isInfosecAdmin(): bool
    {
        return $this->infosecAdminOfBookingTypeIds() !== [];
    }

    public function approverOfBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf(['approver_']);
    }

    public function reportBookingTypeIds(): array
    {
        if ($this->isSuperAdmin()) {
            return $this->allManageableBookingTypeIds();
        }

        $ids = array_values(array_unique([...$this->commandedBookingTypeIds(), ...$this->approverOfBookingTypeIds()]));

        sort($ids);

        return $ids;
    }

    public function routeBookingTypeIds(): array
    {
        $ids = [];

        foreach ($this->workflow()->routeTypeIds() as $bookingTypeId) {
            if ($this->workflow()->holdsRouteRole($this->permissions, $this->workflow()->routeFor($bookingTypeId)->roles(), $bookingTypeId)) {
                $ids[] = $bookingTypeId;
            }
        }

        return $ids;
    }

    public function routeOwnerBookingTypeIds(): array
    {
        $ids = [];

        foreach ($this->workflow()->routeTypeIds() as $bookingTypeId) {
            if ($this->workflow()->holdsRouteRole($this->permissions, [$this->workflow()->routeFor($bookingTypeId)->ownerRole()], $bookingTypeId)) {
                $ids[] = $bookingTypeId;
            }
        }

        return $ids;
    }

    public function infosecGateOnlyBookingTypeIds(): array
    {
        if ($this->isSuperAdmin()) {
            return [];
        }

        $asOfficer = array_intersect($this->bookingTypeIdsOf([PermissionEnum::INFOSEC_OFFICER->value]), BookingTypeEnum::infosecGatedIds());
        $asDesk = $this->bookingTypeIdsOf([...PermissionEnum::commanderPrefixes(), PermissionEnum::VICE_APPROVER->value]);

        return array_values(array_diff($asOfficer, $asDesk));
    }

    public function isRouteType(int $bookingTypeId): bool
    {
        return $this->workflow()->hasRoute($bookingTypeId);
    }

    public function isHandlerOnly(): bool
    {
        return !$this->isSuperAdmin()
            && !$this->isCommander()
            && $this->approverOfBookingTypeIds() === []
            && $this->officerBookingTypeIds() === []
            && $this->routeOwnerBookingTypeIds() === []
            && $this->actionableStatusesByType() !== [];
    }

    public function isHandlerOnlyFor(int $bookingTypeId): bool
    {
        if ($this->isSuperAdmin()) {
            return false;
        }

        if ($this->isRouteType($bookingTypeId)) {
            return in_array($bookingTypeId, $this->routeBookingTypeIds(), true)
                && !in_array($bookingTypeId, $this->routeOwnerBookingTypeIds(), true)
                && !in_array($bookingTypeId, $this->commandedBookingTypeIds(), true);
        }

        return in_array($bookingTypeId, $this->managedBookingTypeIds(), true)
            && !in_array($bookingTypeId, $this->commandedBookingTypeIds(), true)
            && !in_array($bookingTypeId, $this->approverOfBookingTypeIds(), true)
            && !in_array($bookingTypeId, $this->officerBookingTypeIds(), true);
    }

    private function seesOnlyWaiting(int $bookingTypeId): bool
    {
        return $this->isHandlerOnlyFor($bookingTypeId)
            && !$this->isRouteType($bookingTypeId)
            && !$this->workflow()->isBarberBooking($bookingTypeId)
            && !$this->onlyViews($bookingTypeId);
    }

    public function dashboardBookingTypeIds(): array
    {
        if ($this->isSuperAdmin()) {
            return $this->allManageableBookingTypeIds();
        }

        $ids = array_values(array_unique([
            ...$this->commandedBookingTypeIds(),
            ...$this->bookingTypeIdsOf(['approver_', 'vice_approver_', 'transportation_control_officer_', 'out_unit_food_control_officer_', 'control_officer_', 'barber_']),
            ...$this->routeOwnerBookingTypeIds(),
            ...$this->officerBookingTypeIds(),
        ]));

        sort($ids);

        return $ids;
    }

    public function allManageableBookingTypeIds(): array
    {
        return BookingType::query()->where('is_outsource', false)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function actionableStatusesByType(): array
    {
        if ($this->actionableStatuses !== null) {
            return $this->actionableStatuses;
        }

        $byType = [];

        $bookingTypeIds = $this->isSuperAdmin() ? $this->allManageableBookingTypeIds() : $this->managedBookingTypeIds();

        foreach ($bookingTypeIds as $bookingTypeId) {
            foreach (StatusBookingEnum::cases() as $status) {
                if ($this->workflow()->waitsFor($status, $this->actingPermissions, $bookingTypeId)) {
                    $byType[$bookingTypeId][] = $status->value;
                }
            }
        }

        return $this->actionableStatuses = $byType;
    }

    public function can(string $capability): bool
    {
        return match ($capability) {
            'audit.view', 'sync.view', 'sync.operate', 'sla.manage', 'config.global' => $this->isSuperAdmin(),
            'users.manage', 'targets.manage' => $this->isSuperAdmin() || $this->isCommander(),
            'reports.view' => $this->reportBookingTypeIds() !== [],
            'dashboard.view' => $this->isSuperAdmin() || $this->isCommander() || $this->dashboardBookingTypeIds() !== [],
            default => false,
        };
    }

    public function applyToBookings(Builder $query): Builder
    {
        if ($this->isSuperAdmin()) {
            return $query;
        }

        if ($this->user->unit_id === null) {
            return $query->whereRaw('1 = 0');
        }

        $managed = $this->managedBookingTypeIds();
        $handlerTypes = array_values(array_filter($managed, $this->seesOnlyWaiting(...)));

        $query->where('unit_id', $this->user->unit_id)->whereIn('booking_type_id', $managed ?: [-1]);

        if ($handlerTypes !== []) {
            $byType = $this->actionableStatusesByType();
            $leadTypes = array_values(array_diff($managed, $handlerTypes));

            $query->where(function (Builder $where) use ($handlerTypes, $leadTypes, $byType): void {
                $where->whereRaw('1 = 0');

                if ($leadTypes !== []) {
                    $where->orWhereIn('booking_type_id', $leadTypes);
                }

                foreach ($handlerTypes as $bookingTypeId) {
                    $where->orWhere(fn (Builder $type) => $type
                        ->where('booking_type_id', $bookingTypeId)
                        ->atPosition($byType[$bookingTypeId] ?? [-1])
                        ->when(
                            $this->user->isDepartmentScopedControlOfficer($bookingTypeId),
                            fn (Builder $department) => $department->where(fn (Builder $own) => $own
                                ->whereNull('department_id')
                                ->orWhere('department_id', $this->user->department_id))
                        ));
                }
            });
        }

        if ($this->viewAs === null && ($viewed = $this->viewedBookingTypeIds()) !== []) {
            $query->where(fn (Builder $where) => $where
                ->whereNotIn('booking_type_id', $viewed)
                ->orWhere('department_id', $this->user->department_id ?? 0));
        }

        if (($gateOnly = $this->infosecGateOnlyBookingTypeIds()) !== []) {
            $query->where(fn (Builder $where) => $where
                ->whereNotIn('booking_type_id', $gateOnly)
                ->orWhere('needs_infosec_approval', true));
        }

        return $query;
    }

    public function managesBooking(?int $unitId, int $bookingTypeId): bool
    {
        return $this->isSuperAdmin()
            || ($unitId !== null && $unitId === $this->user->unit_id && in_array($bookingTypeId, $this->managedBookingTypeIds(), true));
    }

    public function canSee(Booking $booking): bool
    {
        return $this->canSeeBooking(
            $booking->unit_id,
            (int) $booking->booking_type_id,
            $booking->positionStatus()->value,
            $booking->department_id === null ? null : (int) $booking->department_id,
            (bool) $booking->needs_infosec_approval,
        );
    }

    public function canSeeBooking(?int $unitId, int $bookingTypeId, ?int $statusId = null, ?int $departmentId = null, ?bool $needsInfosecApproval = null): bool
    {
        if (!$this->managesBooking($unitId, $bookingTypeId)) {
            return false;
        }

        if ($needsInfosecApproval !== true && in_array($bookingTypeId, $this->infosecGateOnlyBookingTypeIds(), true)) {
            return false;
        }

        if ($this->viewAs === null && $this->onlyViews($bookingTypeId)) {
            return $departmentId !== null && $departmentId === (int) $this->user->department_id;
        }

        if ($departmentId !== null
            && $this->user->isDepartmentScopedControlOfficer($bookingTypeId)
            && $departmentId !== (int) $this->user->department_id) {
            return false;
        }

        return !$this->seesOnlyWaiting($bookingTypeId)
            || in_array($statusId, $this->actionableStatusesByType()[$bookingTypeId] ?? [], true);
    }

    public function managesBookingType(int $bookingTypeId): bool
    {
        return $this->isSuperAdmin() || in_array($bookingTypeId, $this->managedBookingTypeIds(), true);
    }

    public function canManageSettings(int $unitId, int $bookingTypeId): bool
    {
        return $this->isSuperAdmin()
            || ($this->managesBooking($unitId, $bookingTypeId)
                && !$this->onlyViews($bookingTypeId)
                && (!$this->isHandlerOnlyFor($bookingTypeId) || $this->isCampViceApproverOf($bookingTypeId) || $this->workflow()->isBarberBooking($bookingTypeId)));
    }

    private function isCampViceApproverOf(int $bookingTypeId): bool
    {
        return BookingTypeEnum::isMobileSyncedId($bookingTypeId) && in_array($bookingTypeId, $this->bookingTypeIdsOf(['vice_approver_']), true);
    }

    private function bookingTypeIdsOf(array $prefixes): array
    {
        $ids = [];

        foreach ($this->permissions as $permission) {
            foreach ($prefixes as $prefix) {
                $rest = substr($permission, strlen($prefix));

                if (str_starts_with($permission, $prefix) && $rest !== '' && ctype_digit($rest)) {
                    $ids[] = (int) $rest;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
