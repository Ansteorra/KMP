<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services\Training;

use App\Services\Training\TrainingScenarioPlanner;
use Cake\TestSuite\TestCase;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

class TrainingScenarioPlannerTest extends TestCase
{
    public function testEventWeekendsStayInsideHorizonAndStartOnFridays(): void
    {
        $asOf = new DateTimeImmutable('2026-12-02', new DateTimeZone('UTC'));
        $events = (new TrainingScenarioPlanner())->eventWeekends($asOf, 4, 16);

        $this->assertCount(16, $events);
        $limit = $asOf->modify('+4 months');
        foreach ($events as $event) {
            $this->assertSame('Fri', $event['start']->format('D'));
            $this->assertSame('Sun', $event['end']->format('D'));
            $this->assertGreaterThanOrEqual($asOf, $event['start']);
            $this->assertLessThan($limit, $event['end']);
        }
    }

    public function testEventPlanningRejectsMoreThanTwentyFiveEventsOrLongHorizons(): void
    {
        $planner = new TrainingScenarioPlanner();
        $asOf = new DateTimeImmutable('2026-12-02');

        $this->expectException(InvalidArgumentException::class);
        $planner->eventWeekends($asOf, 4, 26);
    }

    public function testEventPlanningRejectsHorizonPastSixMonths(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new TrainingScenarioPlanner())->eventWeekends(new DateTimeImmutable('2026-12-02'), 7, 10);
    }

    public function testRecommendationMixCoversTrainingLessons(): void
    {
        $plan = (new TrainingScenarioPlanner(20261202))->recommendationPlan(100, 56, 120, 25);
        $byType = array_count_values(array_column($plan, 'type'));

        $this->assertCount(100, $plan);
        $memberTotal = ($byType[TrainingScenarioPlanner::REC_MEMBER] ?? 0)
            + ($byType[TrainingScenarioPlanner::REC_DUPLICATE] ?? 0);
        $this->assertGreaterThanOrEqual(50, $memberTotal, 'At least half target training members.');
        $this->assertGreaterThan(0, $byType[TrainingScenarioPlanner::REC_OUTSIDER] ?? 0);
        $this->assertGreaterThan(0, $byType[TrainingScenarioPlanner::REC_MISSPELLED] ?? 0);

        $groups = [];
        foreach ($plan as $entry) {
            if ($entry['type'] === TrainingScenarioPlanner::REC_DUPLICATE) {
                $groups[$entry['group']][] = [$entry['member'], $entry['award']];
            }
        }
        $this->assertNotEmpty($groups);
        foreach ($groups as $members) {
            $this->assertGreaterThanOrEqual(2, count($members));
            $this->assertCount(1, array_unique(array_map('serialize', $members)), 'Group shares member and award.');
        }
    }

    public function testRecommendationPlanIsRepeatableForASeed(): void
    {
        $first = (new TrainingScenarioPlanner(7))->recommendationPlan(40, 10, 10, 5);
        $second = (new TrainingScenarioPlanner(7))->recommendationPlan(40, 10, 10, 5);

        $this->assertSame($first, $second);
    }

    public function testMisspellingsNeverMatchTheRealName(): void
    {
        foreach (['Eirik Kingdom Seneschal Demoer', 'Ástríðr of Kaupang', 'Joan Grey', 'Ívarr Deep-Minded'] as $name) {
            for ($variant = 0; $variant < 8; $variant++) {
                $misspelled = TrainingScenarioPlanner::misspell($name, $variant);
                $this->assertNotSame(mb_strtolower($name), mb_strtolower($misspelled));
                $this->assertNotSame('', trim($misspelled));
            }
        }
    }

    public function testLocalEventTimesConvertToUtc(): void
    {
        $local = new DateTimeImmutable('2026-12-04 17:00:00');
        $utc = TrainingScenarioPlanner::toUtc($local, 'America/Chicago');

        $this->assertSame('2026-12-04 23:00:00', $utc->format('Y-m-d H:i:s'));
    }

    public function testHireStartsInsideAWarrantPeriodOrIsSkipped(): void
    {
        $day = fn(string $date): DateTimeImmutable => new DateTimeImmutable($date, new DateTimeZone('America/Chicago'));
        $start = fn(string $asOf, string $wanted, array $periods): ?string => TrainingScenarioPlanner::hireStart(
            $day($asOf),
            $day($wanted),
            array_map(fn(array $period): array => [$day($period[0]), $day($period[1])], $periods),
        )?->format('Y-m-d');
        // The POC rehearsal on 2026-12-09: the last copied period ends 2027-01-08.
        $periods = [['2026-01-26', '2026-07-10'], ['2026-07-11', '2027-01-08']];

        $this->assertSame('2026-12-23', $start('2026-12-09', '2026-12-23', $periods), 'A covered day is kept.');
        $this->assertSame(
            '2027-01-07',
            $start('2026-12-09', '2027-01-08', $periods),
            'A period must end after the start, so its end day moves the hire back a day.',
        );
        $this->assertSame('2027-01-07', $start('2026-12-30', '2027-01-29', $periods), 'A later day moves back.');
        $this->assertSame('2027-01-07', $start('2027-01-06', '2027-01-20', $periods), 'Tomorrow still counts.');
        $this->assertNull($start('2027-01-07', '2027-01-21', $periods), 'Nothing after the as-of day is covered.');
        $this->assertNull($start('2026-12-09', '2026-12-23', []), 'No periods at all.');
        $this->assertSame(
            '2027-01-20',
            $start('2026-12-30', '2027-01-20', [...$periods, ['2027-01-09', '2027-07-10']]),
            'The next period, once production adds it, keeps the seeded day.',
        );
        $this->assertNull(
            $start('2026-12-09', '2026-12-23', [['2027-01-09', '2027-07-10']]),
            'A period that starts after the wanted day cannot cover it.',
        );
    }
}
