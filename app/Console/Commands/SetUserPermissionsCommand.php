<?php

namespace App\Console\Commands;

use App\Enums\RoleEnum;
use App\Models\BookingType;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Token;
use Spatie\Permission\PermissionRegistrar;

/**
 * Local testing: shows or replaces one user's role and the booking types it covers, to see the app as that kind of user.
 * Without a personal number it acts on the user whose API token was used last (the one logged in to the app).
 */
class SetUserPermissionsCommand extends Command
{
    protected $signature = 'users:permissions
        {personal_number? : The user to change; default: the user logged in last}
        {--role= : super_admin, admin, approver, vice_approver, user or transportation_control_officer; default: keep the current role}
        {--types= : Booking type ids the role covers, comma-separated (e.g. 1,3), or "all"}';

    protected $description = 'Local testing: show or set the role and booking types of a user (default: the one logged in)';

    public function handle(): int
    {
        if (!app()->environment(['local', 'testing'])) {
            $this->error('users:permissions runs only on the local and testing environments.');

            return self::FAILURE;
        }

        $user = $this->findUser();

        if (!$user) {
            return self::FAILURE;
        }

        $roleOption = $this->option('role');
        $typesOption = $this->option('types');

        if ($roleOption === null && $typesOption === null) {
            $this->show($user);

            return self::SUCCESS;
        }

        $role = $roleOption !== null ? RoleEnum::fromSpatieRole(trim($roleOption)) : $this->currentRole($user);

        if (!$role) {
            $this->error($roleOption !== null ? "Unknown role \"{$roleOption}\"." : 'The user has no role; pass --role.');

            return self::FAILURE;
        }

        $allTypeIds = BookingType::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $typeIds = $typesOption === null ? $this->currentTypeIds($user) : $this->parseTypes($typesOption, $allTypeIds);

        if ($typeIds === null) {
            return self::FAILURE;
        }

        // The super admin covers everything through the role; the other roles work per booking type.
        $permissions = $role === RoleEnum::SUPER_ADMIN
            ? []
            : array_map(fn (int $id): string => $role->toPermissionEnumForBookingType($id)->keyForId($id), $typeIds);

        DB::transaction(function () use ($user, $role, $permissions): void {
            $user->syncRoles([$role->toSpatieRoleName()]);
            $user->syncPermissions($permissions);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info('Saved. Refresh the app (F5) to see it.');
        $this->show($user->fresh());

        return self::SUCCESS;
    }

    private function findUser(): ?User
    {
        $personalNumber = $this->argument('personal_number');

        if ($personalNumber !== null) {
            $user = User::query()->where('personal_number', $personalNumber)->first();

            if (!$user) {
                $this->error("No user with personal number {$personalNumber}.");
            }

            return $user;
        }

        // A login revokes the user's earlier Passport tokens, so the newest live token is the last login.
        $userId = Token::query()->where('revoked', false)->latest('created_at')->value('user_id');

        $user = $userId ? User::query()->find($userId) : null;

        if (!$user) {
            $this->error('Nobody has logged in yet; pass a personal number.');
        }

        return $user;
    }

    /** @return array<int, int>|null */
    private function parseTypes(string $raw, array $allTypeIds): ?array
    {
        if (trim($raw) === 'all') {
            return $allTypeIds;
        }

        $ids = array_values(array_unique(array_map('intval', array_filter(array_map('trim', explode(',', $raw)), fn (string $part): bool => $part !== ''))));
        $unknown = array_diff($ids, $allTypeIds);

        if ($unknown !== []) {
            $this->error('Unknown booking type ids: ' . implode(', ', $unknown) . '. Run the command without options to list them.');

            return null;
        }

        return $ids;
    }

    private function currentRole(User $user): ?RoleEnum
    {
        $name = $user->getRoleNames()->first();

        return $name ? RoleEnum::fromSpatieRole($name) : null;
    }

    /** @return array<int, int> */
    private function currentTypeIds(User $user): array
    {
        return $user->getPermissionNames()
            ->map(fn (string $name): ?int => \App\Enums\PermissionEnum::parsePermissionName($name)['booking_type_id'] ?? null)
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function show(User $user): void
    {
        $role = $this->currentRole($user);
        $mine = $this->currentTypeIds($user);

        $this->line("User: {$user->full_name} ({$user->personal_number})");
        $this->line('Role: ' . ($role ? "{$role->toSpatieRoleName()} ({$role->getPermissionDisplayName()})" : 'none'));
        $this->table(
            ['id', 'booking type', 'has it'],
            BookingType::query()->orderBy('id')->get(['id', 'display_name'])
                ->map(fn (BookingType $type): array => [$type->id, $type->display_name, $role === RoleEnum::SUPER_ADMIN || in_array((int) $type->id, $mine, true) ? 'yes' : ''])
                ->all()
        );
    }
}
