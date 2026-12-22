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
                $built = $this->run($waiting, forFtp: true);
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

    public function exportToBucket(): array
    {
        if (!config('app.export_json.enabled', true)) {
            return ['skipped' => 'export_json_disabled'];
        }

        $lock = Cache::lock('digital-hatch:' . self::LOCK, 600);

        if (!$lock->get()) {
            Log::info('Digital hatch org export to the bucket skipped: another run is working.');

            return ['skipped' => 'busy'];
        }

        try {
            return ['built' => $this->run(), 'errors' => []];
        } catch (\Throwable $e) {
            Log::error('OrgExportService: could not build the org file for bucket: ' . $e->getMessage());

            return ['built' => ['written' => false, 'reason' => 'error'], 'errors' => [$e->getMessage()]];
        } finally {
            $lock->release();
        }
    }

    public function run(array &$waiting = [], bool $forFtp = false): array
    {
        $rows = $this->payload($waiting);

        if ($rows === []) {
            return ['written' => false, 'reason' => 'nothing_waiting'];
        }

        $fileName = ExportFileNames::orgFile(now(config('app.export_json.timezone')), DigitalHatchFileEnum::ORG->fileNamePrefix());
        $directory = $forFtp ? DigitalHatchFileEnum::ORG->ftpBucketDirectory() : DigitalHatchFileEnum::ORG->bucketDirectory();

        usort($rows, fn (array $first, array $second): int => ((int) $first['application_id']) <=> ((int) $second['application_id']));

        $json = json_encode(['units' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $result = [
            'file' => $fileName,
            'units' => count($rows),
            'departments' => array_sum(array_map(fn (array $row): int => count($row['departments']), $rows)),
            'in_file' => count($rows),
        ];

        $bucketKey = $this->storageService->putJsonToBucket($fileName, $directory, $json);
        $this->noteBucketWrite($fileName, $json);

        return ['written' => true, 'bucket_key' => $bucketKey, ...$result];
    }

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

    private function links(Builder $query, string $ownerColumn, array $bookingTypeIds): array
    {
        $links = [];

        foreach ($query->whereIn('booking_type_id', $bookingTypeIds)->get([$ownerColumn, 'booking_type_id']) as $link) {
            $links[(int) $link->{$ownerColumn}][] = (int) $link->booking_type_id;
        }

        return $links;
    }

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

    private function markExported(array $waiting): int
    {
        return Unit::markExported($waiting['units'] ?? []) + Department::markExported($waiting['departments'] ?? []);
    }
}
