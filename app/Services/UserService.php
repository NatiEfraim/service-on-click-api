<?php

namespace App\Services;

use App\Enums\AdfsColumnsEnum;
use App\Enums\BookingTypeEnum;
use App\Enums\HttpStatusCodeEnum;
use App\Enums\PaginationEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Resources\CurrentUserResource;
use App\Http\Resources\UserResource;
use App\Models\BookingTypeHasRole;
use App\Models\UnitHasBookingType;
use App\Models\User;
use App\Traits\GrantsIctRequesterPermissions;
use Spatie\Permission\Models\Permission;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ResponseException;
use Illuminate\Support\Str;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UserService
{
    use GrantsIctRequesterPermissions;

    const MIN_LEN = 1;
    const MAX_LEN = 9;

    public function __construct(private readonly StorageService $storageService) {}

    /** The authenticated user: name, personal number and role labels (CurrentUserResource). */
    public function user(): mixed
    {
        try {
            $user = User::where('id', Auth::id())->where('is_deleted', false)->with('roles')->first();

            if (is_null($user)) {
                return HttpStatusCodeEnum::NOT_FOUND;
            }

            return new CurrentUserResource($user);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** Paginates users, optionally by personal number / personal id prefix or full-name prefix. */
    public function index(?string $identifier = null): mixed
    {
        try {
            $query = User::with(['roles', 'permissions', 'unit', 'department'])->where('is_deleted', false);

            // Nobody sees a super admin here and an admin sees no admin; an admin sees their own unit's people only (assertMayManage), the super admin every unit.
            /** @var User $actor Auth::user() is typed as the Authenticatable contract, which has no hasRole(). */
            $actor = Auth::user();
            $query->manageableBy($actor);

            if (!$actor->hasRole(RoleEnum::SUPER_ADMIN->toSpatieRoleName())) {
                $query->where('unit_id', $actor->unit_id);
            }

            if (!is_null($identifier)) {
                $identifier = str_replace(' ', '', $identifier);

                if (ctype_digit($identifier)) {
                    if (strlen($identifier) < self::MIN_LEN || strlen($identifier) > self::MAX_LEN) {
                        return HttpStatusCodeEnum::UNPROCESSABLE_ENTITY;
                    }

                    $query->where(function ($q) use ($identifier) {
                        $q->where('personal_number', 'like', $identifier . '%')
                            ->orWhere('personal_id', 'like', $identifier . '%');
                    });
                } else {
                    $query->whereRaw("REPLACE(full_name, ' ', '') LIKE ?", [$identifier . '%']);
                }
            }

            return UserResource::collection($query->paginate(PaginationEnum::PER_PAGE->value));
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /**
     * Creates a user: the plain user role and, with it, the permission to open a request of every type their unit offers to a plain user
     * (grantRequesterPermissions) - a person made here could open nothing otherwise. @param array $data personal_number, full_name, phone, unit_id, department_id (optional)
     */
    public function store(array $data): mixed
    {
        try {
            $user = DB::transaction(function () use ($data): User {
                $user = User::create([
                    'personal_number' => $data['personal_number'],
                    'full_name' => $data['full_name'],
                    'phone' => $data['phone'] ?? null,
                    'unit_id' => $data['unit_id'] ?? null,
                    'department_id' => $data['department_id'] ?? null,
                    'is_deleted' => false,
                ]);

                $user->assignRole(RoleEnum::USER->value);
                $granted = $this->grantRequesterPermissions($user);

                app(AuditService::class)->record([
                    'action' => 'user.create',
                    'entity_type' => 'user',
                    'entity_id' => $user->actorId(),
                    'unit_id' => $user->unit_id,
                    'after' => [...$user->only(['personal_number', 'full_name', 'unit_id', 'department_id']), 'role' => RoleEnum::USER->toSpatieRoleName(), 'permissions' => $granted],
                ], Auth::user());

                return $user;
            });

            $user->load(['roles', 'permissions', 'unit', 'department']);

            return new UserResource($user);
        } catch (\Exception $e) {
            Log::error($e->getMessage());
            $this->storageService->logToS3();
            return HttpStatusCodeEnum::INTERNAL_SERVER_ERROR;
        }
    }

    /** The user of a login; with several matching personal numbers the highest role wins (a deleted user only if nothing else matches). */
    public function findForLogin(array $personalNumbers): ?User
    {
        $priority = [
            RoleEnum::SUPER_ADMIN->toSpatieRoleName() => 0,
            RoleEnum::ADMIN->toSpatieRoleName() => 1,
            RoleEnum::APPROVER->toSpatieRoleName() => 2,
            RoleEnum::VICE_APPROVER->toSpatieRoleName() => 3,
            RoleEnum::USER->toSpatieRoleName() => 4,
        ];

        return User::whereIn('personal_number', array_values(array_unique(array_filter($personalNumbers))))
            ->with('roles')
            ->get()
            ->sortBy(fn ($user) => [
                (int) $user->is_deleted,
                $user->roles->map(fn ($role) => $priority[$role->name] ?? 5)->min() ?? 5,
            ])
            ->first();
    }

    /**
     * The user of an ADFS login, from the database only (nobody is created). Found by personal number, else by the ID number Vatican holds
     * for it; whatever the row lacks (personal number, ID number, full name) is filled in from Vatican, so a bare row the mobile app
     * created from an ID number alone becomes the full person instead of a duplicate.
     * @param ?string $usernameNumber the number the ADFS user name ends with (ARMY\c9810738)
     */
    public function findForAdfsLogin(string $personalNumber, ?string $usernameNumber = null): ?User
    {
        $user = $this->findForLogin([$personalNumber, $usernameNumber]);

        // Vatican is asked only when it can matter: no row has this personal number, or the row lacks an ID number or a name.
        $vatican = is_null($user) || is_null($user->personal_id) || blank($user->full_name) ? $this->getUserFromVatican($personalNumber) : null;

        if (is_null($user) && !is_null($vatican['personal_id'] ?? null)) {
            $user = User::where('personal_id', $vatican['personal_id'])->first();
        }

        if ($user && $vatican) {
            $this->fillMissingDetails($user, $vatican);
        }


        if ($user) {
            $this->ensureIctRequesterPermissions($user);
        }

        return $user;
    }

    /**
     * Fills in what the row lacks from Vatican, never overwriting a value the row has. The personal/ID number is skipped when another row
     * holds it (both columns are unique).
     * @param array{personal_number: string, personal_id: ?string, full_name: ?string} $vatican
     */
    private function fillMissingDetails(User $user, array $vatican): void
    {
        $fromVatican = [
            'personal_number' => preg_match('/^\d{7,8}$/', $vatican['personal_number']) === 1 ? $vatican['personal_number'] : null,
            'personal_id' => $vatican['personal_id'],
            'full_name' => $vatican['full_name'],
        ];

        foreach ($fromVatican as $column => $value) {
            if (!blank($user->{$column}) || blank($value)) {
                continue;
            }

            if ($column !== 'full_name' && User::where($column, $value)->exists()) {
                Log::warning("Login: the {$column} Vatican gave for user {$user->id} belongs to another user, so it was not filled in.");
                continue;
            }

            $user->{$column} = $value;
        }

        if ($user->isDirty()) {
            $user->save();
        }
    }

    /**
     * Gives a person with no role the plain user role (e.g. after their last manager role was removed) so they still see their own bookings,
     * with the permissions that role needs to open a request (grantRequesterPermissions). A person who already has a role is left as they are:
     * what an admin took away from them stays taken away.
     */
    public function ensureUserRole(User $user): void
    {
        if ($user->roles()->doesntExist()) {
            $user->assignRole(RoleEnum::USER->value);
            $this->grantRequesterPermissions($user);
        }
    }

    /**
     * The booking types of the unit whose requester is the plain user: the unit offers the type and the type has the user role - every
     * type but the clearance grant, whose requester is the קב"ט. These are the types user_{id} is granted for.
     * @return array<int, int>
     */
    public function requesterBookingTypeIdsOfUnit(?int $unitId): array
    {
        if ($unitId === null) {
            return [];
        }

        return BookingTypeHasRole::query()
            ->where('role_id', RoleEnum::USER->value)
            ->whereIn('booking_type_id', UnitHasBookingType::query()->where('unit_id', $unitId)->select('booking_type_id'))
            ->orderBy('booking_type_id')
            ->pluck('booking_type_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * What a person with the user role needs to open a request: user_{id} for every booking type of their unit whose requester is the plain
     * user (requesterBookingTypeIdsOfUnit). Without it the requester screen is empty - no role carries permissions of its own. A permission
     * the person has already is left alone. Runs in the caller's transaction; the mobile app hears of the change through the users file.
     * @return array<int, string> the permission names granted now
     */
    public function grantRequesterPermissions(User $user): array
    {
        $typeIds = $this->requesterBookingTypeIdsOfUnit($user->unit_id === null ? null : (int) $user->unit_id);

        if ($typeIds === []) {
            return [];
        }

        $owned = $user->getAllPermissions()->pluck('name')->all();
        $permissions = Permission::query()
            ->whereIn('name', array_map(fn (int $id): string => PermissionEnum::USER->keyForId($id), $typeIds))
            ->whereNotIn('name', $owned)
            ->get();

        if ($permissions->isEmpty()) {
            return [];
        }

        $user->givePermissionTo($permissions);

        // The mobile app knows the plain user's types (not the web-only infosec / ICT ones): it hears of the change only when it concerns it.
        if (collect($typeIds)->contains(fn (int $id): bool => !BookingTypeEnum::isWebOnlyId($id))) {
            $user->markRolesChanged();
        }

        return $permissions->pluck('name')->sort()->values()->all();
    }

    /** Public entry-point for a Vatican lookup by personal number; null when unknown or unreachable. @return ?array{personal_number: string, personal_id: ?string, full_name: ?string, first_name: ?string, surname: ?string, rank: ?string} */
    public function lookupFromVatican(string $personalNumber): ?array
    {
        return $this->getUserFromVatican($personalNumber);
    }

    /** Looks a person up in Vatican for their ID number, name and (when a column is configured) rank; null when unknown or unreachable. @return ?array{personal_number: string, personal_id: ?string, full_name: ?string, first_name: ?string, surname: ?string, rank: ?string} */
    private function getUserFromVatican(string $personalNumber): ?array
    {
        try {
            $client = app(Client::class);
            $vaticanUrl = config('services.vatican.url');
            $vaticanToken = config('services.vatican.token');

            // The rank column is asked for only when its Vatican name is known (VATICAN_RANK_COLUMN): an unknown column
            // must never risk the whole lookup, and without one the rank simply comes back null - the form then asks
            // the person to type it.
            $rankColumn = trim((string) config('services.vatican.rank_column', ''));

            $queryParams = [
                'columns' => implode(',', array_filter([
                    AdfsColumnsEnum::PERSONAL_NUMBER->value,
                    AdfsColumnsEnum::PERSONAL_ID->value,
                    AdfsColumnsEnum::FIRST_NAME->value,
                    AdfsColumnsEnum::SURNAME->value,
                    $rankColumn !== '' ? $rankColumn : null,
                ])),
            ];

            $response = $client->post(
                $vaticanUrl . "/api/systems/login",
                [
                    'verify' => false,
                    'headers' => [
                        'Accept' => 'application/json',
                    ],
                    'json' => [
                        'token' => $vaticanToken,
                    ]
                ]
            );
            $loginToVatican = json_decode($response->getBody()->getContents(), true);
            $vaticanAccessToken = $loginToVatican['access_token'];

            $response = $client->get(
                $vaticanUrl . "/api/users/" . rawurlencode($personalNumber),
                [
                    'verify' => false,
                    'query' => $queryParams,
                    'headers' => [
                        'Authorization' => 'Bearer ' . $vaticanAccessToken,
                    ],
                ]
            );

            $userFromVatican = json_decode($response->getBody(), true);
            if (is_array($userFromVatican) && array_is_list($userFromVatican)) {
                $userFromVatican = $userFromVatican[0] ?? null;
            }
            if (empty($userFromVatican['personal_number'])) {
                return null;
            }

            $firstName = is_string($userFromVatican['first_name'] ?? null) ? trim($userFromVatican['first_name']) : null;
            $surname = is_string($userFromVatican['surname'] ?? null) ? trim($userFromVatican['surname']) : null;
            // The response names a requested column in snake_case (personalNumber -> personal_number), the rank too.
            $rank = $rankColumn === '' ? null : ($userFromVatican[Str::snake($rankColumn)] ?? null);
            $rank = is_string($rank) ? trim($rank) : null;

            return [
                'personal_number' => (string) $userFromVatican['personal_number'],
                'personal_id' => $this->normalizePersonalId($userFromVatican['personal_id'] ?? null),
                'full_name' => $this->fullName($firstName, $surname),
                // The two halves as Vatican keeps them, for forms that hold them apart (the clearance grant).
                'first_name' => $firstName === '' ? null : $firstName,
                'surname' => $surname === '' ? null : $surname,
                'rank' => $rank === '' || $rank === null ? null : $rank,
            ];
        } catch (ResponseException $e) {
            if ($e->getResponse()->getStatusCode() !== 404) {
                Log::error('Vatican lookup failed: ' . $e->getMessage());
            }
            return null;
        } catch (\Exception $e) {
            Log::error('Vatican lookup failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * The user id of every ID number given, in one query. An unknown person gets a bare row (ID number and the booking's unit), because the mobile
     * app's people arrive only through bookings and logs. Throws on a database error so a queued job retries.
     * @param array<string, ?int> $unitIdByPersonalId normalized ID number => unit id @return array<string, int> ID number => user id
     */
    public function idsByPersonalId(array $unitIdByPersonalId): array
    {
        if ($unitIdByPersonalId === []) {
            return [];
        }

        $userIds = User::whereIn('personal_id', array_map('strval', array_keys($unitIdByPersonalId)))
            ->pluck('id', 'personal_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($unitIdByPersonalId as $personalId => $unitId) {
            $personalId = (string) $personalId;

            if (isset($userIds[$personalId])) {
                continue;
            }

            try {
                $userIds[$personalId] = User::create([
                    'personal_id' => $personalId,
                    'unit_id' => $unitId,
                    'is_deleted' => false,
                ])->id;
            } catch (UniqueConstraintViolationException) {
                // Another job saved this person a moment ago.
                $userIds[$personalId] = (int) User::where('personal_id', $personalId)->value('id');
            }
        }

        return $userIds;
    }

    /** First name and surname as one name; null when Vatican gave neither. */
    private function fullName(mixed $firstName, mixed $surname): ?string
    {
        $parts = array_filter([$firstName, $surname], fn ($part) => is_string($part) && trim($part) !== '');

        return $parts === [] ? null : implode(' ', array_map('trim', $parts));
    }

    /** An ID number as stored: nine digits with leading zeros; null for anything else (empty, too long, not digits, all zeros). @return ?string */
    public static function normalizePersonalId(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $digits = trim((string) $value);

        if (preg_match('/^\d{1,9}$/', $digits) !== 1 || trim($digits, '0') === '') {
            return null;
        }

        return str_pad($digits, 9, '0', STR_PAD_LEFT);
    }
}
