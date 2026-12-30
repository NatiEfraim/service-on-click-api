<?php

namespace Tests\Unit;

use App\Domain\Metrics\BottleneckAnalyzer;
use App\Domain\Workflow\Workflow;
use PHPUnit\Framework\TestCase;

/** Stage analysis against the targets that run on the bookings (which target runs is TargetClockService's work). No framework, no database. */
class BottleneckAnalyzerTest extends TestCase
{
    private const NOW = 1_000_000;
    private const HOUR = 3600;

    /** The intervals: booking 1 (type 1) waited 10h for the final answer and has been 90h in the realization; 2 is fresh; 3 is a closed stay; 9 is another type without a target. */
    private function intervals(): array
    {
        $n = self::NOW;
        $h = self::HOUR;

        return [
            ['booking_id' => 1, 'booking_type_id' => 1, 'status_id' => 1, 'entered_at' => $n - 100 * $h, 'left_at' => $n - 90 * $h, 'created_at' => $n - 100 * $h, 'handler' => 'יוסי'],
            ['booking_id' => 1, 'booking_type_id' => 1, 'status_id' => 3, 'entered_at' => $n - 90 * $h, 'left_at' => null, 'created_at' => $n - 100 * $h],
            ['booking_id' => 2, 'booking_type_id' => 1, 'status_id' => 3, 'entered_at' => $n - 2 * $h, 'left_at' => null, 'created_at' => $n - 20 * $h],
            ['booking_id' => 3, 'booking_type_id' => 1, 'status_id' => 1, 'entered_at' => $n - 30 * $h, 'left_at' => $n - 10 * $h, 'created_at' => $n - 30 * $h, 'handler' => 'יוסי'],
            ['booking_id' => 9, 'booking_type_id' => 5, 'status_id' => 3, 'entered_at' => $n - 300 * $h, 'left_at' => null, 'created_at' => $n - 300 * $h],
        ];
    }

    /** Type 1 has a target of 48 hours from the opening until the closing; how long each open booking has used of it. @param array<int, float> $usedHours booking => hours */
    private function analyzer(array $usedHours): BottleneckAnalyzer
    {
        return new BottleneckAnalyzer(
            new Workflow(),
            [1 => ['approver' => 48.0, 'realization' => 48.0]],
            array_map(fn (float $hours): array => ['target_hours' => 48.0, 'warn_ratio' => 0.8, 'used' => $hours / 48, 'overdue' => $hours > 48], $usedHours),
        );
    }

    /** @return array<string, mixed> the entry of a stage */
    private function stage(array $result, string $stage): array
    {
        return array_values(array_filter($result, fn (array $row): bool => $row['stage'] === $stage))[0];
    }

    public function test_overdue_is_what_the_target_of_the_booking_says(): void
    {
        $realization = $this->stage($this->analyzer([1 => 100, 2 => 20])->analyze($this->intervals(), self::NOW), 'realization');

        $this->assertSame(3, $realization['open_count'], 'two booking types wait in the stage');
        $this->assertSame(1, $realization['breached_open']);
        $this->assertSame(0, $realization['near_breach_open']);
        $this->assertSame([1], $realization['overdue_booking_ids']);
        $this->assertNotContains(9, $realization['overdue_booking_ids'], 'a type without a target is never overdue');
        $this->assertSame('warning', $realization['severity']);
        $this->assertNull($realization['target_hours'], 'the stage mixes booking types, so there is no single target to show');
    }

    public function test_a_stage_that_closed_stays_are_measured_in_has_a_median_and_an_average(): void
    {
        $decision = $this->stage($this->analyzer([])->analyze($this->intervals(), self::NOW), 'approver');

        $this->assertSame(15.0, $decision['median_hours']);
        $this->assertSame(15.0, $decision['avg_hours']);
        $this->assertSame('ok', $decision['severity'], 'nothing waits there and its type has a target');
        $this->assertSame(48.0, $decision['target_hours']);
        $this->assertSame(['יוסי' => 2], $decision['top_handlers']);
    }

    public function test_the_stays_of_the_two_stations_before_count_as_one_station(): void
    {
        $n = self::NOW;
        $h = self::HOUR;

        $stages = (new BottleneckAnalyzer(new Workflow()))->analyze([
            ['booking_id' => 1, 'booking_type_id' => 1, 'status_id' => 1, 'entered_at' => $n - 30 * $h, 'left_at' => $n - 20 * $h, 'created_at' => $n - 30 * $h],
            ['booking_id' => 1, 'booking_type_id' => 1, 'status_id' => 15, 'entered_at' => $n - 20 * $h, 'left_at' => null, 'created_at' => $n - 30 * $h],
        ], $n);

        $this->assertSame(['approver'], array_column($stages, 'stage'));
        $this->assertSame([1, 10.0], [$stages[0]['open_count'], $stages[0]['median_hours']]);
    }

    public function test_without_any_target_there_is_no_severity(): void
    {
        $this->assertSame('no_target', (new BottleneckAnalyzer(new Workflow()))->analyze($this->intervals(), self::NOW)[0]['severity']);
    }

    public function test_a_stage_outside_the_range_of_the_target_has_no_severity(): void
    {
        $stages = (new BottleneckAnalyzer(new Workflow(), [1 => ['approver' => 24.0]]))->analyze($this->intervals(), self::NOW);

        $this->assertSame(['ok', 24.0], [$this->stage($stages, 'approver')['severity'], $this->stage($stages, 'approver')['target_hours']]);
        $this->assertSame(['no_target', null], [$this->stage($stages, 'realization')['severity'], $this->stage($stages, 'realization')['breached_open']]);
    }

    public function test_a_booking_close_to_its_target_warns(): void
    {
        $realization = $this->stage($this->analyzer([1 => 40, 2 => 10])->analyze($this->intervals(), self::NOW), 'realization');

        $this->assertSame([0, 1, 'warning'], [$realization['breached_open'], $realization['near_breach_open'], $realization['severity']]);
    }

    public function test_two_overdue_of_three_waiting_is_critical(): void
    {
        $intervals = $this->intervals();
        $intervals[] = ['booking_id' => 4, 'booking_type_id' => 1, 'status_id' => 3, 'entered_at' => self::NOW - 5 * self::HOUR, 'left_at' => null, 'created_at' => self::NOW - 60 * self::HOUR];

        $realization = $this->stage($this->analyzer([1 => 100, 2 => 20, 4 => 60])->analyze($intervals, self::NOW), 'realization');

        $this->assertSame('critical', $realization['severity']);
    }

    public function test_percentile(): void
    {
        $this->assertSame(9.1, BottleneckAnalyzer::percentile([1, 2, 3, 4, 5, 6, 7, 8, 9, 10], 90));
        $this->assertNull(BottleneckAnalyzer::percentile([], 50));
    }
}
