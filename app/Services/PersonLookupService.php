<?php

namespace App\Services;

use App\Enums\HttpStatusCodeEnum;
use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * Finds a person's details from a PERSONAL NUMBER (מספר אישי) for forms whose field carries lookup_source = "person"
 * (the clearance grant, the ICT פתיחת משתמש): Vatican first - it is keyed by the personal number, so it knows people
 * the system never met - then the users table for a person Vatican does not know, or when Vatican is not configured
 * (local dev) or cannot be reached. The result keys match form_fields.autofill_key: personal_id, first_name,
 * last_name, rank, phone, service_type, unit, department, branch, section. The rank, service_type and the org
 * placement come from Vatican as each object's name; for a detail Vatican holds none of it is null and the screen
 * asks the person to type it. The phone is offered but never locked (autofill_locked = false on its field).
 * requested_level (רמת סיווג) would come from Vatican's classification, but the current token has no
 * view-users-classifications scope, so it is never fetched and the requester picks the level.
 */
class PersonLookupService
{
    public const SOURCE_LOCAL = 'local';
    public const SOURCE_VATICAN = 'vatican';

    /** What a personal number looks like, here and on the forms' own field rules. */
    public const PERSONAL_NUMBER_REGEX = '/^\d{5,9}$/';
    public const PERSONAL_NUMBER_ERROR = 'מספר אישי חייב להכיל 5 עד 9 ספרות';

    public function __construct(private readonly VaticanService $vatican)
    {
    }

    /**
     * @return array{found: bool, available: bool, source: ?string, person: ?array{personal_id: ?string, first_name: ?string, last_name: ?string, rank: ?string, phone: ?string, service_type: ?string, unit: ?string, department: ?string, branch: ?string, section: ?string, requested_level: ?string}}
     *         available = false when the only source that could know the person could not be reached
     */
    public function byPersonalNumber(string $personalNumber): array
    {
        $personalNumber = trim($personalNumber);

        if (preg_match(self::PERSONAL_NUMBER_REGEX, $personalNumber) !== 1) {
            return $this->none();
        }

        $local = User::query()->where('personal_number', $personalNumber)->where('is_deleted', false)->orderBy('id')->first();
        $vaticanDown = false;

        if ($this->vaticanConfigured()) {
            try {
                $person = $this->vatican->person($personalNumber);
            } catch (\Throwable $e) {
                Log::warning('PersonLookupService: Vatican lookup failed: ' . $e->getMessage());
                $person = HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
            }

            if (is_array($person)) {
                return [
                    'found' => true,
                    'available' => true,
                    'source' => self::SOURCE_VATICAN,
                    'person' => [
                        'personal_id' => $person['personal_id'],
                        'first_name' => $person['first_name'],
                        'last_name' => $person['surname'],
                        // The rank object's name; null for a person Vatican holds no rank for - the form then
                        // tells the requester to type it (the FE's "דרגה לא התקבלה מהוותיקן" line).
                        'rank' => $person['rank'],
                        // Vatican's number when it holds one, else what the users table knows: offered, never locked.
                        'phone' => $person['phone'] ?? ($local === null || blank($local->phone) ? null : (string) $local->phone),
                        // Vatican's values by display NAME: the FE fills the text box, or on a choice field picks the
                        // matching option; null - or a name the field does not offer - leaves it to the requester.
                        'service_type' => $person['population'] ?? null,
                        // The org placement (יחידה / מחלקה / ענף / מדור): filled and locked where the form has the field.
                        'unit' => $person['unit'] ?? null,
                        'department' => $person['department'] ?? null,
                        'branch' => $person['branch'] ?? null,
                        'section' => $person['section'] ?? null,
                        // רמת סיווג comes from Vatican's classification, which this token cannot read: the requester picks it.
                        'requested_level' => null,
                    ],
                ];
            }

            $vaticanDown = $person !== HttpStatusCodeEnum::NOT_FOUND;
        }

        // The users table: a person Vatican does not know (the mobile import and the logins fill it), or the
        // fallback when Vatican is not configured or is down.
        if ($local !== null) {
            [$firstName, $lastName] = $this->splitName($local->full_name);

            return [
                'found' => true,
                'available' => true,
                'source' => self::SOURCE_LOCAL,
                'person' => [
                    'personal_id' => blank($local->personal_id) ? null : (string) $local->personal_id,
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    // Only Vatican holds ranks, service populations and the org placement: the screen asks for them.
                    'rank' => null,
                    'phone' => blank($local->phone) ? null : (string) $local->phone,
                    'service_type' => null,
                    'unit' => null,
                    'department' => null,
                    'branch' => null,
                    'section' => null,
                    'requested_level' => null,
                ],
            ];
        }

        return ['found' => false, 'available' => !$vaticanDown, 'source' => null, 'person' => null];
    }

    /** @return array{found: bool, available: bool, source: ?string, person: ?array} */
    private function none(): array
    {
        return ['found' => false, 'available' => true, 'source' => null, 'person' => null];
    }

    private function vaticanConfigured(): bool
    {
        return filled(config('services.vatican.url')) && filled(config('services.vatican.token'));
    }

    /** A full name split at its last space: everything before it is the first name(s), the last word the family name. @return array{0: ?string, 1: ?string} */
    private function splitName(?string $fullName): array
    {
        $fullName = trim((string) $fullName);

        if ($fullName === '') {
            return [null, null];
        }

        $parts = preg_split('/\s+/u', $fullName) ?: [$fullName];

        if (count($parts) === 1) {
            return [$parts[0], null];
        }

        $lastName = array_pop($parts);

        return [implode(' ', $parts), $lastName];
    }
}
