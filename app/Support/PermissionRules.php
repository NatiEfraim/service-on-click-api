<?php

namespace App\Support;

use App\Enums\PermissionEnum;
use App\Models\BookingTypeHasRole;

final class PermissionRules
{
    /** @var ?array<string, true> "role id:booking type id" => true */
    private ?array $links = null;

    public function hasLink(int $roleId, int $bookingTypeId): bool
    {
        $this->links ??= BookingTypeHasRole::query()
            ->get(['booking_type_id', 'role_id'])
            ->mapWithKeys(fn (BookingTypeHasRole $link): array => [((int) $link->role_id) . ':' . ((int) $link->booking_type_id) => true])
            ->all();

        return isset($this->links[$roleId . ':' . $bookingTypeId]);
    }

    public function isValid(string $permissionName): bool
    {
        $parsed = PermissionEnum::parsePermissionName($permissionName);

        return $parsed === null || $this->hasLink($parsed['permission']->toRoleEnum()->value, $parsed['booking_type_id']);
    }

    public function onlyValid(iterable $permissionNames): array
    {
        $valid = [];

        foreach ($permissionNames as $name) {
            if ($this->isValid($name)) {
                $valid[] = $name;
            }
        }

        return $valid;
    }
}
