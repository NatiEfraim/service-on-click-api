<?php

namespace App\Domain\Workflow;

use App\Domain\Clearance\ClearanceLevel;
use App\Enums\BookingTypeEnum;

/**
 * Decides, once and on the server, whether a new תקשוב request waits for ביטחון מידע before the service desk.
 *
 * Closed by default: a person the registry could not confirm goes to the officer, because the service type would
 * otherwise be the requester's own untested choice. The clearance half of the rule stays off until the registry
 * exposes a classification column (workflow.ict.infosec_gate.clearance_check); until then the service type decides
 * alone, which is exactly what the requirements ask for מילואים and יועץ.
 */
final class InfosecGate
{
    public const REASON_ALWAYS = 'always';
    public const REASON_NOT_VERIFIED = 'person_not_verified';
    public const REASON_SERVICE_TYPE = 'service_type';
    public const REASON_CLEARANCE = 'clearance';
    public const REASON_AUTO = 'auto_approved';

    /**
     * @param array<string, mixed>|null $person the person-lookup result, or null when nobody was found
     * @return array{required: bool, reason: string}
     */
    public static function decide(?BookingTypeEnum $type, ?array $person, ?string $networkName): array
    {
        if ($type === null || !in_array($type, BookingTypeEnum::infosecGatedCases(), true)) {
            return self::auto();
        }

        if ($type === BookingTypeEnum::NETWORK_FOLDERS_BOOKING) {
            return ['required' => true, 'reason' => self::REASON_ALWAYS];
        }

        if ($person === null) {
            return ['required' => true, 'reason' => self::REASON_NOT_VERIFIED];
        }

        $serviceType = trim((string) ($person['service_type'] ?? ''));

        if (!in_array($serviceType, self::autoServiceTypes(), true)) {
            return ['required' => true, 'reason' => self::REASON_SERVICE_TYPE];
        }

        if (!self::clearanceChecked()) {
            return self::auto();
        }

        $needed = config('workflow.ict.infosec_gate.network_clearance.' . trim((string) $networkName));

        if (!ClearanceLevel::satisfies($person['clearance_level'] ?? null, $needed)) {
            return ['required' => true, 'reason' => self::REASON_CLEARANCE];
        }

        return self::auto();
    }

    /** @return array{required: bool, reason: string} */
    private static function auto(): array
    {
        return ['required' => false, 'reason' => self::REASON_AUTO];
    }

    /** @return array<int, string> Vatican population names that may skip the officer. */
    private static function autoServiceTypes(): array
    {
        return array_values(array_filter(array_map(
            fn (mixed $name): string => trim((string) $name),
            (array) config('workflow.ict.infosec_gate.auto_service_types', []),
        )));
    }

    private static function clearanceChecked(): bool
    {
        return (bool) config('workflow.ict.infosec_gate.clearance_check', false);
    }
}
