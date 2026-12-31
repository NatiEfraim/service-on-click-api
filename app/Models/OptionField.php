<?php

namespace App\Models;

use App\Enums\FormFieldEnum;
use App\Enums\SystemDomainEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class OptionField extends Model
{
    protected $fillable = [
        'uuid',
        'name',
        'category_name',
        'form_field_id',
        'field_type_id',
        'has_category',
        'payload_section_id',
        'option_field_id',
        'is_input',
        'gender',
        'is_active',
        'code',
        'department_id',
    ];

    protected $casts = [
        'has_category' => 'boolean',
        'is_input' => 'boolean',
        'is_active' => 'boolean',
        'payload_section_id' => 'integer',
    ];

    protected $hidden = [
        'created_at',
        'updated_at',
    ];

    public const MOBILE_SHARED_MAX = 10000;
    public const WEB_CREATED_FLOOR = 50001;

    public const OTHER_FAULT = 'אחר';

    public static function listed(Collection $options): Collection
    {
        return $options->sortBy(fn (OptionField $option): array => [(int) $option->isOtherFault(), (int) $option->id])->values();
    }

    private function isOtherFault(): bool
    {
        return $this->name === self::OTHER_FAULT && in_array((int) $this->form_field_id, self::constructionFaultFieldIds(), true);
    }

    private static function constructionFaultFieldIds(): array
    {
        return [
            FormFieldEnum::CONSTRUCTION_ELECTRICITY->getFormFieldId(),
            FormFieldEnum::CONSTRUCTION_STRUCTURE->getFormFieldId(),
            FormFieldEnum::CONSTRUCTION_AC->getFormFieldId(),
            FormFieldEnum::CONSTRUCTION_PLUMBING->getFormFieldId(),
        ];
    }

    public static function nextSeededIdFor(SystemDomainEnum $domain): int
    {
        [$floor, $ceiling] = $domain->optionRange();

        $next = max($floor, 1 + (int) self::query()->whereBetween('id', [$floor, $ceiling])->max('id'));

        if ($next > $ceiling) {
            throw new \RuntimeException("OptionField: the {$domain->value} option block {$floor}-{$ceiling} is full.");
        }

        return $next;
    }

    public static function nextWebCreatedId(): int
    {
        return max(self::WEB_CREATED_FLOOR, 1 + (int) self::query()->max('id'));
    }

    protected static function booted()
    {
        parent::boot();
        static::creating(function (OptionField $optionField) {
            if (empty($optionField->uuid)) {
                $optionField->uuid = (string) Str::uuid();
            }
        });
    }

    public function formField()
    {
        return $this->belongsTo(FormField::class, 'form_field_id');
    }

    public function department()
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function fieldType()
    {
        return $this->belongsTo(FieldType::class, 'field_type_id');
    }

    public function parentOptionField()
    {
        return $this->belongsTo(OptionField::class, 'option_field_id');
    }

    public function childOptionField()
    {
        return $this->hasMany(OptionField::class, 'option_field_id')->where('option_fields.is_active', true);
    }
    public function bookingValue()
    {
        return $this->hasMany(BookingValue::class);
    }
}
