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

    /** What the nightly user sync needs of each person of a unit (vatican:sync-users). */
    private const UNIT_USER_COLUMNS = 'personalNumber,firstName,surname,personalId,phoneNumber,rank';

    /** A guard against a paging that never ends: far above any unit's head count. */
    private const MAX_PAGES = 1000;

    private ?string $accessToken = null;

    /**
     * Every unit Vatican knows: [['vatican_id' => '123', 'name' => 'חט"ל'], ...]. An item's id may come as `value` or
     * `id` and its name as `name` or `label` (both spellings are read); an item without both is skipped.
     * @return HttpStatusCodeEnum|array<int, array{vatican_id: string, name: string}>
     */
    public function units(): HttpStatusCodeEnum|array
    {
        $result = $this->request('/api/units');

        if ($result instanceof HttpStatusCodeEnum) {
            return $result;
        }

        $units = [];

        foreach ($this->rows($result) as $row) {
            // A unit Vatican deleted (deleted_at set) is left out: the nightly sync then marks it inactive here.
            if (!is_array($row) || !empty($row['deleted_at'] ?? ($row['deletedAt'] ?? null))) {
                continue;
            }

            $id = $this->text($row['value'] ?? ($row['id'] ?? null));
            $name = $this->text($row['name'] ?? ($row['label'] ?? null));

            if ($id !== null && $name !== null) {
                $units[] = ['vatican_id' => $id, 'name' => $name];
            }
        }

        return $units;
    }

    /**
     * Every rank Vatican knows (GET /api/ranks, one list): [['vatican_id' => '1', 'name' => 'טוראי', 'sap_id' => '91'], ...].
     * Read like the units: the id as `value` or `id`, the name as `name` or `label`, a rank Vatican deleted (deleted_at
     * set) left out. Only the id is a must - a rank without a name or a sap_id comes with null there. An id listed twice
     * counts once (the first).
     * @return HttpStatusCodeEnum|array<int, array{vatican_id: string, name: ?string, sap_id: ?string}>
     */
    public function ranks(): HttpStatusCodeEnum|array
    {
        $result = $this->request('/api/ranks');

        if ($result instanceof HttpStatusCodeEnum) {
            return $result;
        }

        $ranks = [];

        foreach ($this->rows($result) as $row) {
            if (!is_array($row) || !empty($row['deleted_at'] ?? ($row['deletedAt'] ?? null))) {
                continue;
            }

            $id = $this->text($row['value'] ?? ($row['id'] ?? null));

            if ($id === null || isset($ranks[$id])) {
                continue;
            }

            $ranks[$id] = [
                'vatican_id' => $id,
                'name' => $this->text($row['name'] ?? ($row['label'] ?? null)),
                'sap_id' => $this->text($row['sap_id'] ?? ($row['sapId'] ?? null)),
            ];
        }

        return array_values($ranks);
    }

    /**
     * Every person of a Vatican unit, all pages: [['personal_number', 'personal_id', 'full_name', 'phone', 'rank'], ...],
     * rank as rankOf() gives it.
     * Fails as a whole (an HttpStatusCodeEnum) when any page fails, so a half-read unit is never taken for the whole of it.
     * @return HttpStatusCodeEnum|array<int, array{personal_number: ?string, personal_id: ?string, full_name: ?string, phone: ?string, rank: ?array{vatican_id: ?string, name: ?string}}>
     */
    public function unitUsers(string $vaticanUnitId): HttpStatusCodeEnum|array
    {
        $people = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $result = $this->request('/api/users?' . http_build_query([
                'unitId' => $vaticanUnitId,
                'columns' => self::UNIT_USER_COLUMNS,
                'page' => $page,
            ]));

            if ($result instanceof HttpStatusCodeEnum) {
                // A unit with nobody in it may answer 404 on its first page: that is an empty unit, not a failure.
                return $result === HttpStatusCodeEnum::NOT_FOUND && $page > 1 ? $people : $result;
            }

            $rows = $this->rows($result);

            if ($rows === []) {
                return $people;
            }

            foreach ($rows as $row) {
                if (is_array($row)) {
                    $people[] = $this->personRow($row);
                }
            }

            // The last page, when Vatican says how many there are.
            $lastPage = is_array($result) ? ($result['last_page'] ?? ($result['meta']['last_page'] ?? ($result['totalPages'] ?? null))) : null;

            if (is_numeric($lastPage) && $page >= (int) $lastPage) {
                return $people;
            }
        }

        Log::error("Vatican: unit {$vaticanUnitId} still had people after " . self::MAX_PAGES . ' pages; the sync stopped.');

        return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
    }

    /** @return array{personal_number: ?string, personal_id: ?string, full_name: ?string, phone: ?string, rank: ?array{vatican_id: ?string, name: ?string}} */
    private function personRow(array $row): array
    {
        $firstName = $this->text($row['first_name'] ?? ($row['firstName'] ?? null));
        $surname = $this->text($row['surname'] ?? null);
        $parts = array_filter([$firstName, $surname], fn (?string $part): bool => $part !== null);

        return [
            'personal_number' => $this->text($row['personal_number'] ?? ($row['personalNumber'] ?? null)),
            'personal_id' => UserService::normalizePersonalId($row['personal_id'] ?? ($row['personalId'] ?? null)),
            'full_name' => $parts === [] ? null : implode(' ', $parts),
            'phone' => PhoneNumber::normalize($row['phone_number'] ?? ($row['phoneNumber'] ?? null)),
            'rank' => $this->rankOf($row['rank'] ?? null),
        ];
    }

    /**
     * A person's rank as Vatican gives it - an object: its id (as `value` or `id`, like the rank list) and its name; a
     * bare name is read too. Null when Vatican gives none.
     * @return ?array{vatican_id: ?string, name: ?string}
     */
    private function rankOf(mixed $rank): ?array
    {
        $id = is_array($rank) ? $this->text($rank['value'] ?? ($rank['id'] ?? null)) : null;
        $name = is_array($rank) ? $this->text($rank['name'] ?? ($rank['label'] ?? null)) : $this->text($rank);

        return $id === null && $name === null ? null : ['vatican_id' => $id, 'name' => $name];
    }

    /** The rows of an answer: a plain list, or the list under `data` / `items`. */
    private function rows(mixed $result): array
    {
        if (!is_array($result)) {
            return [];
        }

        if (array_is_list($result)) {
            return $result;
        }

        foreach (['data', 'items', 'results'] as $key) {
            if (is_array($result[$key] ?? null) && array_is_list($result[$key])) {
                return $result[$key];
            }
        }

        return [];
    }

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
            // The unit's id on Vatican's list (as `value` or `id`, like a rank): how the web console finds it here.
            'unit_vatican_id' => $this->rankOf($row['unit'] ?? null)['vatican_id'] ?? null,
            'department' => $this->nameOf($row['division'] ?? null),
            'branch' => $this->nameOf($row['branch'] ?? null),
            'section' => $this->nameOf($row['section'] ?? null),
        ];
    }

    private function nameOf(mixed $value): ?string
    {
        return $this->text(is_array($value) ? ($value['name'] ?? null) : $value);
    }

    private function client()
    {
        return Http::withOptions(['verify' => false])
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10);
    }

    /** Logs in once per instance (a sync reads many pages); `$fresh` logs in again, for a token that ran out. */
    private function accessToken(bool $fresh = false): ?string
    {
        if ($this->accessToken !== null && !$fresh) {
            return $this->accessToken;
        }

        $authResponse = $this->client()->post(config('services.vatican.url') . '/api/systems/login', [
            'token' => config('services.vatican.token'),
        ])->throw();

        return $this->accessToken = $authResponse->json('access_token');
    }

    private function request(string $endpoint): array|string|HttpStatusCodeEnum
    {
        try {
            $vaticanUrl = config('services.vatican.url');
            $accessToken = $this->accessToken();

            if (is_null($accessToken)) {
                Log::error('Vatican access token is null.');

                return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
            }

            $response = $this->client()->withToken($accessToken)->get($vaticanUrl . $endpoint);

            // The token ran out in the middle of a long sync: once more with a new one.
            if ($response->status() === 401 && ($accessToken = $this->accessToken(true)) !== null) {
                $response = $this->client()->withToken($accessToken)->get($vaticanUrl . $endpoint);
            }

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
