<?php

namespace App\Support;

use App\Enums\BookingTypeEnum;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

final class AttachmentGuidance
{
    private const CLEARANCE_GRANT_NOTE = [
        'יש לסרוק את שלושת העמודים כקובץ PDF מאוחד.',
        'המועמד נדרש למלא ולחתום בכתב ידו בלבד.',
        'יש למלא את הפרטים גם בראש העמודים.',
        'לא לחתום באימות החתימה.',
    ];

    public static function noteFor(int $bookingTypeId): array
    {
        return match ($bookingTypeId) {
            BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId() => self::CLEARANCE_GRANT_NOTE,
            default => [],
        };
    }

    public static function isRequiredFor(int $bookingTypeId): bool
    {
        return BookingTypeEnum::allowsRequesterAttachments($bookingTypeId)
            && (bool) (BookingTypeEnum::getBookingTypeRecord($bookingTypeId)?->requires_attachment ?? false);
    }

    public static function templateKey(int $bookingTypeId): string
    {
        return "form-templates/{$bookingTypeId}.pdf";
    }

    public static function templateUrlFor(int $bookingTypeId): ?string
    {
        return self::hasTemplate($bookingTypeId) ? "/api/requester/form-template/{$bookingTypeId}" : null;
    }

    public static function hasTemplate(int $bookingTypeId): bool
    {
        try {
            return Storage::disk(config('filesystems.storage_service'))->exists(self::templateKey($bookingTypeId));
        } catch (\Throwable $e) {
            Log::warning('AttachmentGuidance: storage unreachable while looking for a form template: ' . $e->getMessage());

            return false;
        }
    }
}
