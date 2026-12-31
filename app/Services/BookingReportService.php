<?php

namespace App\Services;

use App\Enums\FieldTypeEnum;
use App\Exceptions\DomainError;
use App\Models\Booking;
use App\Models\BookingType;
use App\Models\BookingValue;
use App\Models\FormField;
use App\Models\Status;
use App\Models\Unit;
use App\Support\AccessScope;
use App\Support\BookingAnswers;
use App\Support\BookingSearch;
use App\Support\ExcelWorkbook;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class BookingReportService
{
    public const MIME_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const MAX_PER_PAGE = 100;

    private const CHUNK = 500;

    private const SHEET_NAME = 'קריאות';

    private const SELECT = ['id', 'uuid', 'serial_number', 'unit_id', 'booking_type_id', 'user_id', 'status_id', 'status_changed_at', 'created_at', 'updated_at'];

    private const RELATIONS = ['user:id,full_name,personal_id,personal_number,phone', 'bookingType:id,display_name', 'status:id,display_name'];

    private const COLUMNS = [
        'serial_number' => ['מספר קריאה', 16],
        'booking_type_label' => ['תחום', 24],
        'status_label' => ['סטטוס', 28],
        'owner_name' => ['שם המבקש', 26],
        'owner_personal_id' => ['תעודת זהות', 16],
        'owner_personal_number' => ['מספר אישי', 14],
        'owner_phone' => ['טלפון', 14],
        'unit_name' => ['יחידה', 12],
        'created_at' => ['נוצרה', 18],
        'status_changed_at' => ['סטטוס עודכן', 18],
        'details' => ['פרטי הקריאה', 110, true],
    ];

    private const DETAILS_ONLY = ['owner_phone' => true, 'details' => true];

    private const ANSWER = 'answer:';

    private const DETAILS_SHEET = 'פרטי הקריאה';

    private const HISTORY_SHEET = 'היסטוריית סטטוסים';

    private const COMMENTS_SHEET = 'הערות';

    private const SECTIONS = [
        'הקריאה' => ['booking_type_label', 'status_label', 'unit_name', 'department_name', 'created_at', 'status_changed_at', 'attachments'],
        'המבקש' => ['owner_name', 'owner_personal_number', 'owner_personal_id', 'owner_phone'],
    ];

    private const ANSWERS_SECTION = 'התשובות בטופס';

    private const OTHER_LABELS = ['department_name' => 'מחלקה', 'attachments' => 'קבצים מצורפים'];

    private const HISTORY_COLUMNS = [
        'at' => ['תאריך ושעה', 18],
        'status' => ['סטטוס', 36],
        'action' => ['פעולה', 34],
        'actor' => ['בוצע על ידי', 26],
        'hours' => ['שעות בסטטוס', 16],
    ];

    private const COMMENT_COLUMNS = [
        'at' => ['תאריך ושעה', 18],
        'author' => ['נכתבה על ידי', 26],
        'comment' => ['הערה', 90, true],
    ];

    public function __construct(
        private readonly StorageService $storage,
        private readonly AuditService $audit,
    ) {
    }

    public function list(AccessScope $scope, array $filters): array
    {
        $this->assertMayReport($scope);

        $perPage = max(1, min((int) ($filters['per_page'] ?? 25), self::MAX_PER_PAGE));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $units = $this->unitNames();

        $paginator = $this->query($scope, $filters)
            ->with(self::RELATIONS)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, self::SELECT, 'page', $page);

        return [
            'data' => array_map(
                fn (Booking $booking): array => array_map(
                    fn (mixed $value): mixed => $value instanceof CarbonInterface ? $value->toIso8601String() : $value,
                    $this->record($booking, $units)
                ),
                $paginator->items()
            ),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(), 'per_page' => $perPage],
        ];
    }

    public function export(AccessScope $scope, array $filters): array
    {
        $this->assertMayReport($scope, 'report.export');

        return $this->send(
            $scope,
            $this->withDetails($filters) ? 'bookings_with_details' : 'bookings',
            fn (string $path): int => $this->writeWorkbook($scope, $filters, $path),
            ['booking_type_id' => $filters['booking_type_id'] ?? null, 'after' => ['filters' => $this->reportFilters($filters)]],
        );
    }

    public function exportBooking(AccessScope $scope, string $key): array
    {
        $this->assertMayReport($scope, 'report.export');

        $booking = $this->query($scope, [])
            ->where(ctype_digit($key) ? 'serial_number' : 'uuid', $key)
            ->first() ?? throw new DomainError('הקריאה לא נמצאה', 404);

        return $this->send(
            $scope,
            "booking_{$booking->serial_number}",
            fn (string $path): int => $this->writeBooking($booking, $path),
            ['booking_serial' => $booking->serial_number, 'booking_type_id' => $booking->booking_type_id, 'unit_id' => $booking->unit_id, 'after' => []],
        );
    }

    private function send(AccessScope $scope, string $name, \Closure $write, array $event): array
    {
        $path = tempnam(sys_get_temp_dir(), 'bookings_');

        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file for the bookings report');
        }

        try {
            $rows = $write($path);
            $key = $this->keepCopy($scope, $path, $name . '_' . now($this->timezone())->format('Y-m-d_H-i-s') . '.xlsx', $event);
            $fileName = basename($key);

            $this->audit->record([
                ...$event,
                'action' => 'report.export',
                'entity_type' => 'report',
                'entity_id' => $fileName,
                'after' => ['file' => $fileName, 'key' => $key, 'rows' => $rows, ...$event['after']],
            ], $scope->user);
        } catch (\Throwable $e) {
            @unlink($path);

            throw $e;
        }

        return ['path' => $path, 'file_name' => $fileName];
    }

    private function query(AccessScope $scope, array $filters): Builder
    {
        $query = $scope->applyToBookings(Booking::query());

        if (!$scope->isSuperAdmin()) {
            $query->whereIn('booking_type_id', $scope->reportBookingTypeIds());
        }

        if (filled($filters['q'] ?? null)) {
            BookingSearch::apply($query, (string) $filters['q']);
        }

        if (filled($filters['booking_type_id'] ?? null)) {
            $query->where('booking_type_id', (int) $filters['booking_type_id']);
        }

        if (filled($filters['status_id'] ?? null)) {
            $query->where('status_id', (int) $filters['status_id']);
        }

        if (filled($filters['from_created_at'] ?? null)) {
            $query->where('created_at', '>=', $this->dayStart((string) $filters['from_created_at']));
        }

        if (filled($filters['to_created_at'] ?? null)) {
            $query->where('created_at', '<', $this->dayStart((string) $filters['to_created_at'], 1));
        }

        return $query;
    }

    private function assertMayReport(AccessScope $scope, ?string $auditAction = null): void
    {
        if ($scope->can('reports.view')) {
            return;
        }

        if ($auditAction !== null) {
            $this->audit->denied($auditAction, 'report', null, 'no_permission', $scope->user);
        }

        throw new DomainError('דוח הקריאות זמין למנהל מערכת, למפקד מחנה ולמפקד תחום', 403);
    }

    private function writeWorkbook(AccessScope $scope, array $filters, string $path): int
    {
        $typeOf = $this->query($scope, $filters)->orderByDesc('created_at')->orderByDesc('id')->pluck('booking_type_id', 'id');
        $columns = array_diff_key(self::COLUMNS, self::DETAILS_ONLY);
        $answers = $this->withDetails($filters) ? new BookingAnswers($typeOf->unique()->values()->all()) : null;
        $workbook = new ExcelWorkbook($path, $this->timezone());
        $rows = 0;

        try {
            $workbook->addSheet(self::SHEET_NAME, self::SHEET_NAME, $answers === null ? $columns : self::COLUMNS);

            $questions = $answers === null ? [] : $this->addDomainSheets($workbook, $answers, $typeOf, $this->query($scope, $filters));
            $units = $this->unitNames();

            foreach ($typeOf->keys()->chunk(self::CHUNK) as $chunk) {
                $ids = $chunk->values()->all();
                $bookings = Booking::query()->select(self::SELECT)->with(self::RELATIONS)->whereIn('id', $ids)->get()->keyBy('id');
                $values = $answers === null ? new Collection() : BookingValue::query()->whereIn('booking_id', $ids)->orderBy('id')->get()->groupBy('booking_id');

                foreach ($ids as $id) {
                    if (($booking = $bookings->get($id)) === null) {
                        continue;
                    }

                    $record = $this->record($booking, $units);

                    if ($answers !== null) {
                        $given = $answers->of((int) $booking->booking_type_id, $values->get($id, []));
                        $record['owner_phone'] = PhoneNumber::display($booking->user?->phone);
                        $record['details'] = $this->detailsLine($questions[$booking->booking_type_id], $given);

                        $workbook->addRow((int) $booking->booking_type_id, $record + $this->answerCells($given));
                    }

                    $workbook->addRow(self::SHEET_NAME, $record);
                    $rows++;
                }
            }
        } finally {
            $workbook->close();
        }

        return $rows;
    }

    private function addDomainSheets(ExcelWorkbook $workbook, BookingAnswers $answers, Collection $typeOf, Builder $bookings): array
    {
        $answered = BookingValue::query()->whereIn('booking_id', $bookings->select('id'))->distinct()->pluck('form_field_id')->all();
        $columns = array_diff_key(self::COLUMNS, ['details' => true]);
        $questions = [];

        foreach (BookingType::query()->whereIn('id', $typeOf->unique())->orderBy('id')->get(['id', 'display_name']) as $type) {
            $questions[$type->id] = $answers->questions($type->id, $answered);
            $details = array_map(fn (FormField $field): array => [$field->field_display_name, $this->widthOf($field)], $questions[$type->id]);

            $workbook->addSheet($type->id, $type->display_name, $columns + $this->answerCells($details), keepFirstColumn: true);
        }

        return $questions;
    }

    private function answerCells(array $byQuestion): array
    {
        return array_combine(array_map(fn (string $name): string => self::ANSWER . $name, array_keys($byQuestion)), array_values($byQuestion));
    }

    private function detailsLine(array $questions, array $given): string
    {
        $parts = [];

        foreach (array_intersect_key($questions, $given) as $name => $field) {
            $parts[] = $field->field_display_name . ': ' . BookingAnswers::asText($given[$name]);
        }

        return implode(' | ', $parts);
    }

    private function widthOf(FormField $field): int
    {
        $usual = match ((int) $field->field_type_id) {
            FieldTypeEnum::NUMBER->value, FieldTypeEnum::DATE->value, FieldTypeEnum::TIME->value, FieldTypeEnum::TEL->value => 14,
            FieldTypeEnum::TEXT_AREA->value => 44,
            default => 24,
        };

        return max($usual, min(44, mb_strlen($field->field_display_name) + 4));
    }

    private function writeBooking(Booking $booking, string $path): int
    {
        $record = [
            ...$this->record($booking, $this->unitNames()),
            'owner_phone' => PhoneNumber::display($booking->user?->phone),
            'department_name' => $booking->department?->name,
            'attachments' => ($booking->files()->count() + $booking->images()->count()) ?: null,
        ];
        $workbook = new ExcelWorkbook($path, $this->timezone());

        try {
            $workbook->addSheet(self::DETAILS_SHEET, self::DETAILS_SHEET, ['label' => [self::COLUMNS['serial_number'][0], 30], 'value' => [(string) $record['serial_number'], 90, true]], isForm: true);

            foreach (self::SECTIONS as $title => $names) {
                $this->addLines($workbook, $title, array_map(fn (string $name): array => [self::OTHER_LABELS[$name] ?? self::COLUMNS[$name][0], $record[$name]], $names));
            }

            $this->addLines($workbook, self::ANSWERS_SECTION, $this->answerLines($booking));
            $this->addHistory($workbook, $booking);
            $this->addComments($workbook, $booking);
        } finally {
            $workbook->close();
        }

        return 1;
    }

    private function addLines(ExcelWorkbook $workbook, string $title, array $lines): void
    {
        $lines = array_filter($lines, fn (array $line): bool => filled($line[1]));

        if ($lines === []) {
            return;
        }

        $workbook->addSection(self::DETAILS_SHEET, $title);

        foreach ($lines as [$label, $value]) {
            $workbook->addRow(self::DETAILS_SHEET, ['label' => $label, 'value' => $value]);
        }
    }

    private function answerLines(Booking $booking): array
    {
        $bookingTypeId = (int) $booking->booking_type_id;
        $values = BookingValue::query()->where('booking_id', $booking->id)->orderBy('id')->get();
        $answers = new BookingAnswers([$bookingTypeId]);
        $given = $answers->of($bookingTypeId, $values);
        $lines = [];

        foreach (array_intersect_key($answers->questions($bookingTypeId, $values->pluck('form_field_id')->all()), $given) as $name => $field) {
            $lines[] = [$field->field_display_name, $given[$name]];
        }

        return $lines;
    }

    private function addHistory(ExcelWorkbook $workbook, Booking $booking): void
    {
        $logs = $booking->applicationLog()->with(['actionType:id,display_type', 'user:id,full_name'])->orderBy('created_at')->orderBy('id')->get();
        $statuses = Status::query()->pluck('display_name', 'id');

        $workbook->addSheet(self::HISTORY_SHEET, self::HISTORY_SHEET, self::HISTORY_COLUMNS);

        foreach ($logs as $index => $log) {
            $next = $logs->get($index + 1);

            $workbook->addRow(self::HISTORY_SHEET, [
                'at' => $log->created_at,
                'status' => $statuses[$log->status_id] ?? null,
                'action' => $log->actionType?->display_type,
                'actor' => $log->user?->full_name ?? ($log->source === 'system' ? 'המערכת' : null),
                'hours' => $next === null ? null : round($log->created_at->diffInMinutes($next->created_at) / 60, 1),
            ]);
        }
    }

    private function addComments(ExcelWorkbook $workbook, Booking $booking): void
    {
        $comments = $booking->comments()->with('user:id,full_name,personal_id')->orderBy('created_at')->orderBy('id')->get();

        if ($comments->isEmpty()) {
            return;
        }

        $workbook->addSheet(self::COMMENTS_SHEET, self::COMMENTS_SHEET, self::COMMENT_COLUMNS);

        foreach ($comments as $comment) {
            $workbook->addRow(self::COMMENTS_SHEET, [
                'at' => CarbonImmutable::parse($comment->getRawOriginal('created_at')),
                'author' => $comment->user?->full_name ?? $comment->user?->personal_id ?? 'מבקש',
                'comment' => $comment->comment,
            ]);
        }
    }

    private function keepCopy(AccessScope $scope, string $path, string $fileName, array $event): string
    {
        try {
            return $this->storage->putLocalFileToBucket($path, $fileName, (string) config('filesystems.folder_name.export_report'));
        } catch (\Throwable $e) {
            $error = mb_substr((string) preg_replace('/\?\S+/', '?<redacted>', $e->getMessage()), 0, 500);

            Log::error("BookingReportService: could not keep {$fileName} in the bucket: {$error}");
            $this->audit->denied('report.export', 'report', $fileName, $error, $scope->user, [
                ...$event,
                'result' => 'failed',
                'after' => ['file' => $fileName, ...$event['after']],
            ]);

            throw new DomainError('שמירת הדוח בגיבוי באחסון הקבצים נכשלה, ולכן הקובץ לא נשלח. נסו שוב בעוד כמה דקות.', 503);
        }
    }

    private function record(Booking $booking, array $units): array
    {
        return [
            'uuid' => $booking->uuid,
            'serial_number' => $booking->serial_number === null ? null : (int) $booking->serial_number,
            'booking_type_id' => (int) $booking->booking_type_id,
            'booking_type_label' => $booking->bookingType?->display_name,
            'status_id' => (int) $booking->status_id,
            'status_label' => $booking->status?->display_name,
            'unit_id' => $booking->unit_id === null ? null : (int) $booking->unit_id,
            'unit_name' => $units[$booking->unit_id] ?? null,
            'owner_name' => $booking->user?->full_name,
            'owner_personal_id' => $booking->user?->personal_id,
            'owner_personal_number' => $booking->user?->personal_number,
            'created_at' => $booking->openedAt(),
            'status_changed_at' => $booking->statusSince(),
        ];
    }

    private function unitNames(): array
    {
        return Unit::query()->get()->mapWithKeys(fn (Unit $unit): array => [$unit->id => $unit->displayName()])->all();
    }

    private function reportFilters(array $filters): array
    {
        return array_filter(
            array_intersect_key($filters, array_flip(['q', 'booking_type_id', 'status_id', 'from_created_at', 'to_created_at', 'with_details'])),
            fn (mixed $value): bool => filled($value) && $value !== false
        );
    }

    private function withDetails(array $filters): bool
    {
        return filter_var($filters['with_details'] ?? false, FILTER_VALIDATE_BOOL);
    }

    private function dayStart(string $day, int $plusDays = 0): string
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, $this->timezone())
            ->addDays($plusDays)
            ->setTimezone((string) config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }

    private function timezone(): \DateTimeZone
    {
        return new \DateTimeZone((string) config('app.export_report.timezone'));
    }
}
