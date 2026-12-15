<?php

namespace App\Services;

use App\Domain\Sync\ExportFileNames;
use App\Enums\BookingTypeEnum;
use App\Enums\DigitalHatchFileEnum;
use App\Models\BookingType;
use App\Models\Department;
use App\Models\DepartmentHasBookingType;
use App\Models\Unit;
use App\Models\UnitHasBookingType;
use App\Traits\GuardsDigitalHatchRuns;
use App\Traits\HatchExportable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The organization tree on its way out (r2b): one object per unit, with the unit's departments nested in it, and on
 * each unit and each department the application's booking types linked to it (2026-12-13). Built the
 * same way as the users and the system references files - a FLAG-DRIVEN DELTA (units.is_exported /
 * departments.is_exported), one file per day that later rounds add to, and the same two ways out:
 *
 *   export()         the digital hatch: build the day's file in the bucket, then put it on the FTP (exportOrgJson:ftp)
 *   exportToBucket()  the bucket alone, for when the hatch is off                        (exportOrgJson:bucket)
 *
 * Both take the lock `digital-hatch:send-org` and share the one flag, so the same change never goes out twice.
 */
class OrgExportService
{
    use GuardsDigitalHatchRuns, HatchExportable;

    private const LOCK = 'send-org';

    public function __construct(private readonly StorageService $storageService)
    {
    }

    public function export(bool $force = false): array
    {
        return $this->locked(self::LOCK, function () use ($force): array {
            $waiting = [];
            $errors = [];

            try {
                $built = $this->run($waiting);
            } catch (\Throwable $e) {
                Log::error('OrgExportService: could not build the org file: ' . $e->getMessage());

                return ['destination' => $this->exportDestination(), 'built' => ['written' => false, 'reason' => 'error'], 'file' => null, 'marked' => 0, 'errors' => [$e->getMessage()]];
            }

            $sentFile = null;

            if (($built['written'] ?? false) || ($built['reason'] ?? '') === 'unchanged') {
                try {
                    $this->send($built['bucket_key'], $force);
                    $sentFile = $built['file'];
                } catch (\Throwable $e) {
                    Log::error('OrgExportService: could not send the org file: ' . $e->getMessage());
                    $errors[] = $e->getMessage();
                }
            }

            $marked = $errors === [] ? $this->markExported($waiting) : 0;

            return ['destination' => $this->exportDestination(), 'built' => $built, 'file' => $sentFile, 'marked' => $marked, 'errors' => $errors];
        });
    }

    /** The bucket alone. While the hatch is on it steps aside, so the FTP round keeps the delta - unless asked for it by name. */
    public function exportToBucket(bool $evenWhileHatchOn = false): array
    {
        if (!config('app.export_json.enabled', true)) {
            return ['skipped' => 'export_json_disabled'];
        }

        if (!$evenWhileHatchOn && $this->enabled()) {
            return ['skipped' => 'digital_hatch'];
        }

        $lock = Cache::lock('digital-hatch:' . self::LOCK, 600);

        if (!$lock->get()) {
            Log::info('Digital hatch org export to the bucket skipped: another run is working.');

            return ['skipped' => 'busy'];
        }

        try {
            $waiting = [];

            try {
                $built = $this->run($waiting);
            } catch (\Throwable $e) {
                Log::error('OrgExportService: could not build the org file for bucket: ' . $e->getMessage());

                return ['built' => ['written' => false, 'reason' => 'error'], 'marked' => 0, 'errors' => [$e->getMessage()]];
            }

            return ['built' => $built, 'marked' => $this->markExported($waiting), 'errors' => []];
        } finally {
            $lock->release();
        }
    }

    /** Writes the day's org file in the bucket. The day's units already in it stay; a unit that changed replaces its own object. */
    public function run(array &$waiting = [], ?string $directory = null): array
    {
        $rows = $this->payload($waiting);

        if ($rows === []) {
            return ['written' => false, 'reason' => 'nothing_waiting'];
        }

        $fileName = ExportFileNames::orgFile(now(config('app.export_json.timezone')), DigitalHatchFileEnum::ORG->fileNamePrefix());
        $directory ??= DigitalHatchFileEnum::ORG->bucketDirectory();
        $existing = $this->storageService->bucketFileContents($fileName, $directory);

        // Keyed by application_id - the unit's application id, what the application knows the unit by. An object already
        // in the day's file stays only while some unit still answers to its application_id: one written before a unit's
        // application id was changed, or in a shape the file had before (code_num until 2026-12-10, unit_id until the
        // evening of 2026-12-13 - neither has application_id), is dropped, so the application never reads a stale copy
        // of a unit beside the current one.
        $answering = Unit::query()->get()->map(fn (Unit $unit): int => $unit->applicationId())->all();

        $inFile = [];
        foreach ((json_decode((string) $existing, true)['units'] ?? []) as $row) {
            if (is_array($row) && isset($row['application_id']) && in_array((int) $row['application_id'], $answering, true)) {
                $inFile[(int) $row['application_id']] = $row;
            }
        }

        // A unit that changed again - or whose departments did - replaces its whole object.
        foreach ($rows as $row) {
            $inFile[(int) $row['application_id']] = $row;
        }

        $units = array_values($inFile);
        usort($units, fn (array $first, array $second): int => ((int) $first['application_id']) <=> ((int) $second['application_id']));

        $json = json_encode(['units' => $units], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $result = [
            'file' => $fileName,
            'units' => count($rows),
            'departments' => array_sum(array_map(fn (array $row): int => count($row['departments']), $rows)),
            'in_file' => count($units),
        ];

        if ($existing === $json) {
            return ['written' => false, ...$result, 'reason' => 'unchanged', 'bucket_key' => $this->storageService->buildBucketKey($directory, $fileName)];
        }

        $bucketKey = $this->storageService->putJsonToBucket($fileName, $directory, $json);
        $this->noteBucketWrite($fileName, $json);

        return ['written' => true, 'bucket_key' => $bucketKey, ...$result];
    }

    /**
     * One object per unit that is waiting (is_exported = 0) or that has a department waiting, carrying the unit and
     * ALL its departments - the other side mirrors the tree from one object, so a single department change sends its
     * whole unit again.
     *
     * The file speaks the application's language only (2026-12-10) - nothing of this system's own names leaves it - and
     * since 2026-12-13 every unit, department and booking type in it answers to the same two keys, application_id and
     * application_name (until then: unit_id, department_id, booking_type_id, booking_type_name):
     *   - a unit:         application_id   = units.application_id (the row id until the super admin sets another)
     *                     application_name = units.application_name (the unit's letter until the super admin sets another)
     *   - a department:   application_id   = departments.application_id (the row id until the super admin sets another)
     *                     application_name = departments.application_name, null until the super admin gives it one
     *   - a booking type: application_id   = booking_types.application_id (the row id; nothing on the web sets another yet)
     *                     application_name = booking_types.name (e.g. "car_booking"), the same on both sides
     * The application keeps every application_id as its web_id. A unit's and a department's are the very numbers the
     * users file carries as each person's unit_id / department_id (that file's keys did not change). A department
     * without an application name still goes out (its is_deleted and its unit matter to the other side) and is counted
     * in a warning.
     *
     * Every unit and every department carries is_deleted (2026-12-09), so the other side's import can see what is
     * gone instead of guessing from a missing object:
     *   - a unit: units.is_deleted. A deleted unit goes out ONE more time (deleting it makes it wait again), flagged.
     *   - a department: true when departments.is_deleted = 1 OR it is switched off (is_active = 0, the org screen's
     *     archive). A switched-off department stays in its unit's object, flagged; switched on again, it goes out as
     *     false. It is marked as sent like any other, so it never drags its unit into every later round.
     *
     * Every unit and every department carries booking_types (2026-12-13): which of the application's booking types
     * (BookingTypeEnum::mobileSyncedIds(), the nine מפקדת מחנה types - ביטחון מידע and תקשוב never leave the web) the
     * super admin linked to it on the organization screen. The list is WHOLE every time - each of the nine, in id order,
     * as {application_id, application_name, is_deleted} - and is_deleted is true for a type that is not linked. So the
     * other side needs no memory of earlier files: whatever arrives last is the full truth.
     *   - a unit:       linked when unit_has_booking_types holds the pair.
     *   - a department: linked when department_has_booking_types holds the pair AND its unit has the type, so the file
     *     never gives a department a type its own unit does not have.
     * A link added or taken away makes the unit (or the department) wait again - OrgService and UnitHasBookingTypeSeeder
     * call markWaiting() - so the change travels like any other.
     *
     * @param array{units?: array<int, string|null>, departments?: array<int, string|null>} $waiting
     */
    public function payload(array &$waiting = []): array
    {
        $waiting = ['units' => [], 'departments' => []];

        $units = Unit::query()
            ->where(fn ($query) => $query
                ->where('is_exported', false)
                ->orWhereHas('departments', fn ($departments) => $departments->where('is_exported', false)))
            ->with(['departments' => fn ($departments) => $departments->orderBy('id')])
            ->orderBy('id')
            ->get();

        if ($units->isEmpty()) {
            return [];
        }

        $bookingTypes = $this->fileBookingTypes();
        $unitLinks = $this->links(UnitHasBookingType::query()->whereIn('unit_id', $units->modelKeys()), 'unit_id', array_keys($bookingTypes));
        $departmentLinks = $this->links(
            DepartmentHasBookingType::query()->whereIn('department_id', $units->flatMap(fn (Unit $unit) => $unit->departments->modelKeys())->all()),
            'department_id',
            array_keys($bookingTypes),
        );

        $rows = [];
        $withoutName = 0;

        foreach ($units as $unit) {
            $departments = [];
            $unitTypeIds = $unitLinks[$unit->id] ?? [];

            foreach ($unit->departments as $department) {
                $waiting['departments'][$department->id] = $department->getRawOriginal('updated_at');

                $applicationName = $department->applicationName();

                if ($applicationName === null) {
                    $withoutName++;
                }

                $departments[] = [
                    'application_id' => $department->applicationId(),
                    'application_name' => $applicationName,
                    'is_deleted' => (bool) $department->is_deleted || !$department->is_active,
                    'booking_types' => $this->bookingTypeRows($bookingTypes, array_intersect($departmentLinks[$department->id] ?? [], $unitTypeIds)),
                ];
            }

            $rows[] = [
                'application_id' => $unit->applicationId(),
                'application_name' => $unit->applicationName(),
                'is_deleted' => (bool) $unit->is_deleted,
                'booking_types' => $this->bookingTypeRows($bookingTypes, $unitTypeIds),
                'departments' => $departments,
            ];
            $waiting['units'][$unit->id] = $unit->getRawOriginal('updated_at');
        }

        if ($withoutName > 0) {
            Log::warning("OrgExportService: {$withoutName} department(s) go out with application_name null - give them an application name on the organization screen.");
        }

        return $rows;
    }

    /**
     * The booking types the application has, in id order, as the file names them. Every column is read on purpose:
     * applicationId() falls back to the row id on a database that has no application_id column yet.
     *
     * @return array<int, array{application_id: int, application_name: string}> booking_types.id => its two keys
     */
    private function fileBookingTypes(): array
    {
        return BookingType::query()
            ->whereIn('id', BookingTypeEnum::mobileSyncedIds())
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (BookingType $type): array => [(int) $type->id => [
                'application_id' => $type->applicationId(),
                'application_name' => (string) $type->name,
            ]])
            ->all();
    }

    /**
     * The linked booking types of each row of a link table, only those the file carries.
     *
     * @param array<int, int> $bookingTypeIds
     * @return array<int, array<int, int>> owner id => booking type ids
     */
    private function links(Builder $query, string $ownerColumn, array $bookingTypeIds): array
    {
        $links = [];

        foreach ($query->whereIn('booking_type_id', $bookingTypeIds)->get([$ownerColumn, 'booking_type_id']) as $link) {
            $links[(int) $link->{$ownerColumn}][] = (int) $link->booking_type_id;
        }

        return $links;
    }

    /**
     * The whole list, one row per booking type the application has: is_deleted is true for a type not linked.
     *
     * @param array<int, array{application_id: int, application_name: string}> $bookingTypes booking_types.id => its two keys
     * @param array<int, int>                                                  $linkedIds    booking_types.id of the linked ones
     * @return array<int, array{application_id: int, application_name: string, is_deleted: bool}>
     */
    private function bookingTypeRows(array $bookingTypes, array $linkedIds): array
    {
        $rows = [];

        foreach ($bookingTypes as $id => $keys) {
            $rows[] = [
                'application_id' => $keys['application_id'],
                'application_name' => $keys['application_name'],
                'is_deleted' => !in_array($id, $linkedIds, true),
            ];
        }

        return $rows;
    }

    /** @param array{units?: array<int, string|null>, departments?: array<int, string|null>} $waiting */
    private function markExported(array $waiting): int
    {
        return Unit::markExported($waiting['units'] ?? []) + Department::markExported($waiting['departments'] ?? []);
    }
}
