<?php

namespace App\Domain\Org;

use App\Enums\RoleEnum;

final class RankRoleGroups
{
    public const WHO_ENTERS = 'new';

    public const EVERYBODY = 'all';

    public const NO_RANK = 0;

    public const ROLES = [
        RoleEnum::USER,
        RoleEnum::VICE_APPROVER,
        RoleEnum::APPROVER,
        RoleEnum::CONTROL_OFFICER,
        RoleEnum::ADMIN,
    ];

    private array $groupByRankId = [];

    private function __construct(private readonly array $decision)
    {
        foreach ($decision['groups'] as $group) {
            $this->groupByRankId += array_fill_keys($group['rank_ids'], $group);
        }
    }

    public static function of(?array $decision): ?self
    {
        return $decision === null ? null : new self($decision);
    }

    public function groupOf(?int $rankId): ?array
    {
        return $this->groupByRankId[$rankId ?? self::NO_RANK] ?? null;
    }

    public function reachesEverybody(): bool
    {
        return $this->decision['apply_to'] === self::EVERYBODY;
    }

    public function decidedBookingTypeIds(): array
    {
        return $this->decision['booking_type_ids'];
    }

    public static function names(): array
    {
        return array_map(fn (RoleEnum $role): string => $role->toSpatieRoleName(), self::ROLES);
    }

    public static function roleOn(string $name, int $bookingTypeId): ?RoleEnum
    {
        return self::needsDepartment($name) ? RoleEnum::controlOfficerRoleForBookingType($bookingTypeId) : RoleEnum::fromSpatieRole($name);
    }

    public static function needsDepartment(string $name): bool
    {
        return $name === RoleEnum::CONTROL_OFFICER->toSpatieRoleName();
    }
}
