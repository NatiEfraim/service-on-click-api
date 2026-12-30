<?php

namespace App\Services;

use App\Domain\Metrics\SubChoice;
use App\Domain\Metrics\TargetRule;
use App\Domain\Workflow\WorkflowMap;
use App\Models\Booking;
use App\Models\BookingValue;
use App\Models\SlaTarget;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class TargetClockService
{
    private const CHUNK = 1000;

    private ?array $rules = null;

    public function __construct(
        private readonly WorkflowMap $map,
        private readonly SubChoiceService $subChoices,
    ) {
    }

    public function rulesOf(int $bookingTypeId): array
    {
        return $this->rules()[$bookingTypeId] ?? [];
    }

    public function stageTargets(array $bookingTypeIds): array
    {
        $targets = [];

        foreach ($bookingTypeIds as $bookingTypeId) {
            foreach ($this->rulesOf($bookingTypeId) as $rule) {
                foreach ($rule->range['stations'] as $stage) {
                    $targets[$bookingTypeId][$stage] = min($rule->hours, $targets[$bookingTypeId][$stage] ?? INF);
                }
            }
        }

        return $targets;
    }

    public function states(Collection $bookings): array
    {
        $states = [];
        $now = now();

        foreach ($bookings->groupBy('booking_type_id') as $bookingTypeId => $ofType) {
            $rules = $this->rulesOf((int) $bookingTypeId);

            if ($rules === []) {
                continue;
            }

            $chosen = $this->chosenKeys($rules, $ofType->modelKeys());

            foreach ($rules as $rule) {
                $running = $ofType->filter(fn (Booking $booking): bool => $rule->runsAt($booking->stationStatus()->value) && $rule->isFor($chosen[$booking->id] ?? []));
                $starts = $this->starts($rule, $running);

                foreach ($running as $booking) {
                    $elapsed = $now->diffInMinutes($starts[$booking->id], true) / 60;
                    $used = $elapsed / $rule->hours;

                    if ($used <= ($states[$booking->id]['used'] ?? -1)) {
                        continue;
                    }

                    $states[$booking->id] = [
                        'from_stage' => $rule->fromStage,
                        'to_stage' => $rule->toStage,
                        'choice_label' => $rule->choice?->label,
                        'target_hours' => $rule->hours,
                        'warn_ratio' => $rule->warnRatio,
                        'elapsed_hours' => $elapsed,
                        'used' => $used,
                        'overdue' => $elapsed > $rule->hours,
                    ];
                }
            }
        }

        return $states;
    }

    public function statesBySerial(Collection $bookings): array
    {
        $states = $this->states($bookings);
        $bySerial = [];

        foreach ($bookings as $booking) {
            if (isset($states[$booking->id])) {
                $bySerial[(int) $booking->serial_number] = $states[$booking->id];
            }
        }

        return $bySerial;
    }

    public function limitToOverdue(Builder $query, bool $overdue): void
    {
        $isOverdue = function (Builder $where): void {
            $where->whereRaw('1 = 0');

            foreach ($this->rules() as $rules) {
                foreach ($rules as $rule) {
                    $where->orWhere(fn (Builder $late) => $this->limitToLate($late, $rule));
                }
            }
        };

        $overdue ? $query->where($isOverdue) : $query->whereNot($isOverdue);
    }

    private function limitToLate(Builder $query, TargetRule $rule): void
    {
        $query->where('booking_type_id', $rule->bookingTypeId)
            ->whereIn(DB::raw(Booking::stationSql()), $rule->range['running'])
            ->whereRaw($this->startSql($rule) . ' < ?', [now()->subSeconds((int) round($rule->hours * 3600))]);

        if ($rule->choice !== null) {
            $this->whereChosen($query, [$rule->choice]);
        } elseif ($rule->choicesWithTheirOwn !== []) {
            $query->whereNot(fn (Builder $chosen) => $this->whereChosen($chosen, $rule->choicesWithTheirOwn));
        }
    }

    private function whereChosen(Builder $query, array $choices): void
    {
        $query->whereHas('bookingValue', fn (Builder $values) => $this->limitToAnswers($values, $choices));
    }

    private function limitToAnswers(Builder $values, array $choices): void
    {
        $values->where(fn (Builder $any) => $any
            ->whereIn('form_field_id', array_merge(...array_map(fn (SubChoice $choice): array => $choice->answerFieldIds, $choices)))
            ->orWhereIn('option_field_id', array_merge(...array_map(fn (SubChoice $choice): array => $choice->answerOptionIds, $choices))));
    }

    private function chosenKeys(array $rules, array $bookingIds): array
    {
        $choices = array_values(array_filter(array_map(fn (TargetRule $rule): ?SubChoice => $rule->choice, $rules)));
        $chosen = [];

        if ($choices === []) {
            return $chosen;
        }

        foreach (array_chunk($bookingIds, self::CHUNK) as $chunk) {
            $answers = BookingValue::query()
                ->whereIn('booking_id', $chunk)
                ->tap(fn (Builder $values) => $this->limitToAnswers($values, $choices))
                ->toBase()
                ->get(['booking_id', 'form_field_id', 'option_field_id']);

            foreach ($answers as $answer) {
                foreach ($choices as $choice) {
                    if (in_array((int) $answer->form_field_id, $choice->answerFieldIds, true) || in_array((int) $answer->option_field_id, $choice->answerOptionIds, true)) {
                        $chosen[(int) $answer->booking_id][$choice->key()] = true;
                    }
                }
            }
        }

        return $chosen;
    }

    private function starts(TargetRule $rule, Collection $bookings): array
    {
        if ($rule->startsAtOpening()) {
            return $bookings->mapWithKeys(fn (Booking $booking): array => [$booking->id => $booking->openedAt()])->all();
        }

        $starts = [];

        foreach (array_chunk($bookings->modelKeys(), self::CHUNK) as $chunk) {
            $rows = Booking::query()->whereKey($chunk)->toBase()->selectRaw('bookings.id, ' . $this->startSql($rule) . ' AS started_at')->pluck('started_at', 'id');

            foreach ($rows as $id => $startedAt) {
                $starts[(int) $id] = Carbon::parse($startedAt);
            }
        }

        return $starts;
    }

    private function startSql(TargetRule $rule): string
    {
        if ($rule->startsAtOpening()) {
            return 'bookings.created_at';
        }

        $since = implode(', ', $rule->range['since']);
        $before = implode(', ', $rule->range['before']);

        return 'COALESCE((SELECT MIN(entry.created_at) FROM application_logs entry'
            . " WHERE entry.booking_id = bookings.id AND entry.status_id IN ({$since})"
            . ' AND NOT EXISTS (SELECT 1 FROM application_logs earlier'
            . " WHERE earlier.booking_id = bookings.id AND earlier.status_id IN ({$before})"
            . ' AND (earlier.created_at > entry.created_at OR (earlier.created_at = entry.created_at AND earlier.id > entry.id)))),'
            . ' bookings.status_changed_at, bookings.updated_at)';
    }

    private function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }

        $this->rules = [];

        foreach (SlaTarget::query()->orderBy('booking_type_id')->orderBy('id')->get()->groupBy(['booking_type_id', 'from_stage', 'to_stage']) as $bookingTypeId => $byStart) {
            foreach ($byStart as $from => $byEnd) {
                foreach ($byEnd as $to => $targets) {
                    $range = $this->map->range((int) $bookingTypeId, $from, $to);

                    if ($range !== null) {
                        $this->rules[(int) $bookingTypeId] = [...$this->rules[(int) $bookingTypeId] ?? [], ...$this->rulesOfRange($targets, $range)];
                    }
                }
            }
        }

        return $this->rules;
    }

    private function rulesOfRange(Collection $targets, array $range): array
    {
        $choices = [];

        foreach ($targets->filter->isOfASubChoice() as $target) {
            $choices[$target->id] = $this->subChoices->find((int) $target->booking_type_id, $target->form_field_id, $target->option_field_id);
        }

        $choices = array_filter($choices);
        $rules = [];

        foreach ($targets as $target) {
            $choice = $choices[$target->id] ?? null;

            if ($target->isOfASubChoice() && $choice === null) {
                continue;
            }

            $rules[] = new TargetRule(
                bookingTypeId: (int) $target->booking_type_id,
                fromStage: $target->from_stage,
                toStage: $target->to_stage,
                hours: $target->target_hours,
                warnRatio: $target->warn_ratio,
                range: $range,
                choice: $choice,
                choicesWithTheirOwn: $choice === null ? array_values($choices) : [],
            );
        }

        return $rules;
    }
}
