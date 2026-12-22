<?php

namespace App\Enums;

enum FormSectionEnum: string
{
    case REQUESTER = 'requester';
    case HANDLER = 'handler';

    public function label(): string
    {
        return match ($this) {
            self::REQUESTER => 'פרטים נוספים',
            self::HANDLER => 'למילוי על ידי גורמים רלוונטיים',
        };
    }

    public static function rows(): array
    {
        return array_map(fn (self $section): array => ['id' => $section->value, 'label' => $section->label()], self::cases());
    }
}
