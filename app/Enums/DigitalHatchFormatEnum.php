<?php

namespace App\Enums;

enum DigitalHatchFormatEnum: string
{
    case JSON = 'json';

    public static function current(): self
    {
        return self::from(strtolower((string) config('services.digital-hatch.format', self::JSON->value)));
    }

    public function extension(): string
    {
        return match ($this) {
            self::JSON => 'json',
        };
    }
}
