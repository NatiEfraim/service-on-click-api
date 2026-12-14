<?php

namespace App\Support;

use App\Enums\RoleEnum;
use App\Enums\PermissionEnum;
use App\Models\BookingTypeHasRole;

/**
 * "תצוגה כ..." - a commander looking at the site as one of the people under them, to see exactly what they see.
 *
 * It only ever narrows. The role and the types asked for must sit inside what the person really holds, and that is
 * worked out afresh from their real permissions on every single request. Nothing is written down - not a row, not a
 * session, not a cache - so there is no state to get stuck in and nothing to undo: the moment the header stops
 * arriving the commander is themselves again. Nothing may be saved while it is on (see ApplyViewAs).
 */
final class ViewAs
{
    public const HEADER = 'X-View-As';

    /** The header is malformed, or asks for something this person does not hold. The screen drops it and reloads. */
    public const INVALID = 'view_as_invalid';

    public const READ_ONLY = 'view_as_read_only';

    /**
     * Whether this environment offers the feature at all. Off unless it is turned on, so production is off by
     * saying nothing, and so is any environment nobody has thought about yet.
     */
    public static function isTurnedOn(): bool
    {
        return (bool) config('services.view_as.enabled', false);
    }

    /** @param array<int, int> $bookingTypeIds */
    public function __construct(public readonly RoleEnum $role, public readonly array $bookingTypeIds)
    {
    }

    /**
     * The permissions a real holder of this role on these types would carry, and nothing besides - which is what
     * makes every list, counter, dashboard and button answer as it would for them.
     *
     * @return array<int, string>
     */
    public function permissionNames(): array
    {
        return array_values(array_unique(array_map(
            fn (int $bookingTypeId): string => (string) $this->role->toPermissionEnumForBookingType($bookingTypeId)->keyForId($bookingTypeId),
            $this->bookingTypeIds,
        )));
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === RoleEnum::SUPER_ADMIN;
    }

    /** @return array{role: string, role_label: string, types: array<int, int>} */
    public function toArray(): array
    {
        return [
            'role' => $this->role->toSpatieRoleName(),
            'role_label' => $this->role->getPermissionDisplayName(),
            'types' => $this->bookingTypeIds,
        ];
    }

    /** "role=approver;types=1,3,6" - anything else is not a view, and the caller answers 400. */
    public static function parse(string $header): ?self
    {
        $parts = [];

        foreach (explode(';', trim($header)) as $piece) {
            [$key, $value] = array_pad(explode('=', trim($piece), 2), 2, null);

            if ($key !== null && trim($key) !== '') {
                $parts[strtolower(trim($key))] = $value === null ? '' : trim($value);
            }
        }

        $role = RoleEnum::fromSpatieRole(strtolower((string) ($parts['role'] ?? '')));
        $rawTypes = array_filter(array_map('trim', explode(',', (string) ($parts['types'] ?? ''))), fn (string $id): bool => $id !== '');

        if ($role === null || $rawTypes === []) {
            return null;
        }

        $typeIds = [];

        foreach ($rawTypes as $id) {
            if (!ctype_digit($id) || (int) $id < 1) {
                return null;
            }

            $typeIds[] = (int) $id;
        }

        $typeIds = array_values(array_unique($typeIds));
        sort($typeIds);

        return new self($role, $typeIds);
    }

    /** Whether this person may look through this role at these very types. */
    public static function isAllowed(AccessScope $real, self $wanted): bool
    {
        foreach (self::optionsFor($real) as $option) {
            if ($option['role'] === $wanted->role->toSpatieRoleName()) {
                return array_diff($wanted->bookingTypeIds, $option['types']) === [];
            }
        }

        return false;
    }

    /**
     * The roles this person may look through and the types for each - always from their REAL permissions, so the
     * banner can offer another role without first coming back. An empty list means the feature is not theirs.
     *
     * @return array<int, array{role: string, label: string, types: array<int, int>}>
     */
    public static function optionsFor(AccessScope $real): array
    {
        $byRole = [];

        foreach (self::offers($real) as [$roles, $ownTypeIds]) {
            foreach ($roles as $role) {
                // A role can only be looked at on the types it is actually given out on, narrowed to this
                // commander's own: the camp commander never looks at a תקשוב type, however it is asked for.
                $types = array_values(array_intersect(self::typesOfRole($role), $ownTypeIds));

                if ($types !== []) {
                    $byRole[$role->value] = array_values(array_unique([...($byRole[$role->value] ?? []), ...$types]));
                }
            }
        }

        $options = [];

        foreach (RoleEnum::cases() as $role) {
            if (!isset($byRole[$role->value])) {
                continue;
            }

            $types = $byRole[$role->value];
            sort($types);

            $options[] = ['role' => $role->toSpatieRoleName(), 'label' => $role->getPermissionDisplayName(), 'types' => $types];
        }

        return $options;
    }

    /**
     * Who may look as whom: each commander over the people of their own system, the super admin over everyone.
     * A person who commands two systems is offered both, each on its own types.
     *
     * @return array<int, array{0: array<int, RoleEnum>, 1: array<int, int>}>
     */
    private static function offers(AccessScope $real): array
    {
        if ($real->isSuperAdmin()) {
            $everyone = array_values(array_filter(RoleEnum::cases(), fn (RoleEnum $role): bool => $role !== RoleEnum::SUPER_ADMIN));

            return [[$everyone, $real->allManageableBookingTypeIds()]];
        }

        return [
            ...self::domainOffers($real),
            [[
                RoleEnum::APPROVER,
                RoleEnum::VICE_APPROVER,
                RoleEnum::TRANSPORTATION_CONTROL_OFFICER,
                RoleEnum::OUT_UNIT_FOOD_CONTROL_OFFICER,
                RoleEnum::USER,
            ], $real->adminOfBookingTypeIds()],

            // The תקשוב commander does not look as the ביטחון מידע officer, even on a gated type: that stage is
            // answered for by ביטחון מידע, not by them.
            [[RoleEnum::VICE_APPROVER, RoleEnum::ICT_HANDLER, RoleEnum::USER], $real->ictAdminOfBookingTypeIds()],

            [[
                RoleEnum::INFOSEC_OFFICER,
                RoleEnum::INTERVIEW_COORDINATOR,
                RoleEnum::DEPARTMENT_SECURITY_OFFICER,
                RoleEnum::USER,
            ], $real->infosecAdminOfBookingTypeIds()],
        ];
    }

    /** Domain staff can narrow to roles they hold; owners can inspect their own route's staff. */
    private static function domainOffers(AccessScope $real): array
    {
        $offers = [];
        foreach ($real->permissions as $name) {
            $parsed = PermissionEnum::parsePermissionName($name);
            if ($parsed === null) {
                continue;
            }
            $role = RoleEnum::fromSpatieRole($parsed['permission']->trimSuffix());
            $typeId = $parsed['booking_type_id'];
            $ictDesk = $role === RoleEnum::VICE_APPROVER
                && $real->workflow()->hasRoute($typeId)
                && $real->workflow()->routeFor($typeId)->ownerRole() === RoleEnum::ADMIN_ICT;
            if ($ictDesk || in_array($role, [RoleEnum::ADMIN_ICT, RoleEnum::ADMIN_INFOSEC, RoleEnum::INFOSEC_OFFICER, RoleEnum::ICT_HANDLER, RoleEnum::INTERVIEW_COORDINATOR], true)) {
                $offers[] = [[$role], [$typeId]];
            }
        }
        foreach ($real->routeOwnerBookingTypeIds() as $typeId) {
            $roles = array_values(array_filter(
                $real->workflow()->routeFor($typeId)->roles(),
                fn (RoleEnum $role): bool => !in_array($role, RoleEnum::commanderRoles(), true),
            ));
            $offers[] = [$roles, [$typeId]];
        }
        return $offers;
    }

    /** The types the role is handed out on at all, read where the rest of the system reads it. @return array<int, int> */
    private static function typesOfRole(RoleEnum $role): array
    {
        static $cache = [];

        return $cache[$role->value] ??= BookingTypeHasRole::query()
            ->where('role_id', $role->value)
            ->pluck('booking_type_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
