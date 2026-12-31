<?php

namespace App\Enums;

use App\Support\PhoneNumber;

enum SupplierDetailEnum: string
{
    case REFERENCE_NUMBER = 'reference_number';
    case WORK_ORDER_NUMBER = 'work_order_number';
    case SUPPLIER_NAME = 'supplier_name';
    case SUPPLIER_PHONE = 'supplier_phone';
    case OPERATIONS_ROOM_NUMBER = 'operations_room_number';

    private const PHONE_CHARACTERS = '/^[\d\s()+.-]+$/';

    private const NUMBER_WITHOUT_AREA_CODE = '/^[1-9]\d{2,9}$/';

    public static function ofBookingType(int $bookingTypeId): array
    {
        return match ($bookingTypeId) {
            BookingTypeEnum::TRANSPORTATION_BOOKING->getBookingTypeId() => [
                self::REFERENCE_NUMBER,
                self::OPERATIONS_ROOM_NUMBER,
            ],
            BookingTypeEnum::OUT_UNIT_FOOD_BOOKING->getBookingTypeId() => [
                self::WORK_ORDER_NUMBER,
                self::SUPPLIER_NAME,
                self::SUPPLIER_PHONE,
                self::OPERATIONS_ROOM_NUMBER,
            ],
            default => [],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::REFERENCE_NUMBER => 'מספר אסמכתא',
            self::WORK_ORDER_NUMBER => 'מספר פק"א',
            self::SUPPLIER_NAME => 'שם הספק',
            self::SUPPLIER_PHONE => 'טלפון הספק',
            self::OPERATIONS_ROOM_NUMBER => 'מספר חמ"ל',
        };
    }

    public function kind(): string
    {
        return $this === self::SUPPLIER_PHONE ? 'tel' : 'text';
    }

    public function maxLength(): int
    {
        return match ($this) {
            self::SUPPLIER_NAME => 100,
            self::SUPPLIER_PHONE => 20,
            default => 50,
        };
    }

    public function canBeRequired(): bool
    {
        return $this !== self::OPERATIONS_ROOM_NUMBER;
    }

    public function clean(string $value): string
    {
        return $this === self::SUPPLIER_PHONE ? (string) PhoneNumber::clean($value) : $value;
    }

    public function errorFor(string $value): ?string
    {
        if (mb_strlen($value) > $this->maxLength()) {
            return "{$this->label()} ארוך מ-{$this->maxLength()} תווים";
        }

        return $this === self::SUPPLIER_PHONE && !self::isPhone($value) ? 'מספר הטלפון אינו תקין' : null;
    }

    private static function isPhone(string $value): bool
    {
        return preg_match(self::PHONE_CHARACTERS, $value) === 1
            && (PhoneNumber::normalize($value) !== null || preg_match(self::NUMBER_WITHOUT_AREA_CODE, (string) PhoneNumber::clean($value)) === 1);
    }
}
