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

        // Two route objects serve the ICT types: the plain service desk, and the one that may start at ביטחון מידע.
        $ict = new IctServiceDeskRoute();
        $gated = new IctServiceDeskRoute(infosecGate: true);
        $gatedCases = BookingTypeEnum::infosecGatedCases();

        foreach (IctServiceDeskRoute::bookingTypes() as $type) {
            $definitions[$type->name] = in_array($type, $gatedCases, true) ? $gated : $ict;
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
