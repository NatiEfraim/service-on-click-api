<?php

namespace Database\Seeders\ProdSeeders;

use App\Domain\Workflow\Routes\RouteRegistry;
use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\BookingTypeHasRole;
use Illuminate\Database\Seeder;

class BookingTypeHasRoleSeeder extends Seeder
{
    private array $commonRoleIds = [
        RoleEnum::ADMIN->value,
        RoleEnum::APPROVER->value,
        RoleEnum::VICE_APPROVER->value,
        RoleEnum::USER->value,
    ];

    private array $barberRoleIds = [
        RoleEnum::ADMIN->value,
        RoleEnum::APPROVER->value,
        RoleEnum::VICE_APPROVER->value,
        RoleEnum::USER->value,
        RoleEnum::BARBER->value,
        RoleEnum::CONTROL_OFFICER->value,
    ];

    public function run(): void
    {
        $bookingTypes = BookingType::query()->get(['id']);

        foreach ($bookingTypes as $bookingType) {
            $roleIds = array_values(array_unique($this->roleIdsByBookingType((int) $bookingType->id)));

            foreach ($roleIds as $roleId) {
                BookingTypeHasRole::query()->updateOrCreate([
                    'booking_type_id' => $bookingType->id,
                    'role_id' => $roleId,
                ]);
            }

            BookingTypeHasRole::query()
                ->where('booking_type_id', $bookingType->id)
                ->whereNotIn('role_id', $roleIds)
                ->delete();
        }
    }

    private array $infosecRoleIds = [
        RoleEnum::USER->value,
        RoleEnum::INFOSEC_OFFICER->value,
        RoleEnum::ADMIN_INFOSEC->value,
    ];

    private ?array $infosecIds = null;

    private function roleIdsByBookingType(int $bookingTypeId): array
    {
        if (($route = RouteRegistry::byBookingTypeId()[$bookingTypeId] ?? null) !== null) {
            return array_values(array_unique(array_map(
                fn (RoleEnum $role): int => $role->value,
                [$route->requesterRole(), $route->ownerRole(), ...$route->roles()],
            )));
        }

        if ($bookingTypeId === BookingTypeEnum::BARBER_BOOKING->getBookingTypeId()) {
            return $this->barberRoleIds;
        }

        if (in_array($bookingTypeId, $this->getInfosecIds(), true)) {
            return $this->infosecRoleIds;
        }

        return [
            ...$this->commonRoleIds,
            ...$this->extraRoleIdsByBookingType($bookingTypeId),
        ];
    }

    private function getInfosecIds(): array
    {
        if ($this->infosecIds === null) {
            $this->infosecIds = array_filter([
                BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId(),
                BookingTypeEnum::REMOVABLE_MEDIA_BOOKING->getBookingTypeId(),
                BookingTypeEnum::SECURITY_INCIDENT_BOOKING->getBookingTypeId(),
            ]);
        }

        return $this->infosecIds;
    }

    private function extraRoleIdsByBookingType(int $bookingTypeId): array
    {
        $controlOfficerRole = RoleEnum::controlOfficerRoleForBookingType($bookingTypeId);

        return $controlOfficerRole === null ? [] : [$controlOfficerRole->value];
    }
}
