<?php

namespace App\Console\Commands;

use App\Enums\BookingTypeEnum;
use App\Enums\RoleEnum;

/**
 * in_unit_food_booking.xlsx: the רמ"ד תו"ב list. Only the people in it keep user_11 (in-unit food) and the two control officer
 * roles - TRANSPORTATION_CONTROL_OFFICER (6, transportation_control_officer_8) and OUT_UNIT_FOOD_CONTROL_OFFICER
 * (7, out_unit_food_control_officer_10) - and each person's department comes from the file (מזהה מחלקה).
 */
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
        return RoleEnum::controlOfficerRoles();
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
