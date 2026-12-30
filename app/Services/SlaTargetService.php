<?php

namespace App\Services;

use App\Domain\Metrics\SubChoice;
use App\Domain\Workflow\WorkflowMap;
use App\Enums\BookingStageEnum;
use App\Exceptions\DomainError;
use App\Models\BookingType;
use App\Models\SlaTarget;
use App\Support\AccessScope;
use Illuminate\Support\Facades\DB;

class SlaTargetService
{
    public const MIN_HOURS = 1;

    public const MAX_HOURS = 24 * 180;

    private const WHOLE_DOMAIN = '';

    public function __construct(
        private readonly AuditService $audit,
        private readonly WorkflowMap $map,
        private readonly SubChoiceService $subChoices,
    ) {
    }

    public function list(AccessScope $scope): array
    {
        return $this->of($scope->isSuperAdmin() ? null : $scope->managedBookingTypeIds());
    }

    public function of(?array $bookingTypeIds): array
    {
        return SlaTarget::query()
            ->when($bookingTypeIds !== null, fn ($query) => $query->whereIn('booking_type_id', $bookingTypeIds))
            ->orderBy('booking_type_id')
            ->orderBy('id')
            ->get()
            ->sortBy($this->order(...))
            ->map($this->row(...))
            ->values()
            ->all();
    }

    public function form(AccessScope $scope, int $bookingTypeId): array
    {
        if (!$this->maySet($scope, $bookingTypeId)) {
            throw new DomainError('יעדי הטיפול של התחום מוצגים למנהל מערכת ולמפקד המחנה של התחום', 403);
        }

        return [
            'booking_type_id' => $bookingTypeId,
            'from_stages' => $this->map->fromStages($bookingTypeId),
            'to_stages' => $this->map->toStages($bookingTypeId),
            'questions' => $this->subChoices->questions($bookingTypeId),
            'targets' => $this->of([$bookingTypeId]),
        ];
    }

    public function set(
        AccessScope $scope,
        int $bookingTypeId,
        ?float $hours,
        float $warnRatio = 0.8,
        string $from = WorkflowMap::RECEIVED,
        string $to = BookingStageEnum::CLOSED->value,
        ?array $choices = null,
    ): array {
        if (!$this->maySet($scope, $bookingTypeId)) {
            $this->audit->denied('config.sla_target.set', 'sla_target', $bookingTypeId, 'no_permission', $scope->user, ['booking_type_id' => $bookingTypeId]);

            throw new DomainError('הגדרת יעד טיפול שמורה למנהל מערכת ולמפקד המחנה של התחום', 403);
        }

        if ($this->map->range($bookingTypeId, $from, $to) === null) {
            throw new DomainError('שלב ההתחלה חייב להיות לפני שלב הסיום במסלול של התחום', 422);
        }

        if ($warnRatio <= 0 || $warnRatio >= 1) {
            throw new DomainError('סף ההתראה המוקדמת חייב להיות בין 0 ל-1', 422);
        }

        $wanted = [self::WHOLE_DOMAIN => ['hours' => $this->checkedHours($hours), 'choice' => null], ...$this->wantedChoices($bookingTypeId, $choices ?? [])];

        return DB::transaction(function () use ($scope, $bookingTypeId, $hours, $warnRatio, $from, $to, $choices, $wanted): array {
            BookingType::query()->whereKey($bookingTypeId)->lockForUpdate()->first();

            $saved = SlaTarget::query()
                ->where('booking_type_id', $bookingTypeId)
                ->where('from_stage', $from)
                ->where('to_stage', $to)
                ->get()
                ->keyBy(fn (SlaTarget $target): string => $this->subChoiceOf($target)?->key() ?? ($target->isOfASubChoice() ? "unknown:{$target->id}" : self::WHOLE_DOMAIN));

            foreach ($choices === null ? [] : $saved->keys()->diff(array_keys($wanted)) as $key) {
                $wanted[$key] = ['hours' => null, 'choice' => $this->subChoiceOf($saved[$key])];
            }

            foreach ($wanted as $key => ['hours' => $wantedHours, 'choice' => $choice]) {
                $this->write($scope, $saved->get($key) ?? new SlaTarget([
                    'booking_type_id' => $bookingTypeId,
                    'from_stage' => $from,
                    'to_stage' => $to,
                    'form_field_id' => $choice?->formFieldId,
                    'option_field_id' => $choice?->optionFieldId,
                ]), $choice, $wantedHours, $warnRatio);
            }

            return [
                'saved' => true,
                'booking_type_id' => $bookingTypeId,
                'target_hours' => $hours,
                'warn_ratio' => $hours === null ? null : $warnRatio,
                'targets' => $this->of([$bookingTypeId]),
            ];
        });
    }

    private function maySet(AccessScope $scope, int $bookingTypeId): bool
    {
        return $scope->can('targets.manage') && ($scope->isSuperAdmin() || in_array($bookingTypeId, $scope->commandedBookingTypeIds(), true));
    }

    private function wantedChoices(int $bookingTypeId, array $rows): array
    {
        $wanted = [];

        foreach ($rows as $row) {
            $choice = $this->subChoices->find($bookingTypeId, $row['form_field_id'] ?? null, $row['option_field_id'] ?? null)
                ?? throw new DomainError('הבחירה שנשלחה אינה קיימת בטופס של התחום', 422);

            $wanted[$choice->key()] = ['hours' => $this->checkedHours($row['target_hours'] ?? null), 'choice' => $choice];
        }

        return $wanted;
    }

    private function checkedHours(int|float|string|null $hours): ?float
    {
        if ($hours === null) {
            return null;
        }

        if ($hours < self::MIN_HOURS || $hours > self::MAX_HOURS) {
            throw new DomainError('יעד הטיפול חייב להיות בין שעה אחת ל-180 יום', 422);
        }

        return (float) $hours;
    }

    private function write(AccessScope $scope, SlaTarget $target, ?SubChoice $choice, ?float $hours, float $warnRatio): void
    {
        $before = $target->exists ? $target->only(['target_hours', 'warn_ratio']) : null;
        $after = $hours === null ? null : ['target_hours' => $hours, 'warn_ratio' => $warnRatio];

        if ($before === $after) {
            return;
        }

        $hours === null
            ? $target->delete()
            : $target->fill([...$after, 'set_by' => $scope->user->actorId()])->save();

        $about = ['from_stage' => $target->from_stage, 'to_stage' => $target->to_stage, 'choice' => $choice?->label];

        $this->audit->record([
            'action' => $hours === null ? 'config.sla_target.remove' : 'config.sla_target.set',
            'entity_type' => 'sla_target',
            'entity_id' => $target->booking_type_id,
            'booking_type_id' => (int) $target->booking_type_id,
            'before' => $before === null ? null : [...$about, ...$before],
            'after' => $after === null ? null : [...$about, ...$after],
        ], $scope->user);
    }

    private function subChoiceOf(SlaTarget $target): ?SubChoice
    {
        return $target->isOfASubChoice()
            ? $this->subChoices->find((int) $target->booking_type_id, $target->form_field_id, $target->option_field_id)
            : null;
    }

    private function order(SlaTarget $target): array
    {
        $bookingTypeId = (int) $target->booking_type_id;

        return [
            $bookingTypeId,
            array_search($target->from_stage, $this->map->fromStages($bookingTypeId), true),
            array_search($target->to_stage, $this->map->toStages($bookingTypeId), true),
            $target->isOfASubChoice(),
            $target->id,
        ];
    }

    private function row(SlaTarget $target): array
    {
        return [
            'booking_type_id' => (int) $target->booking_type_id,
            'from_stage' => $target->from_stage,
            'to_stage' => $target->to_stage,
            'form_field_id' => $target->form_field_id,
            'option_field_id' => $target->option_field_id,
            'choice_label' => $this->subChoiceOf($target)?->label,
            'target_hours' => $target->target_hours,
            'warn_ratio' => $target->warn_ratio,
            'set_by' => $target->set_by,
        ];
    }
}
