<?php

namespace App\Services;

use App\Enums\HttpStatusCodeEnum;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VaticanService
{
    private const USER_COLUMNS = 'firstName,surname,personalId,phoneNumber,population,rank,unit,division,branch,section';

    public function getUser(string $personalNumber): HttpStatusCodeEnum|array
    {
        $result = $this->request('/api/users/' . rawurlencode($personalNumber) . '?columns=' . self::USER_COLUMNS);

        if ($result instanceof HttpStatusCodeEnum) {
            return $result;
        }

        if (!is_array($result) || !is_array($result[0] ?? null)) {
            return HttpStatusCodeEnum::NOT_FOUND;
        }

        return $result[0];
    }

    public function person(string $personalNumber): HttpStatusCodeEnum|array
    {
        $row = $this->getUser($personalNumber);

        if ($row instanceof HttpStatusCodeEnum) {
            return $row;
        }

        $firstName = $this->text($row['first_name'] ?? ($row['firstName'] ?? null));
        $surname = $this->text($row['surname'] ?? null);
        $parts = array_filter([$firstName, $surname], fn (?string $part): bool => $part !== null);

        return [
            'personal_number' => $this->text($row['personal_number'] ?? ($row['personalNumber'] ?? null)) ?? $personalNumber,
            'personal_id' => UserService::normalizePersonalId($row['personal_id'] ?? ($row['personalId'] ?? null)),
            'full_name' => $parts === [] ? null : implode(' ', $parts),
            'first_name' => $firstName,
            'surname' => $surname,
            'rank' => $this->nameOf($row['rank'] ?? null),
            // Vatican spells it 053-2157802 or 0532157802; the form gets the plain digits, and nothing at all
            // when the registry holds something that cannot be an Israeli number.
            'phone' => PhoneNumber::normalize($row['phone_number'] ?? ($row['phoneNumber'] ?? null)),
            // object like the rank, taken by its name.
            'population' => $this->nameOf($row['population'] ?? null),
            'unit' => $this->nameOf($row['unit'] ?? null),
            'department' => $this->nameOf($row['division'] ?? null),
            'branch' => $this->nameOf($row['branch'] ?? null),
            'section' => $this->nameOf($row['section'] ?? null),
        ];
    }

    private function nameOf(mixed $value): ?string
    {
        return $this->text(is_array($value) ? ($value['name'] ?? null) : $value);
    }

    private function request(string $endpoint): array|string|HttpStatusCodeEnum
    {
        try {
            $vaticanUrl = config('services.vatican.url');
            $client = Http::withOptions(['verify' => false])
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout(10);

            $authResponse = $client->post("{$vaticanUrl}/api/systems/login", [
                'token' => config('services.vatican.token'),
            ])->throw();

            $accessToken = $authResponse->json('access_token');

            if (is_null($accessToken)) {
                Log::error('Vatican access token is null.');

                return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
            }

            $response = $client->withToken($accessToken)->get($vaticanUrl . $endpoint);

            if ($response->notFound()) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            return $response->throw()->json();
        } catch (RequestException $e) {
            Log::error('Vatican request was refused: ' . $e->getMessage());

            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        } catch (\Exception $e) {
            Log::error('Vatican request failed: ' . $e->getMessage());

            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** A scalar as a trimmed string; null when missing or blank. */
    private function text(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
