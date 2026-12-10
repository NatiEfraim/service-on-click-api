<?php

namespace App\Support;

use App\Enums\BookingTypeEnum;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * What the requester is told about the attachments of a form, and the blank form they download before scanning it
 * back in. The file lives in the bucket under a per-type key, replaced through the management screen; the note is
 * fixed text the product owner dictated.
 */
final class AttachmentGuidance
{
    /** מתן סיווג ביטחוני (14): the scanning instructions that come with שאלון לזימון תחקיר ביטחוני. */
    private const CLEARANCE_GRANT_NOTE = [
        'יש לסרוק את שלושת העמודים כקובץ PDF מאוחד.',
        'המועמד נדרש למלא ולחתום בכתב ידו בלבד.',
        'יש למלא את הפרטים גם בראש העמודים.',
        'לא לחתום באימות החתימה.',
    ];

    /** @return array<int, string> The lines shown above the file picker; empty when the type has no note. */
    public static function noteFor(int $bookingTypeId): array
    {
        return match ($bookingTypeId) {
            BookingTypeEnum::CLEARANCE_GRANT_BOOKING->getBookingTypeId() => self::CLEARANCE_GRANT_NOTE,
            default => [],
        };
    }

    /** Whether the requester must attach at least one file; never true for a type that takes no attachments. */
    public static function isRequiredFor(int $bookingTypeId): bool
    {
        return BookingTypeEnum::allowsRequesterAttachments($bookingTypeId)
            && (bool) (BookingTypeEnum::getBookingTypeRecord($bookingTypeId)?->requires_attachment ?? false);
    }

    /** Where the blank form of the type is kept in the bucket. */
    public static function templateKey(int $bookingTypeId): string
    {
        return "form-templates/{$bookingTypeId}.pdf";
    }

    /** The path the browser downloads the blank form from, or null when no file was uploaded for the type. */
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
