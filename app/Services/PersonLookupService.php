<?php

namespace App\Services;

use App\Enums\HttpStatusCodeEnum;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class PersonLookupService
{
    public const SOURCE_LOCAL = 'local';
    public const SOURCE_VATICAN = 'vatican';

    public const PERSONAL_NUMBER_REGEX = '/^\d{5,9}$/';
    public const PERSONAL_NUMBER_ERROR = 'מספר אישי חייב להכיל 5 עד 9 ספרות';

    public function __construct(private readonly VaticanService $vatican)
    {
    }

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
                        'rank' => $person['rank'],
                        'phone' => $person['phone'] ?? ($local === null || blank($local->phone) ? null : (string) $local->phone),
                        'service_type' => $person['population'] ?? null,
                        'unit' => $person['unit'] ?? null,
                        'department' => $person['department'] ?? null,
                        'branch' => $person['branch'] ?? null,
                        'section' => $person['section'] ?? null,
                        'requested_level' => null,
                    ],
                ];
            }

            $vaticanDown = $person !== HttpStatusCodeEnum::NOT_FOUND;
        }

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

    private function none(): array
    {
        return ['found' => false, 'available' => true, 'source' => null, 'person' => null];
    }

    private function vaticanConfigured(): bool
    {
        return filled(config('services.vatican.url')) && filled(config('services.vatican.token'));
    }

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
