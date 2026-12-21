<?php

namespace App\Services;

use App\Domain\Org\DepartmentRules;
use App\Enums\BookingTypeEnum;
use App\Enums\DepartmentEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\UnitEnum;
use App\Models\Department;
use App\Models\Rank;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

class ImportUsersXlsxService
{
    public const COMMON_BOOKING_TYPES = [
        // ביטחון מידע (Infosec)
        BookingTypeEnum::CLEARANCE_GRANT_BOOKING,
        BookingTypeEnum::REMOVABLE_MEDIA_BOOKING,
        BookingTypeEnum::SECURITY_INCIDENT_BOOKING,

        // תקשוב (ICT)
        BookingTypeEnum::SOFTWARE_INSTALL_BOOKING,
        BookingTypeEnum::PRINTER_INSTALL_BOOKING,
        BookingTypeEnum::EMAIL_FAULT_BOOKING,
        BookingTypeEnum::USER_RENAME_BOOKING,
        BookingTypeEnum::USER_OPEN_BOOKING,
        BookingTypeEnum::USER_MOVE_BOOKING,
    ];

    private const HEADERS = [
        'מספר אישי' => 'personal_number',
        'ת.ז' => 'personal_id',
        'שם פרטי' => 'first_name',
        'שם משפחה' => 'last_name',
        'מספר נייד' => 'phone',
    ];

    private const OPTIONAL_HEADERS = [
        'מזהה מחלקה' => 'department_id',
        'דרגה' => 'department_name',
    ];

    /** @var array<string, int> */
    private array $counts = [];

    private array $messages = [];

    private array $userIdsInFile = [];

    /** @var array<int, RoleEnum> the roles this file owns */
    private array $fileRoles = [];

    private bool $withDepartment = false;

    public function importFile(string $fileName, array $bookingTypes, bool $dryRun = false, bool $force = false, array $fileRoles = [], bool $withDepartment = false): array
    {
        $lock = Cache::lock('import-users-xlsx', 600);

        if (!$lock->get()) {
            throw new \RuntimeException('Another users xlsx import is running; try again when it is done.');
        }

        $this->counts = ['rows' => 0, 'created' => 0, 'updated' => 0, 'granted' => 0, 'unchanged' => 0, 'skipped_rows' => 0, 'revoked' => 0, 'departments_set' => 0];
        $this->messages = [];
        $this->userIdsInFile = [];
        $this->fileRoles = $fileRoles;
        $this->withDepartment = $withDepartment;

        try {
            $storage = app(StorageService::class);
            $inbox = (string) config('filesystems.folder_name.import_xlsx');
            $loaded = (string) config('filesystems.folder_name.loaded_xlsx');

            $contents = $storage->bucketFileContents($fileName, $inbox);

            if ($contents === null) {
                throw new \RuntimeException("{$fileName} is not waiting in {$inbox}.");
            }

            if (!$force && ($loadedCopy = $this->loadedCopyOf($contents, $fileName, $loaded)) !== null) {
                $summary = "{$fileName}: not imported - the exact same file is already in {$loaded} ({$loadedCopy}). "
                    . "It stays in {$inbox}; run with --force to import it anyway.";

                Log::info('ImportUsersXlsxService: ' . $summary);

                return ['summary' => $summary, 'messages' => []];
            }

            $filePermissions = $this->filePermissions($bookingTypes, $fileName)->merge($this->rolePermissions($fileName));
            $permissions = $filePermissions->merge($this->commonPermissions($filePermissions));

            if ($withDepartment) {
                $this->assertSharedDepartmentsExist($fileName);
            }

            DB::beginTransaction();

            try {
                $this->importOne($contents, $fileName, $permissions);

                if ($this->userIdsInFile === []) {
                    throw new \RuntimeException("{$fileName}: no valid person in the file - nothing was imported and nothing was revoked.");
                }

                $this->revokeMissing($filePermissions);
                $this->revokeMissingRoles();

                $dryRun ? DB::rollBack() : DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }

            if (!$dryRun) {
                $storage->moveBucketFile($fileName, $inbox, $loaded);
            }
        } finally {
            $lock->release();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }

        $summary = ($dryRun ? '[DRY RUN - nothing saved] ' : '')
            . "{$fileName}: {$this->counts['rows']} rows, {$this->counts['created']} people created, "
            . "{$this->counts['updated']} had empty details filled, {$this->counts['granted']} given new grants, "
            . "{$this->counts['unchanged']} already complete, {$this->counts['skipped_rows']} rows skipped, "
            . "{$this->counts['revoked']} revoked"
            . ($withDepartment ? ", {$this->counts['departments_set']} departments set." : '.');

        Log::info('ImportUsersXlsxService: ' . $summary);

        return ['summary' => $summary, 'messages' => $this->messages];
    }

    private function loadedCopyOf(string $contents, string $fileName, string $loaded): ?string
    {
        $disk = Storage::disk(config('filesystems.storage_service'));
        $storage = app(StorageService::class);

        $base = mb_strtolower(pathinfo($fileName, PATHINFO_FILENAME));
        $extension = mb_strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $hash = hash('sha256', $contents);
        $datedCopy = '/^' . preg_quote($base, '/') . '_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}(_\d+)?$/u';

        foreach ($disk->files($storage->buildBucketKey($loaded)) as $key) {
            $name = basename($key);
            $stem = mb_strtolower(pathinfo($name, PATHINFO_FILENAME));

            $sameFamily = (mb_strtolower($name) === mb_strtolower($fileName))
                || (preg_match($datedCopy, $stem) === 1 && mb_strtolower(pathinfo($name, PATHINFO_EXTENSION)) === $extension);

            if ($sameFamily && hash('sha256', (string) $disk->get($key)) === $hash) {
                return $name;
            }
        }

        return null;
    }

    private function filePermissions(array $bookingTypes, string $fileName): Collection
    {
        $names = array_map(function (BookingTypeEnum $bookingType) use ($fileName): string {
            $name = PermissionEnum::USER->keyForBooking($bookingType);

            if ($name === null) {
                throw new \RuntimeException("{$fileName}: booking type {$bookingType->name} is not in the booking_types table.");
            }

            return $name;
        }, $bookingTypes);

        $permissions = $this->permissionsByName($names);
        $missing = array_diff($names, $permissions->keys()->all());

        if ($missing !== []) {
            throw new \RuntimeException("{$fileName}: the permission(s) " . implode(', ', $missing)
                . ' do not exist. Run RoleAndPermissionSeeder first; nothing is created here.');
        }

        return $permissions;
    }

    private function rolePermissions(string $fileName): Collection
    {
        $names = [];

        foreach ($this->fileRoles as $role) {
            $bookingType = $role->controlOfficerBookingType();
            $name = $bookingType === null ? null : $role->toPermissionEnum()->keyForBooking($bookingType);

            if ($name === null) {
                throw new \RuntimeException("{$fileName}: the role {$role->name} has no booking type of its own to grant.");
            }

            $names[] = $name;
        }

        $permissions = $this->permissionsByName($names);
        $missing = array_diff($names, $permissions->keys()->all());

        if ($missing !== []) {
            throw new \RuntimeException("{$fileName}: the permission(s) " . implode(', ', $missing)
                . ' do not exist. Run RoleAndPermissionSeeder first; nothing is created here.');
        }

        return $permissions;
    }

    private function assertSharedDepartmentsExist(string $fileName): void
    {
        $sharedIds = array_map(fn (DepartmentEnum $department): int => $department->value, DepartmentEnum::cases());

        if (Department::query()->whereIn('id', $sharedIds)->count() !== count($sharedIds)) {
            throw new \RuntimeException("{$fileName}: the departments are missing. Run SharedDepartmentSeeder (ProdSeeder) first.");
        }
    }

    private function commonPermissions(Collection $filePermissions): Collection
    {
        $typesByName = [];

        foreach (self::COMMON_BOOKING_TYPES as $bookingType) {
            $name = PermissionEnum::USER->keyForBooking($bookingType);

            if ($name === null) {
                $this->warn("common booking type {$bookingType->name} skipped: it is not in the booking_types table");
            } elseif (!$filePermissions->has($name)) {
                $typesByName[$name] = $bookingType;
            }
        }

        $permissions = $this->permissionsByName(array_keys($typesByName));

        foreach (array_diff_key($typesByName, $permissions->all()) as $name => $bookingType) {
            $this->warn("common booking type {$bookingType->name} skipped: the permission {$name} does not exist (its requester is not the plain user role)");
        }

        return $permissions;
    }

    private function permissionsByName(array $names): Collection
    {
        if ($names === []) {
            return new Collection();
        }

        return Permission::query()
            ->whereIn('name', $names)
            ->where('guard_name', 'passport')
            ->get()
            ->toBase()
            ->keyBy('name');
    }

    private function importOne(string $contents, string $fileName, Collection $permissions): void
    {
        $temp = tempnam(sys_get_temp_dir(), 'users-xlsx-');

        try {
            file_put_contents($temp, $contents);

            $reader = new Reader();
            $reader->open($temp);

            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    $columns = null;

                    foreach ($sheet->getRowIterator() as $rowNumber => $row) {
                        $cells = $this->cellsOf($row);

                        if ($cells === []) {
                            continue;
                        }

                        if ($columns === null) {
                            if ($this->looksLikeData($cells)) {
                                $columns = $this->columnsByPosition(count($cells), $fileName);
                            } else {
                                $columns = $this->columnsFromHeader($cells, $fileName);
                                continue;
                            }
                        }

                        $this->counts['rows']++;
                        $this->importPerson($rowNumber, $cells, $columns, $fileName, $permissions);
                    }

                    break;
                }
            } finally {
                $reader->close();
            }
        } finally {
            @unlink($temp);
        }
    }

    private function cellsOf(Row $row): array
    {
        $cells = array_map(fn ($value) => is_string($value) ? trim($value) : $value, $row->toArray());

        $notEmpty = array_filter($cells, fn ($value): bool => $value !== null && $value !== '');

        return $notEmpty === [] ? [] : $cells;
    }

    private function looksLikeData(array $cells): bool
    {
        $first = $cells[0] ?? null;

        return is_numeric(is_string($first) ? trim($first) : $first);
    }

    private function columnsFromHeader(array $headerCells, string $fileName): array
    {
        $columns = [];

        foreach ($headerCells as $index => $title) {
            $field = self::HEADERS[trim((string) $title)] ?? self::OPTIONAL_HEADERS[trim((string) $title)] ?? null;

            if ($field !== null && !isset($columns[$field])) {
                $columns[$field] = $index;
            }
        }

        $missing = array_diff(array_values(self::HEADERS), array_keys($columns));

        if ($missing !== []) {
            throw new \RuntimeException("{$fileName}: the column(s) \""
                . implode('", "', array_keys(array_intersect(self::HEADERS, $missing)))
                . '" are missing from the header row.');
        }

        if ($this->withDepartment && !isset($columns['department_id']) && !isset($columns['department_name'])) {
            throw new \RuntimeException("{$fileName}: the column \"מזהה מחלקה\" is missing from the header row.");
        }

        return $columns;
    }

    private function columnsByPosition(int $columnCount, string $fileName): array
    {
        return match ($columnCount) {
            6 => ['personal_number' => 0, 'personal_id' => 1, 'first_name' => 3, 'last_name' => 4, 'phone' => 5],
            // מספר אישי | ת.ז | שם פרטי | שם משפחה | מספר נייד
            5 => ['personal_number' => 0, 'personal_id' => 1, 'first_name' => 2, 'last_name' => 3, 'phone' => 4],
            default => throw new \RuntimeException("{$fileName}: no header row and an unknown layout ({$columnCount} columns). Add the header row."),
        };
    }

    private function importPerson(int $rowNumber, array $cells, array $columns, string $fileName, Collection $permissions): void
    {
        $personalNumber = $this->normalizePersonalNumber($cells[$columns['personal_number']] ?? null);
        $personalId = $this->normalizePersonalId($cells[$columns['personal_id']] ?? null);

        if ($personalNumber === null || $personalId === null) {
            $this->skipRow($fileName, $rowNumber, $personalNumber === null
                ? 'the personal number "' . $this->rawText($cells, $columns, 'personal_number') . '" is not 5-9 digits'
                : 'the ID number "' . $this->rawText($cells, $columns, 'personal_id') . '" fails the check digit');

            return;
        }

        $department = $this->withDepartment ? $this->departmentOf($cells, $columns) : null;

        if ($this->withDepartment && $department === null) {
            $this->skipRow($fileName, $rowNumber, 'no known department: "מזהה מחלקה" is "' . $this->rawText($cells, $columns, 'department_id')
                . '" and "דרגה" is "' . $this->rawText($cells, $columns, 'department_name') . '"');

            return;
        }

        $fullName = $this->fullName($cells[$columns['first_name']] ?? null, $cells[$columns['last_name']] ?? null);
        $phone = $this->normalizePhone($cells[$columns['phone']] ?? null);

        $byNumber = User::query()->where('personal_number', $personalNumber)->first();
        $byId = User::query()->where('personal_id', $personalId)->first();

        if ($byNumber && $byId && $byNumber->id !== $byId->id) {
            $this->skipRow($fileName, $rowNumber, "personal number {$personalNumber} is user #{$byNumber->id} but ID number {$personalId} is user #{$byId->id}");

            return;
        }

        $user = $byNumber ?? $byId;

        if (!$user) {
            $user = User::create([
                'full_name' => $fullName,
                'personal_number' => $personalNumber,
                'personal_id' => $personalId,
                'phone' => $phone,
                'unit_id' => UnitEnum::H->value,
                'is_deleted' => false,
            ]);

            $this->counts['created']++;
        } else {
            if ($user->personal_number && $user->personal_number !== $personalNumber) {
                $this->warn("{$fileName} row {$rowNumber}: ID {$personalId} already belongs to personal number {$user->personal_number}; "
                    . "the file says {$personalNumber}. Kept {$user->personal_number} - check which one the person logs in with.");
            }

            if ($user->is_deleted) {
                $this->warn("{$fileName} row {$rowNumber}: user #{$user->id} ({$user->personal_number}) is marked deleted. "
                    . 'Permissions granted, the user was not restored.');
            }

            $filled = array_filter([
                'personal_number' => $user->personal_number ? null : $personalNumber,
                'personal_id' => $user->personal_id ? null : $personalId,
                'full_name' => $user->full_name ? null : $fullName,
                'phone' => $user->phone ? null : $phone,
                'unit_id' => $user->unit_id ? null : UnitEnum::H->value,
            ], fn ($value): bool => $value !== null);

            if ($filled !== []) {
                $user->fill($filled)->save();
                $this->counts['updated']++;
            }
        }

        $departmentChanged = false;

        if ($department !== null && (int) $user->department_id !== $department->value) {
            $user->forceFill(['department_id' => $department->value])->save();
            $this->counts['departments_set']++;
            $departmentChanged = true;
        }

        $this->grant($user, $permissions, $departmentChanged);
        $this->userIdsInFile[$user->id] = true;
    }

    private function departmentOf(array $cells, array $columns): ?DepartmentEnum
    {
        $id = $this->rawText($cells, $columns, 'department_id');

        if (is_numeric($id) && ($department = DepartmentEnum::tryFrom((int) $id)) !== null) {
            return $department;
        }

        return DepartmentRules::sharedByName($this->rawText($cells, $columns, 'department_name'));
    }

    private function grant(User $user, Collection $permissions, bool $departmentChanged = false): void
    {
        $changed = $departmentChanged;

        if (!$user->roles()->exists()) {
            $user->assignRole(RoleEnum::USER->value);
            $changed = true;
        }

        foreach ($this->fileRoles as $role) {
            if (!$user->hasRole($role->toSpatieRoleName())) {
                $user->assignRole($role->value);
                $changed = true;
            }
        }

        $missing = $permissions->diffKeys($user->getDirectPermissions()->keyBy('name'));

        if ($missing->isNotEmpty()) {
            $user->givePermissionTo($missing->values()->all());
            $changed = true;
        }

        if ($changed) {
            // The next users export file must carry the new grants.
            $user->markRolesChanged();
            $this->counts['granted']++;
        } else {
            $this->counts['unchanged']++;
        }
    }

    private function revokeMissing(Collection $filePermissions): void
    {
        $carBooking = PermissionEnum::USER->keyForBooking(BookingTypeEnum::CAR_BOOKING);

        foreach ($filePermissions->keys() as $name) {
            $users = User::query()
                ->whereHas('permissions', fn ($query) => $query->where('name', $name))
                ->whereNotIn('id', array_keys($this->userIdsInFile))
                ->with('rank')
                ->get();

            // Car booking comes with the rank too (asked 2026-12-15): a סגן or a סרן has it from vatican:sync-users, so
            // the file leaves theirs alone - or they would lose it until that night and go to the application twice.
            if ($name === $carBooking) {
                [$kept, $users] = $users->partition(fn (User $user): bool => $user->rank?->grantsCarBooking() === true);

                if ($kept->isNotEmpty()) {
                    $this->messages[] = $message = "{$name} kept by {$kept->count()} people not in the file, whose rank grants it (" . implode(', ', Rank::CAR_BOOKING_NAMES) . ').';
                    Log::info('ImportUsersXlsxService: ' . $message);
                }
            }

            foreach ($users as $user) {
                $user->revokePermissionTo($name);
                $user->markRolesChanged();
                $this->counts['revoked']++;
                $this->warn("revoked {$name} from user #{$user->id} ({$user->personal_number})");
            }
        }
    }

    private function revokeMissingRoles(): void
    {
        foreach ($this->fileRoles as $role) {
            $users = User::query()
                ->whereHas('roles', fn ($query) => $query->where('name', $role->toSpatieRoleName()))
                ->whereNotIn('id', array_keys($this->userIdsInFile))
                ->get();

            foreach ($users as $user) {
                $user->removeRole($role->toSpatieRoleName());
                $user->markRolesChanged();
                $this->counts['revoked']++;
                $this->warn("revoked the role {$role->toSpatieRoleName()} from user #{$user->id} ({$user->personal_number})");
            }
        }
    }

    private function skipRow(string $fileName, int $rowNumber, string $reason): void
    {
        $this->warn("{$fileName} row {$rowNumber} skipped: {$reason}.");
        $this->counts['skipped_rows']++;
    }

    /** Collects a warning for the command's output and logs it. */
    private function warn(string $message): void
    {
        $this->messages[] = $message;
        Log::warning('ImportUsersXlsxService: ' . $message);
    }

    private function rawText(array $cells, array $columns, string $field): string
    {
        if (!isset($columns[$field])) {
            return '';
        }

        return trim((string) ($cells[$columns[$field]] ?? ''));
    }

    private function digits(mixed $value): string
    {
        if (is_float($value)) {
            $value = sprintf('%.0f', $value);
        }

        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    private function normalizePersonalNumber(mixed $value): ?string
    {
        $digits = $this->digits($value);

        return preg_match('/^\d{5,9}$/', $digits) ? $digits : null;
    }

    private function normalizePersonalId(mixed $value): ?string
    {
        $digits = $this->digits($value);

        if ($digits === '' || strlen($digits) > 9) {
            return null;
        }

        $digits = str_pad($digits, 9, '0', STR_PAD_LEFT);

        return $this->isValidIsraeliId($digits) ? $digits : null;
    }

    private function isValidIsraeliId(string $id): bool
    {
        $sum = 0;

        for ($i = 0; $i < 9; $i++) {
            $digit = (int) $id[$i] * ($i % 2 === 0 ? 1 : 2);
            $sum += intdiv($digit, 10) + $digit % 10;
        }

        return $sum % 10 === 0;
    }

    private function normalizePhone(mixed $value): ?string
    {
        $digits = $this->digits($value);

        if (strlen($digits) === 9 && str_starts_with($digits, '5')) {
            $digits = '0' . $digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '9725')) {
            $digits = '0' . substr($digits, 3);
        }

        return preg_match('/^05\d{8}$/', $digits) ? $digits : null;
    }

    private function fullName(mixed $firstName, mixed $lastName): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', trim((string) $firstName) . ' ' . trim((string) $lastName)) ?? '');
        $name = preg_replace('/\)([^()]*)\(/u', '($1)', $name) ?? $name;

        return $name === '' ? null : $name;
    }
}
