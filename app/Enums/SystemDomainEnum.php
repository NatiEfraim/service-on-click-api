<?php

namespace App\Enums;

enum SystemDomainEnum: string
{
    case CAMP_COMMAND = 'camp_command';
    case INFOSEC = 'infosec';
    case ICT = 'ict';

    public function label(): string
    {
        return match ($this) {
            self::CAMP_COMMAND => 'מפקדת מחנה',
            self::INFOSEC => 'ביטחון מידע',
            self::ICT => 'תקשוב',
        };
    }

    public function roleRange(): array
    {
        return match ($this) {
            self::CAMP_COMMAND => [1, 100],
            self::INFOSEC => [101, 149],
            self::ICT => [151, 199],
        };
    }

    public function statusRange(): array
    {
        return match ($this) {
            self::CAMP_COMMAND => [1, 100],
            self::INFOSEC => [101, 149],
            self::ICT => [151, 199],
        };
    }

    public function fieldRange(): array
    {
        return match ($this) {
            self::CAMP_COMMAND => [1, 1000],
            self::INFOSEC => [1001, 2999],
            self::ICT => [3001, 4999],
        };
    }

    public function optionRange(): array
    {
        return match ($this) {
            self::CAMP_COMMAND => [1, 10000],
            self::INFOSEC => [10001, 29999],
            self::ICT => [30001, 49999],
        };
    }

    public function systemReferenceRange(): array
    {
        return match ($this) {
            self::CAMP_COMMAND => [1, 1000],
            self::INFOSEC => [1001, 2999],
            self::ICT => [3001, 4999],
        };
    }

    public function bookingTypeCases(): array
    {
        return match ($this) {
            self::CAMP_COMMAND => BookingTypeEnum::campCommandCases(),
            self::INFOSEC => BookingTypeEnum::infosecCases(),
            self::ICT => BookingTypeEnum::ictCases(),
        };
    }

    public function bookingTypeIds(): array
    {
        return array_values(array_filter(array_map(
            fn (BookingTypeEnum $type): ?int => $type->getBookingTypeId(),
            $this->bookingTypeCases()
        )));
    }

    public static function ofBookingTypeId(?int $bookingTypeId): self
    {
        if ($bookingTypeId !== null) {
            foreach ([self::INFOSEC, self::ICT] as $domain) {
                if (in_array($bookingTypeId, $domain->bookingTypeIds(), true)) {
                    return $domain;
                }
            }
        }

        return self::CAMP_COMMAND;
    }
}
