<?php

namespace App\Services;

use App\Domain\Sync\ExportFileNames;
use App\Enums\DigitalHatchFileEnum;
use App\Models\Department;
use App\Models\Unit;
use App\Traits\GuardsDigitalHatchRuns;
use App\Traits\HatchExportable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The organization tree on its way out (r2b): one object per unit, with the unit's departments nested in it. Built the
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

        // Keyed by the unit's letter: the one field of a unit the API never lets anybody change.
        $inFile = [];
        foreach ((json_decode((string) $existing, true)['units'] ?? []) as $row) {
            if (is_array($row) && isset($row['code_name'])) {
                $inFile[(string) $row['code_name']] = $row;
            }
        }

        // A unit that changed again - or whose departments did - replaces its whole object.
        foreach ($rows as $row) {
            $inFile[(string) $row['code_name']] = $row;
        }

        $units = array_values($inFile);
        usort($units, fn (array $first, array $second): int => ((int) ($first['code_num'] ?? 0)) <=> ((int) ($second['code_num'] ?? 0)));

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
     * One object per unit that is waiting (is_exported = 0) or that has a department waiting, carrying the unit's codes
     * and ALL its departments - the other side mirrors the tree from one object, so a single department change sends
     * its whole unit again.
     *
     * Every unit and every department carries is_deleted (2026-12-09), so the other side's import can see what is
     * gone instead of guessing from a missing object:
     *   - a unit: units.is_deleted. A deleted unit goes out ONE more time (deleting it makes it wait again), flagged.
     *   - a department: true when departments.is_deleted = 1 OR it is switched off (is_active = 0, the org screen's
     *     archive). A switched-off department stays in its unit's object, flagged; switched on again, it goes out as
     *     false. It is marked as sent like any other, so it never drags its unit into every later round.
     * code_num falls back to the row id until somebody sets it (Unit::codeNum(), Department::codeNum()).
     *
     * A unit goes out as its code pair (code_num + code_name, the letter). A DEPARTMENT goes out as its code_num and
     * its NAME - the Hebrew name the organization screen shows; its code_name stays inside the system and is not in
     * the file. departments.name is a required column, so the name is practically always a filled string: only a row
     * blanked by hand in the database goes out as null, and that one is counted in a warning.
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

        $rows = [];
        $withoutName = 0;

        foreach ($units as $unit) {
            $departments = [];

            foreach ($unit->departments as $department) {
                $waiting['departments'][$department->id] = $department->getRawOriginal('updated_at');

                $name = trim((string) $department->name);

                if ($name === '') {
                    $withoutName++;
                }

                $departments[] = [
                    'code_num' => $department->codeNum(),
                    'name' => $name === '' ? null : $name,
                    'is_deleted' => (bool) $department->is_deleted || !$department->is_active,
                ];
            }

            $rows[] = [
                'code_num' => $unit->codeNum(),
                'code_name' => $unit->name,
                'is_deleted' => (bool) $unit->is_deleted,
                'departments' => $departments,
            ];
            $waiting['units'][$unit->id] = $unit->getRawOriginal('updated_at');
        }

        if ($withoutName > 0) {
            Log::warning("OrgExportService: {$withoutName} department(s) go out with name null - give them a name on the organization screen.");
        }

        return $rows;
    }

    /** @param array{units?: array<int, string|null>, departments?: array<int, string|null>} $waiting */
    private function markExported(array $waiting): int
    {
        return Unit::markExported($waiting['units'] ?? []) + Department::markExported($waiting['departments'] ?? []);
    }
}
