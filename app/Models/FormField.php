<?php

namespace App\Models;

use App\Enums\BookingTypeEnum;
use App\Enums\FormSectionEnum;
use App\Enums\SystemDomainEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class FormField extends Model
{
    protected $fillable = [
        'unit_id',
        'booking_type_id',
        'field_name',
        'field_display_name',
        'field_type_id',
        'field_validations',
        'is_required',
        'payload_section_id',
        'editable',
        'version',
        'position',
        'is_active',
        'form_field_id',
        'is_input',
        'section',
        'col_span',
        'lookup_source',
        'autofill_key',
        'hint',
        'help_url',
        'autofill_locked',
        'depends_on',
        'options_source',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'field_validations' => 'array',
        'editable' => 'boolean',
        'is_required' => 'boolean',
        'is_input' => 'boolean',
        'payload_section_id' => 'integer',
        'version' => 'integer',
        'position' => 'integer',
        'is_active' => 'boolean',
        'col_span' => 'integer',
        'autofill_locked' => 'boolean',
        'depends_on' => 'array',
    ];

    public const CUSTOM_PREFIX = 'int_';

    public const MOBILE_OWNED_PREFIX = 'vice_approver_handler_';

    public const OFFICER_FIELDS_WITH_DEPARTMENTS = [
        106 => BookingTypeEnum::OUT_UNIT_FOOD_BOOKING,
        107 => BookingTypeEnum::TRANSPORTATION_BOOKING,
    ];

    public const OFFICER_FIELDS_WITH_NAMES = [
        109 => BookingTypeEnum::CAR_BOOKING,
        110 => BookingTypeEnum::CAR_MAINTENANCE_BOOKING,
        111 => BookingTypeEnum::EQUIPMENT_BOOKING_MALE,
        112 => BookingTypeEnum::EQUIPMENT_BOOKING_FEMALE,
        113 => BookingTypeEnum::BARBER_BOOKING,
        114 => BookingTypeEnum::IN_UNIT_FOOD_BOOKING,
        115 => BookingTypeEnum::CONSTRUCTION_BOOKING,
    ];

    public const IN_UNIT_SUPPLY_ADDRESS_ID = 108;

    public const MOBILE_SHARED_MAX = 1000;
    public const WEB_CREATED_FLOOR = 5001;

    public static function nextSeededIdFor(SystemDomainEnum $domain): int
    {
        [$floor, $ceiling] = $domain->fieldRange();

        $next = max($floor, 1 + (int) self::query()->whereBetween('id', [$floor, $ceiling])->max('id'));

        if ($next > $ceiling) {
            throw new \RuntimeException("FormField: the {$domain->value} field block {$floor}-{$ceiling} is full.");
        }

        return $next;
    }

    public static function nextWebCreatedId(): int
    {
        return max(self::WEB_CREATED_FLOOR, 1 + (int) self::query()->max('id'));
    }

    public function placeAfter(self $previous): void
    {
        $order = self::query()
            ->where('unit_id', $this->unit_id)
            ->where('booking_type_id', $this->booking_type_id)
            ->whereKeyNot($this->id)
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        array_splice($order, array_search($previous->id, $order) + 1, 0, [$this->id]);

        foreach ($order as $index => $fieldId) {
            self::query()->whereKey($fieldId)->toBase()->update(['position' => ($index + 1) * 10]);
        }

        $this->refresh();
    }

    public function isCustom(): bool
    {
        return str_starts_with((string) $this->field_name, self::CUSTOM_PREFIX);
    }

    public static function officerFieldNames(): array
    {
        return array_map(
            fn (BookingTypeEnum $type): string => self::MOBILE_OWNED_PREFIX . $type->getBookingTypeName(),
            self::OFFICER_FIELDS_WITH_DEPARTMENTS + self::OFFICER_FIELDS_WITH_NAMES,
        );
    }

    public function isMobileOwned(): bool
    {
        return str_starts_with((string) $this->field_name, self::MOBILE_OWNED_PREFIX);
    }

    public function sectionEnum(): FormSectionEnum
    {
        return FormSectionEnum::tryFrom((string) $this->section) ?? FormSectionEnum::REQUESTER;
    }

    public function isHandlerField(): bool
    {
        return $this->sectionEnum() === FormSectionEnum::HANDLER;
    }

    public function scopeSection(Builder $query, FormSectionEnum $section): Builder
    {
        return $query->where('section', $section->value);
    }

    public function normalizedValidations(): ?array
    {
        $raw = $this->field_validations;

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($raw) || $raw === []) {
            return null;
        }

        $rules = [];

        foreach ($raw as $rule => $message) {
            if (is_string($rule) && trim($rule) !== '') {
                $rules[trim($rule)] = is_scalar($message) ? (string) $message : '';
            }
        }

        return $rules === [] ? null : $rules;
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class, 'unit_id');
    }

    public function bookingType()
    {
        return $this->belongsTo(BookingType::class, 'booking_type_id');
    }

    public function fieldType()
    {
        return $this->belongsTo(FieldType::class, 'field_type_id');
    }

    public function bookingValue()
    {
        return $this->hasMany(BookingValue::class);
    }

    public function bookingFilter()
    {
        return $this->hasMany(BookingFilter::class);
    }
    public function systemReferenceHasFormField():HasMany
    {
        return $this->hasMany(SystemReferenceHasFormField::class);
    }

    public function optionField()
    {
        return $this->hasMany(OptionField::class)->where('option_fields.is_active', true);
    }

    public function systemReferences()
    {
        return $this->belongsToMany(SystemReference::class, 'system_reference_has_form_fields', 'form_field_id', 'system_reference_id');
    }

    protected static function booted()
    {
        parent::boot();

        static::creating(function (FormField $formField) {
            if (empty($formField->uuid)) {
                $formField->uuid = (string) Str::uuid();
            }
        });
    }

    public function parentFormField()
    {
        return $this->belongsTo(FormField::class, 'form_field_id');
    }

    public function childFormFields()
    {
        return $this->hasMany(FormField::class, 'form_field_id')->where('form_fields.is_active', true);
    }
}
