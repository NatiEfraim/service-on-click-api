<?php

namespace App\Domain\Workflow\Routes;

use App\Domain\Workflow\TypeRoute;
use App\Enums\BookingTypeEnum;

final class RouteRegistry
{
    public static function definitions(): array
    {
        $definitions = [
            BookingTypeEnum::CLEARANCE_GRANT_BOOKING->name => new ClearanceGrantRoute(),
        ];

        // One route object serves the six ICT types (20-25).
        $ict = new IctServiceDeskRoute();

        foreach (IctServiceDeskRoute::bookingTypes() as $type) {
            $definitions[$type->name] = $ict;
        }

        return $definitions;
    }

    public static function byBookingTypeId(): array
    {
        $routes = [];

        foreach (self::definitions() as $caseName => $route) {
            $id = constant(BookingTypeEnum::class . '::' . $caseName)->getBookingTypeId();

            if ($id !== null) {
                $routes[(int) $id] = $route;
            }
        }

        return $routes;
    }

    public static function forBookingType(BookingTypeEnum $type): ?TypeRoute
    {
        return self::definitions()[$type->name] ?? null;
    }
}
