<?php

namespace App\Models;

use App\Domain\Workflow\Workflow;
use App\Domain\Workflow\WorkflowMap;
use App\Enums\BookingTypeEnum;
use App\Enums\StatusBookingEnum;
use App\Support\AccessScope;
use App\Support\JsonTimestamp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Booking extends Model
{
    protected $fillable = [
        'uuid',
        'serial_number',
        'unit_id',
        'booking_type_id',
        'department_id',
        'user_id',
        'status_id',
        'version',
        'ext_status_id',
        'parked_status_id',
        'status_source',
        'status_changed_at',
        'is_exported',
        'is_status_exported',
        'is_updated_value',
        'handler_user_id',
        'handler_assigned_at',
        'stage_due_at',
        'needs_infosec_approval',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'status_changed_at' => 'datetime',
        'handler_assigned_at' => 'datetime',
        'stage_due_at' => 'datetime',
        'version' => 'integer',
        'parked_status_id' => 'integer',
        'handler_user_id' => 'integer',
        'is_exported' => 'boolean',
        'is_status_exported' => 'boolean',
        'is_updated_value' => 'boolean',
        'needs_infosec_approval' => 'boolean',
    ];

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $scope = AccessScope::forRequest($user);

        if ($scope->isSuperAdmin()) {
            return $query;
        }

        return $query->where(function (Builder $where) use ($scope, $user): void {
            $where->where('user_id', $user->id)
                ->orWhere(function (Builder $managedBookings) use ($scope): void {
                    $scope->applyToBookings($managedBookings);
                });
        });
    }

    public function handler()
    {
        return $this->belongsTo(User::class, 'handler_user_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function isInDepartmentOf(User $user): bool
    {
        if ($this->department_id === null || !$user->isDepartmentScopedControlOfficer((int) $this->booking_type_id)) {
            return true;
        }

        return (int) $this->department_id === (int) $user->department_id;
    }

    public function scopeOfDepartments(Builder $query, array $departmentIds): Builder
    {
        return $query->where(fn (Builder $where) => $where
            ->whereIn('department_id', $departmentIds)
            ->orWhere(fn (Builder $own) => $own
                ->whereNull('department_id')
                ->whereHas('user', fn (Builder $user) => $user->whereIn('department_id', $departmentIds))));
    }

    public function scopeOpenOrMovedSince(Builder $query, \DateTimeInterface $since): Builder
    {
        return $query->where(fn (Builder $where) => $where
            ->whereNotIn('status_id', StatusBookingEnum::terminalIds())
            ->orWhere('status_changed_at', '>=', $since)
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('status_changed_at')->where('updated_at', '>=', $since)));
    }

    protected static function booted()
    {
        parent::boot();
        static::creating(function (Booking $booking) {
            if (empty($booking->uuid)) {
                $booking->uuid = (string) Str::uuid();
            }
        });

        static::created(function (Booking $booking) {
            if (is_null($booking->serial_number)) {
                $booking->serial_number = rand(100, 999) . $booking->id;
                $booking->saveQuietly();
            }
        });

        static::deleting(function (Booking $booking) {
            $booking->images->each(function (Image $image) {
                $image->delete();
            });

            $booking->files->each(function (File $file) {
                $file->delete();
            });
        });
    }

    public function formatDate(?string $date): ?string
    {
        return $date ? Carbon::parse($date)->format('Y-m-d') : null;
    }

    public function getCreatedAtAttribute($value): ?string
    {
        return $this->formatDate($value);
    }

    public function getUpdatedAtAttribute($value): ?string
    {
        return $this->formatDate($value);
    }

    public function statusEnum(): StatusBookingEnum
    {
        return StatusBookingEnum::from((int) $this->status_id);
    }

    public function waitsAtItsStation(): bool
    {
        return $this->statusEnum()->isPendingForSupplier()
            || ($this->statusEnum() === StatusBookingEnum::WAITING_FOR_EXTERNAL_PARTY
                && in_array((int) $this->booking_type_id, BookingTypeEnum::waitingForExternalPartyBookingTypeIds(), true));
    }

    public function positionStatus(): StatusBookingEnum
    {
        return $this->waitsAtItsStation()
            ? StatusBookingEnum::tryFrom((int) $this->parked_status_id) ?? StatusBookingEnum::RECEIVED
            : $this->statusEnum();
    }

    public function holdStatus(): ?StatusBookingEnum
    {
        return $this->waitsAtItsStation() ? $this->statusEnum() : null;
    }

    public function statusBeforeCancellation(): ?StatusBookingEnum
    {
        if ($this->statusEnum() !== StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL) {
            return null;
        }

        return StatusBookingEnum::tryFrom((int) $this->parked_status_id) ?? StatusBookingEnum::RECEIVED;
    }

    public function stationStatus(): StatusBookingEnum
    {
        return $this->statusBeforeCancellation() ?? $this->positionStatus();
    }

    public function remembersItsStation(): bool
    {
        return $this->waitsAtItsStation() || $this->statusBeforeCancellation() !== null;
    }

    public function keepFurtherStation(): void
    {
        if (!$this->remembersItsStation()) {
            return;
        }

        $known = $this->stationStatus();

        $last = $this->statusHistory()->reorder()
            ->whereIn('status_id', $this->waitsAtItsStation() ? StatusBookingEnum::parkableIds() : StatusBookingEnum::cancelableByUserIds())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('status_id');

        $last = StatusBookingEnum::tryFrom((int) $last);

        if ($last === null || $last->getPosition() <= $known->getPosition()) {
            return;
        }

        static::withoutTimestamps(fn () => $this->forceFill(['parked_status_id' => $last->value, 'version' => (int) $this->version + 1])->save());
    }

    public function hasRefusedCancellation(): bool
    {
        return $this->applicationShowsACancellationRequest()
            && !$this->statusEnum()->isTerminal()
            && $this->statusEnum() !== StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL;
    }

    public function commentMaxLength(): int
    {
        return $this->applicationShowsACancellationRequest() ? Workflow::REFUSED_CANCELLATION_COMMENT_MAX_LENGTH : Workflow::COMMENT_MAX_LENGTH;
    }

    private function applicationShowsACancellationRequest(): bool
    {
        return (int) $this->ext_status_id === StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL->value;
    }

    public function parkedStatusFor(StatusBookingEnum $target): ?int
    {
        if ($target === StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL) {
            $before = $this->positionStatus();

            return $before->canBeCanceledByUser() ? $before->value : null;
        }

        if (!$target->isPendingForSupplier() && $target !== StatusBookingEnum::WAITING_FOR_EXTERNAL_PARTY) {
            return null;
        }

        $position = $this->positionStatus();

        return $position->canBeParked() ? $position->value : null;
    }

    public static function positionSql(): string
    {
        $holds = implode(', ', StatusBookingEnum::holdIds());
        $received = StatusBookingEnum::RECEIVED->value;
        $externalPartyWait = StatusBookingEnum::WAITING_FOR_EXTERNAL_PARTY->value;
        $externalPartyTypeIds = implode(', ', BookingTypeEnum::waitingForExternalPartyBookingTypeIds() ?: [0]);

        return "CASE WHEN bookings.status_id IN ({$holds})"
            . " OR (bookings.status_id = {$externalPartyWait} AND bookings.booking_type_id IN ({$externalPartyTypeIds}))"
            . " THEN COALESCE(bookings.parked_status_id, {$received}) ELSE bookings.status_id END";
    }

    public static function stationSql(): string
    {
        $cancellation = StatusBookingEnum::WAITING_FOR_CANCELLATION_APPROVAL->value;
        $received = StatusBookingEnum::RECEIVED->value;

        return "CASE WHEN bookings.status_id = {$cancellation} THEN COALESCE(bookings.parked_status_id, {$received}) ELSE " . self::positionSql() . ' END';
    }

    public function scopeAtPosition(Builder $query, array $statusIds): Builder
    {
        return $query->whereIn(DB::raw(self::positionSql()), $statusIds);
    }

    public function israelTime(string $column): ?string
    {
        $value = $this->getRawOriginal($column);

        return $value ? Carbon::parse($value)->setTimezone(JsonTimestamp::FILE_TIMEZONE)->toIso8601String() : null;
    }

    public function openedAt(): Carbon
    {
        return Carbon::parse($this->getRawOriginal('created_at'));
    }

    public function statusSince(): Carbon
    {
        return $this->status_changed_at ?? Carbon::parse($this->getRawOriginal('updated_at'));
    }

    public function statusHistory()
    {
        return $this->hasMany(ApplicationLog::class)->whereNotNull('status_id')->orderBy('created_at')->orderBy('id');
    }

    public function passedStations(): ?array
    {
        $status = $this->statusEnum();

        return $status->isTerminal()
            ? app(WorkflowMap::class)->passedBeforeStop((int) $this->booking_type_id, $status, $this->statusHistory()->pluck('status_id')->all())
            : null;
    }

    public function syncConflicts()
    {
        return $this->hasMany(SyncConflict::class);
    }

    public function isSentToApplication(): bool
    {
        return (bool) $this->is_exported && (bool) $this->is_status_exported && !$this->is_updated_value;
    }

    public function scopeSentToApplication(Builder $query): Builder
    {
        return $query->where('is_exported', true)->where('is_status_exported', true)->where('is_updated_value', false);
    }

    public function scopeWaitingForApplication(Builder $query): Builder
    {
        return $query->where(fn (Builder $w) => $w
            ->where('is_exported', false)
            ->orWhere('is_status_exported', false)
            ->orWhere('is_updated_value', true));
    }

    public static function markValuesAsUpdated(int $bookingId): void
    {
        static::query()
            ->whereKey($bookingId)
            ->update(['is_updated_value' => true]);
    }

    public static function markAsExported(array $bookingIds, \DateTimeInterface $exportStartedAt): void
    {
        foreach (array_chunk($bookingIds, 1000) as $chunk) {
            static::query()
                ->whereIn('id', $chunk)
                ->where('updated_at', '<', $exportStartedAt)
                ->toBase()
                ->update([
                    'is_exported' => true,
                    'is_status_exported' => true,
                    'is_updated_value' => false,
                ]);
        }
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function bookingType()
    {
        return $this->belongsTo(BookingType::class, 'booking_type_id');
    }

    public function status()
    {
        return $this->belongsTo(Status::class, 'status_id');
    }

    public function bookingValue()
    {
        return $this->hasMany(BookingValue::class);
    }

    public function supplierDetails()
    {
        return $this->hasOne(BookingSupplierDetail::class);
    }

    public function applicationLog()
    {
        return $this->hasMany(ApplicationLog::class);
    }
    public function viceApprovers()
    {
        return $this->hasMany(ViceApproverHasBooking::class);
    }
    public function lastViceApprover(): ?ViceApproverHasBooking
    {
        return $this->viceApprovers
            ->where('is_deleted', false)
            ->sortBy([['updated_at', 'desc'], ['id', 'desc']])
            ->first();
    }
    public function comments()
    {
        return $this->hasMany(Comment::class);
    }
    public function images()
    {
        return $this->belongsToMany(Image::class, 'booking_has_images', 'booking_id', 'image_id')
            ->withPivot('form_field_id')
            ->withTimestamps();
    }

    public function files()
    {
        return $this->belongsToMany(File::class, 'booking_has_files', 'booking_id', 'file_id')
            ->withPivot('form_field_id')
            ->withTimestamps();
    }
}
