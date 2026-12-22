<?php

namespace App\Console\Commands;

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\ProdSeeders\RoleAndPermissionSeeder;
use Database\Seeders\TestSeeders\UserSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

class ResetUsersCommand extends Command
{
    protected $signature = 'users:reset
        {--wipe-users : Also delete every user first (cascades to their bookings, logs and comments); needs --force}
        {--force : Confirms --wipe-users}
        {--personalId= : personal_id of a single user to reassign}
        {--role= : Role to assign, by id or by name (3, APPROVER, admin_ict); required with --personalId}
        {--roles : Print every role that can be assigned, and stop}';

    protected $description = 'Local development: rebuild all user role/permission assignments, or reassign a single user with --personalId and --role';

    public function handle(): int
    {
        if ($this->option('roles')) {
            $this->listRoles();

            return self::SUCCESS;
        }

        $personalId = $this->option('personalId');
        $roleValue  = $this->option('role');

        if ($personalId !== null || $roleValue !== null) {
            return $this->resetSingleUser($personalId, $roleValue);
        }

        return $this->resetAll();
    }

    private function resetAll(): int
    {
        $wipeUsers = (bool) $this->option('wipe-users');

        if ($wipeUsers && !$this->option('force')) {
            $this->error('--wipe-users DELETES every user together with their bookings, application logs and comments. Add --force to do it.');

            return self::FAILURE;
        }

        try {
            $tables = config('permission.table_names');

            DB::transaction(function () use ($tables, $wipeUsers): void {
                DB::table($tables['model_has_roles'])->delete();
                DB::table($tables['model_has_permissions'])->delete();
                DB::table($tables['role_has_permissions'])->delete();

                if ($wipeUsers) {
                    User::query()->delete();
                }

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                $this->call('db:seed', ['--class' => RoleAndPermissionSeeder::class]);
                $this->call('db:seed', ['--class' => UserSeeder::class]);

                // Everybody goes out in the next users file, each with a new version (an export reading them now cannot mark
                // the reset as sent).
                User::markWaiting(User::query()->pluck('id')->all());
            });

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->info('Done: ' . User::count() . ' users, assignments rebuilt.');

            return self::SUCCESS;
        } catch (\Exception $e) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            Log::error('ResetUsersCommand: failed: ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function resetSingleUser(?string $personalId, ?string $roleValue): int
    {
        if ($personalId === null || $roleValue === null) {
            $this->error('--personalId and --role must be used together.');

            return self::FAILURE;
        }

        $roleEnum = $this->roleFrom($roleValue);

        if ($roleEnum === null) {
            $this->error("Invalid --role value \"{$roleValue}\". These are the roles there are:");
            $this->listRoles();

            return self::FAILURE;
        }

        $user = User::where('personal_id', $personalId)->first();

        if (!$user) {
            $this->error("No user found with personal_id = {$personalId}.");

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($user, $roleEnum): void {
                $user->syncRoles([]);
                $user->syncPermissions([]);

                app(PermissionRegistrar::class)->forgetCachedPermissions();

                UserSeeder::assignRoleWithRequesterGrants($user, $roleEnum);

                // This person, and only them, goes out in the next users file. ($user->toBase() was a query on the whole
                // table: it marked every user.)
                $user->markRolesChanged();
            });

            app(PermissionRegistrar::class)->forgetCachedPermissions();

            $this->info("Done: {$user->full_name} (personal_id {$user->personal_id}) is now {$roleEnum->name} ({$roleEnum->getPermissionDisplayName()}).");

            return self::SUCCESS;
        } catch (\Exception $e) {
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            Log::error('ResetUsersCommand (single): failed: ' . $e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The role by its id (152) or by its name (ADMIN_ICT, admin_ict) - nobody remembers that the commander of
     * תקשוב is 152, and both spellings of the name are already used elsewhere in the system.
     */
    private function roleFrom(string $value): ?RoleEnum
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (ctype_digit($value)) {
            return RoleEnum::tryFrom((int) $value);
        }

        $wanted = strtolower(str_replace([' ', '-'], '_', $value));

        foreach (RoleEnum::cases() as $role) {
            if (strtolower($role->name) === $wanted || $role->toSpatieRoleName() === $wanted) {
                return $role;
            }
        }

        return null;
    }

    /** Read off the enum itself, so this list can never fall behind the roles the system really has. */
    private function listRoles(): void
    {
        $this->table(
            ['id', 'name', 'role'],
            array_map(
                fn (RoleEnum $role): array => [$role->value, $role->name, $role->getPermissionDisplayName()],
                RoleEnum::cases(),
            ),
        );
    }
}
