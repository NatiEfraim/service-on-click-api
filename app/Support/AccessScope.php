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
    /** @var array<int, string> The user's own permissions. */
    public readonly array $permissions;

    public readonly array $actingPermissions;

    /** @var ?array<int, array<int, int>> */
    private ?array $actionableStatuses = null;

    /** @var ?array<int, int> */
    private ?array $managed = null;

    public function __construct(
        public readonly User $user,
        private readonly ?Workflow $workflow = null,
        /** Set only while "תצוגה כ..." is on: then everything below answers for the role being looked through. */
        public readonly ?ViewAs $viewAs = null,
    ) {
        $this->permissions = $viewAs?->permissionNames() ?? $user->validPermissionNames();
        $this->actingPermissions = $viewAs?->permissionNames() ?? $user->workflowPermissionNames();
    }

    /**
     * The one place a scope is built from the request, so that "תצוגה כ..." reaches every endpoint at once. Anything
     * that builds a scope another way would quietly keep the commander's real powers - there must be no such place.
     */
    public static function forRequest(?User $user = null, ?Workflow $workflow = null): self
    {
        $user ??= Auth::user();

        if ($user === null) {
            throw new \LogicException('a scope was asked for outside an authenticated request');
        }

        return new self($user, $workflow, ApplyViewAs::of(request()));
    }

    /** The commander themselves, whatever they are looking through - for the banner and the audit trail. */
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
        // Looking through another role means holding that role's powers and no others - the real one is set aside.
        return $this->viewAs !== null
            ? $this->viewAs->isSuperAdmin()
            : $this->user->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName());
    }

    /** מפקד מחנה only - what the `is_admin` flag of /me has always meant, and what the screens still read it as. */
    public function isAdmin(): bool
    {
        return $this->adminOfBookingTypeIds() !== [];
    }

    /** Any of the three system commanders: the rule every "may this person lead the type" question reads. */
    public function isCommander(): bool
    {
        return $this->commandedBookingTypeIds() !== [];
    }

    public function managedBookingTypeIds(): array
    {
        return $this->managed ??= array_values(array_unique([
            ...$this->bookingTypeIdsOf([...PermissionEnum::commanderPrefixes(), 'approver_', 'vice_approver_', 'transportation_control_officer_', 'out_unit_food_control_officer_']),
            ...$this->officerBookingTypeIds(),
            ...$this->routeBookingTypeIds(),
        ]));
    }

    /** The ביטחון מידע types without a route of their own (15, 16): the officer's queue, and their commander's. */
    public function officerBookingTypeIds(): array
    {
        return array_values(array_filter(
            $this->bookingTypeIdsOf([PermissionEnum::INFOSEC_OFFICER->value, PermissionEnum::ADMIN_INFOSEC->value]),
            fn (int $bookingTypeId): bool => !$this->isRouteType($bookingTypeId),
        ));
    }

    /**
     * The types the user commands - as מפקד מחנה, מפקד תקשוב or מפקד ביטחון מידע. Each commander holds over their own
     * system what the super admin holds over all three, so every "does this person lead the type" question reads this.
     *
     * @return array<int, int>
     */
    public function commandedBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf(PermissionEnum::commanderPrefixes());
    }

    /**
     * The types the user commands as מפקד מחנה alone. Kept apart from commandedBookingTypeIds() because the `is_admin`
     * flag of /me means exactly this to the screens, and a תקשוב commander must not start answering for the camp.
     *
     * @return array<int, int>
     */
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

    /** @return array<int, int> */
    public function approverOfBookingTypeIds(): array
    {
        return $this->bookingTypeIdsOf(['approver_']);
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

    /**
     * ICT types the user reaches ONLY as the ביטחון מידע gate. There they see just the requests that actually needed
     * the approval - not the ones the gate let through to the desk on their own.
     *
     * @return array<int, int>
     */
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
            && $this->managedBookingTypeIds() !== [];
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

    public function dashboardBookingTypeIds(): array
    {
        if ($this->isSuperAdmin()) {
            return $this->allManageableBookingTypeIds();
        }

        $ids = array_values(array_unique([
            ...$this->commandedBookingTypeIds(),
            ...$this->bookingTypeIdsOf(['approver_', 'vice_approver_', 'transportation_control_officer_', 'out_unit_food_control_officer_']),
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
                if ($this->workflow()->availableActions($status, $this->actingPermissions, $bookingTypeId) !== []) {
                    $byType[$bookingTypeId][] = $status->value;
                }
            }
        }

        return $this->actionableStatuses = $byType;
    }

    public function can(string $capability): bool
    {
        return match ($capability) {
            // Cross-system powers: the whole audit trail, the mobile sync and the global config stay with the super admin alone.
            'audit.view', 'sync.view', 'sync.operate', 'sla.manage', 'config.global' => $this->isSuperAdmin(),
            // Every commander, each inside the types they command (the services scope the rows).
            'users.manage', 'reports.view', 'targets.manage' => $this->isSuperAdmin() || $this->isCommander(),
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
        $handlerTypes = array_values(array_filter($managed, fn (int $bookingTypeId): bool => $this->isHandlerOnlyFor($bookingTypeId) && !$this->isRouteType($bookingTypeId)));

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

    /** canSeeBooking() for a loaded booking: the one place that knows which of its columns the check reads. */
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

        // Reached only as the ביטחון מידע gate: a request the gate waved through is none of the officer's business.
        if ($needsInfosecApproval !== true && in_array($bookingTypeId, $this->infosecGateOnlyBookingTypeIds(), true)) {
            return false;
        }

        if ($departmentId !== null
            && $this->user->isDepartmentScopedControlOfficer($bookingTypeId)
            && $departmentId !== (int) $this->user->department_id) {
            return false;
        }

        return !$this->isHandlerOnlyFor($bookingTypeId)
            || $this->isRouteType($bookingTypeId)
            || in_array($statusId, $this->actionableStatusesByType()[$bookingTypeId] ?? [], true);
    }

    /** Super admin, or holds a managing permission on the type. */
    public function managesBookingType(int $bookingTypeId): bool
    {
        return $this->isSuperAdmin() || in_array($bookingTypeId, $this->managedBookingTypeIds(), true);
    }

    /**
     * Who may see a domain's settings in a unit and change its operation settings (system references) there: the super
     * admin, and in their own unit whoever runs the type - not a handler alone. Of the nine camp types (2026-12-22, his
     * rule) whoever holds admin_X, approver_X or vice_approver_X: the vice approver too, who elsewhere counts as a handler.
     */
    public function canManageSettings(int $unitId, int $bookingTypeId): bool
    {
        return $this->isSuperAdmin()
            || ($this->managesBooking($unitId, $bookingTypeId)
                && (!$this->isHandlerOnlyFor($bookingTypeId) || $this->isCampViceApproverOf($bookingTypeId)));
    }

    /** A vice approver (vice_approver_X) of one of the nine camp types. */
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

                // "approver_" must not match "vice_approver_3".
                if (str_starts_with($permission, $prefix) && $rest !== '' && ctype_digit($rest)) {
                    $ids[] = (int) $rest;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
