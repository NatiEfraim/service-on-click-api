<?php

namespace App\Services;

use App\Enums\HttpStatusCodeEnum;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Vatican, the people registry, looked up by PERSONAL NUMBER (מספר אישי) - its only key. One request shape for every
 * caller (the ADFS login, the person-lookup of the infosec/ICT forms, the users screen): the systems login buys an
 * access token, then the person is fetched with the fixed column list below. The rank, population and the org
 * placement (unit, division, branch, section) each arrive as an OBJECT whose display name sits in its "name"
 * (seen live, 2026-12-02). classification is NOT asked for: the current token lacks the view-users-classifications
 * scope, and Vatican 403s the whole request if any one column is forbidden.
 */
class VaticanService
{
    /**
     * The columns every lookup asks for; the response names them in snake_case (firstName -> first_name). Every column
     * here must be covered by the token's scopes - one forbidden column makes Vatican 403 the entire request.
     */
    private const USER_COLUMNS = 'firstName,surname,personalId,phoneNumber,population,rank,unit,division,branch,section';

    /**
     * Fetch a single person from Vatican by their personal number - the raw row. NOT_FOUND when Vatican does not
     * know the number, INTERNAL_SERVER_ERROR when it could not be asked.
     *
     * @return HttpStatusCodeEnum|array<string, mixed>
     */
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

    /**
     * The person shaped for the app: the keys the forms autofill and the users table holds. The rank, population and
     * the org placement are each the object's name; the phone is offered to forms that ask for one. Everything missing
     * is null - the screens then ask the person to type it.
     *
     * @return HttpStatusCodeEnum|array{personal_number: string, personal_id: ?string, full_name: ?string, first_name: ?string, surname: ?string, rank: ?string, phone: ?string, population: ?string, unit: ?string, department: ?string, branch: ?string, section: ?string}
     */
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
            // The number the caller asked by: Vatican answered the /api/users/{personalNumber} of this very number.
            'personal_number' => $this->text($row['personal_number'] ?? ($row['personalNumber'] ?? null)) ?? $personalNumber,
            'personal_id' => UserService::normalizePersonalId($row['personal_id'] ?? ($row['personalId'] ?? null)),
            'full_name' => $parts === [] ? null : implode(' ', $parts),
            // The two halves as Vatican keeps them, for forms that hold them apart (the clearance grant, פתיחת משתמש).
            'first_name' => $firstName,
            'surname' => $surname,
            // The rank arrives as an object whose display name sits in its "name" (seen live, 2026-12-02).
            'rank' => $this->nameOf($row['rank'] ?? null),
            'phone' => $this->text($row['phone_number'] ?? ($row['phoneNumber'] ?? null)),
            // The service population (קבע/חובה/פטור/מילואים/אע"צ), for forms whose choice fields it prefills; an
            // object like the rank, taken by its name.
            'population' => $this->nameOf($row['population'] ?? null),
            // The org placement, each an object taken by its name: the unit (יחידה), its department - Vatican's
            // "division" (מחלקה) - the branch (ענף) and the section (מדור). Prefill the matching form fields.
            'unit' => $this->nameOf($row['unit'] ?? null),
            'department' => $this->nameOf($row['division'] ?? null),
            'branch' => $this->nameOf($row['branch'] ?? null),
            'section' => $this->nameOf($row['section'] ?? null),
        ];
    }

    /** A Vatican value that may arrive as an object: its "name", or the value itself when it is already a string. */
    private function nameOf(mixed $value): ?string
    {
        return $this->text(is_array($value) ? ($value['name'] ?? null) : $value);
    }

    /**
     * One Vatican request: the systems login buys the access token, then the endpoint is called with it. Short
     * timeouts, so a stuck Vatican never hangs a login or a form. NOT_FOUND only when the person endpoint answers
     * 404; every other failure (refused, unreachable, no token) is INTERNAL_SERVER_ERROR.
     */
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
