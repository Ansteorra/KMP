<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Model\Entity\Gathering;
use App\Services\GatheringActivityService;
use App\Services\GatheringScheduleService;
use App\Test\TestCase\BaseTestCase;
use Awards\Model\Entity\Bestowal;
use Awards\Model\Entity\CourtAgendaSegment;

class GatheringScheduleServiceTest extends BaseTestCase
{
    /** Durations are elapsed minutes even when the gathering crosses a daylight-saving change. */
    public function testDurationAcrossDaylightSavingChange(): void
    {
        $service = new GatheringScheduleService();
        $gathering = new Gathering(['timezone' => 'America/Chicago']);
        $data = $service->prepareData([
            'start_datetime' => '2026-03-08T01:45', 'duration_minutes' => '30',
        ], $gathering, null);
        $this->assertSame('2026-03-08 07:45', $data['start_datetime']->format('Y-m-d H:i'));
        $this->assertSame('2026-03-08 08:15', $data['end_datetime']->format('Y-m-d H:i'));
        $this->assertTrue($data['has_end_time']);
    }

    /** An unplaced entry is deleted inside the caller's transaction. */
    public function testDeleteUnplacedRemovesAnEntryWithoutCourtWork(): void
    {
        [$gathering, $scheduled] = $this->scheduledOtherEntry('Free Practice');

        $result = (new GatheringScheduleService())->deleteUnplaced(
            (int)$scheduled->id,
            (int)$gathering->id,
            self::ADMIN_MEMBER_ID,
        );

        $this->assertTrue($result['success'], $result['message']);
        $this->assertFalse($this->getTableLocator()->get('GatheringScheduledActivities')->exists(['id' => $scheduled->id]));
    }

    /** Bestowal court placements block the wizard delete instead of being released. */
    public function testDeleteUnplacedRefusesAnEntryWithABestowalPlacement(): void
    {
        [$gathering, $scheduled] = $this->scheduledOtherEntry('Placed Court');
        $award = $this->getTableLocator()->get('Awards.Awards')->find()->select(['id'])->firstOrFail();
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'gathering_scheduled_activity_id' => $scheduled->id,
            'lifecycle_status' => Bestowal::LIFECYCLE_OPEN,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 10,
        ]));
        $service = new GatheringScheduleService();

        $this->assertTrue($service->hasCourtPlacements((int)$scheduled->id));
        $result = $service->deleteUnplaced((int)$scheduled->id, (int)$gathering->id, self::ADMIN_MEMBER_ID);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Court placements', $result['message']);
        $this->assertTrue($this->getTableLocator()->get('GatheringScheduledActivities')->exists(['id' => $scheduled->id]));
        $this->assertSame((int)$scheduled->id, (int)$bestowals->get($bestowal->id)->gathering_scheduled_activity_id);
    }

    /** Court agenda segments also count as placements. */
    public function testAgendaSegmentsCountAsCourtPlacements(): void
    {
        [$gathering, $scheduled] = $this->scheduledOtherEntry('Agenda Court');
        $agendas = $this->getTableLocator()->get('Awards.CourtAgendas');
        $agenda = $agendas->saveOrFail($agendas->newEntity([
            'gathering_id' => $gathering->id,
            'name' => 'Wizard Placement Agenda',
            'is_default' => true,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $segments = $this->getTableLocator()->get('Awards.CourtAgendaSegments');
        $segments->saveOrFail($segments->newEntity([
            'court_agenda_id' => $agenda->id,
            'gathering_scheduled_activity_id' => $scheduled->id,
            'name' => 'Agenda Court',
            'court_type' => CourtAgendaSegment::TYPE_COURT,
            'sort_order' => 10,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));

        $result = (new GatheringScheduleService())->deleteUnplaced(
            (int)$scheduled->id,
            (int)$gathering->id,
            self::ADMIN_MEMBER_ID,
        );

        $this->assertFalse($result['success']);
    }

    /** An entry is only deleted through its own gathering. */
    public function testDeleteUnplacedRejectsAnotherGatheringsEntry(): void
    {
        [$gathering, $scheduled] = $this->scheduledOtherEntry('Owned Entry');

        $result = (new GatheringScheduleService())->deleteUnplaced(
            (int)$scheduled->id,
            (int)$gathering->id + 100000,
            self::ADMIN_MEMBER_ID,
        );

        $this->assertFalse($result['success']);
        $this->assertTrue($this->getTableLocator()->get('GatheringScheduledActivities')->exists(['id' => $scheduled->id]));
    }

    /** Activities required by the gathering type cannot be removed through a crafted request. */
    public function testRequiredTemplateActivityCannotBeUnlinked(): void
    {
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['branch_id IS NOT' => null])->firstOrFail();
        $activity = $this->getTableLocator()->get('GatheringActivities')->saveOrFail(
            $this->getTableLocator()->get('GatheringActivities')->newEntity([
                'name' => 'Required Template Activity ' . $gathering->id,
                'description' => 'Required by the gathering type.',
            ]),
        );
        $links->deleteAll(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activity->id]);
        $link = $links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activity->id,
            'sort_order' => 1,
        ]);
        $link->not_removable = true;
        $links->saveOrFail($link);

        $result = (new GatheringActivityService())->removeActivity(
            (int)$gathering->id,
            (int)$activity->id,
            self::ADMIN_MEMBER_ID,
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('required by the gathering type', $result['message']);
        $this->assertTrue($links->exists(['gathering_id' => $gathering->id, 'gathering_activity_id' => $activity->id]));
    }

    /**
     * @return array{0: \App\Model\Entity\Gathering, 1: \App\Model\Entity\GatheringScheduledActivity}
     */
    private function scheduledOtherEntry(string $title): array
    {
        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['branch_id IS NOT' => null])->firstOrFail();
        $table = $this->getTableLocator()->get('GatheringScheduledActivities');
        $scheduled = $table->saveOrFail($table->newEntity([
            'gathering_id' => $gathering->id,
            'start_datetime' => (clone $gathering->start_date)->modify('+1 hour'),
            'has_end_time' => false,
            'display_title' => $title,
            'description' => $title . ' description.',
            'pre_register' => false,
            'is_other' => true,
            'gathering_activity_id' => null,
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));

        return [$gathering, $scheduled];
    }
}
