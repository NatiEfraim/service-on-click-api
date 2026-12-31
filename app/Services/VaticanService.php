<?php

namespace App\Services;

use App\Enums\HttpStatusCodeEnum;
use App\Models\Rank;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VaticanService
{
    private const USER_COLUMNS = 'firstName,surname,personalId,phoneNumber,population,rank,unit,division,branch,section';

    private const UNIT_USER_COLUMNS = 'personalNumber,firstName,surname,personalId,phoneNumber,rank';

    private const MAX_PAGES = 1000;

    private ?string $accessToken = null;

    public function isConfigured(): bool
    {
        return filled(config('services.vatican.url')) && filled(config('services.vatican.token'));
    }

    public function units(): HttpStatusCodeEnum|array
    {
        $result = $this->request('/api/units');

        if ($result instanceof HttpStatusCodeEnum) {
            return $result;
        }

        $units = [];

        foreach ($this->rows($result) as $row) {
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

            $lastPage = is_array($result) ? ($result['last_page'] ?? ($result['meta']['last_page'] ?? ($result['totalPages'] ?? null))) : null;

            if (is_numeric($lastPage) && $page >= (int) $lastPage) {
                return $people;
            }
        }

        Log::error("Vatican: unit {$vaticanUnitId} still had people after " . self::MAX_PAGES . ' pages; the sync stopped.');

        return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
    }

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

    private function rankOf(mixed $rank): ?array
    {
        $id = is_array($rank) ? $this->text($rank['value'] ?? ($rank['id'] ?? null)) : null;
        $name = is_array($rank) ? $this->text($rank['name'] ?? ($rank['label'] ?? null)) : $this->text($rank);

        return $id === null && $name === null ? null : ['vatican_id' => $id, 'name' => $name];
    }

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

        return collect($result)->first(fn (mixed $row): bool => is_array($row) && Rank::isLeading($this->rankOf($row['rank'] ?? null))) ?? $result[0];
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
            'rank_vatican_id' => $this->rankOf($row['rank'] ?? null)['vatican_id'] ?? null,
            'phone' => PhoneNumber::normalize($row['phone_number'] ?? ($row['phoneNumber'] ?? null)),
            'population' => $this->nameOf($row['population'] ?? null),
            'unit' => $this->nameOf($row['unit'] ?? null),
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

    private function text(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
