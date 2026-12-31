<?php

namespace App\Console\Commands;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;

class ImportInUnitFoodBookingXlsxCommand extends ImportBookingTypeUsersCommand
{
    protected $signature = 'importInUnitFoodBooking:xlsx' . ImportBookingTypeUsersCommand::ARGS;

    protected $description = 'Import in_unit_food_booking.xlsx: only these people keep user_11 and the two רמ"ד תו"ב roles (6, 7), each in the department of the file (plus the common infosec + ICT ones)';

    protected function bookingTypes(): array
    {
        return [BookingTypeEnum::IN_UNIT_FOOD_BOOKING];
    }

    protected function fileRoles(): array
    {
        return RoleEnum::controlOfficerRolesWithStage();
    }

    protected function withDepartment(): bool
    {
        return true;
    }

    protected function defaultFileName(): string
    {
        return 'in_unit_food_booking.xlsx';
    }
}
