<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Model\Entity\Gathering;
use App\Model\Table\GatheringsTable;
use App\Services\GatheringCoordinateRepairService;
use App\Test\TestCase\BaseTestCase;

/**
 * @covers \App\Services\GatheringCoordinateRepairService
 */
class GatheringCoordinateRepairServiceTest extends BaseTestCase
{
    private GatheringsTable $gatherings;

    private GatheringCoordinateRepairService $service;

    protected function setUp(): void
    {
        parent::setUp();
        /** @var \App\Model\Table\GatheringsTable $gatherings */
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $this->gatherings = $gatherings;
        $this->service = new GatheringCoordinateRepairService($this->gatherings);
        $this->gatherings->updateAll(['latitude' => null, 'longitude' => null], ['1 = 1']);
    }

    public function testCandidatesListOnlyRoundedGatheringsWithAnAddress(): void
    {
        [$rounded, $precise, $noAddress] = $this->gatherings->find()
            ->where(['deleted IS' => null])
            ->orderBy(['id' => 'ASC'])
            ->limit(3)
            ->all()
            ->toList();
        $this->setLocation($rounded, '4500 US-270, McAlester, OK 74501, USA', '35', '-96');
        $this->setLocation($precise, '1 Main St, Dallas, TX', '32.77670000', '-96.79700000');
        $this->setLocation($noAddress, '', '33', '-97');

        $ids = array_map(fn(Gathering $gathering): int => $gathering->id, $this->service->candidates());

        $this->assertSame([$rounded->id], $ids);
    }

    public function testApplySavesLookupInsideTheRoundedArea(): void
    {
        $gathering = $this->roundedGathering();

        $result = $this->service->apply([
            $gathering->id => ['apply' => '1', 'latitude' => '34.94457290', 'longitude' => '-95.82496190'],
        ]);

        $this->assertSame(['updated' => 1, 'rejected' => []], $result);
        $saved = $this->gatherings->get($gathering->id);
        $this->assertSame('34.94457290', (string)$saved->latitude);
        $this->assertSame('-95.82496190', (string)$saved->longitude);
        $this->assertSame([], $this->service->candidates());
    }

    public function testApplyRefusesLookupOutsideTheRoundedArea(): void
    {
        $gathering = $this->roundedGathering();

        $result = $this->service->apply([
            $gathering->id => ['apply' => '1', 'latitude' => '34.90488020', 'longitude' => '-95.40620120'],
        ]);

        $this->assertSame(0, $result['updated']);
        $this->assertStringContainsString('outside the saved area', $result['rejected'][0]);
        $this->assertSame('35.00000000', (string)$this->gatherings->get($gathering->id)->latitude);
    }

    public function testApplyIgnoresUnselectedInvalidAndAlreadyRepairedRows(): void
    {
        $gathering = $this->roundedGathering();
        $repaired = $this->gatherings->find()->where(['id !=' => $gathering->id, 'deleted IS' => null])->firstOrFail();
        $this->setLocation($repaired, '1 Main St, Dallas, TX', '32.77670000', '-96.79700000');

        $result = $this->service->apply([
            $gathering->id => ['latitude' => '34.9', 'longitude' => '-95.8'],
            $repaired->id => ['apply' => '1', 'latitude' => '32.9', 'longitude' => '-96.9'],
            'x' => 'not a row',
        ]);
        $this->assertSame(0, $result['updated']);
        $this->assertCount(1, $result['rejected']);

        $invalid = $this->service->apply([
            $gathering->id => ['apply' => '1', 'latitude' => 'NaN', 'longitude' => ['-95.8']],
        ]);
        $this->assertSame(0, $invalid['updated']);
        $this->assertStringContainsString('not a valid coordinate', $invalid['rejected'][0]);
        $this->assertSame('35.00000000', (string)$this->gatherings->get($gathering->id)->latitude);
        $this->assertSame('32.77670000', (string)$this->gatherings->get($repaired->id)->latitude);
    }

    private function roundedGathering(): Gathering
    {
        $gathering = $this->gatherings->find()->where(['deleted IS' => null])->orderBy(['id' => 'ASC'])->firstOrFail();
        $this->setLocation($gathering, '4500 US-270, McAlester, OK 74501, USA', '35', '-96');

        return $gathering;
    }

    private function setLocation(Gathering $gathering, string $location, string $latitude, string $longitude): void
    {
        $this->gatherings->updateAll(
            ['location' => $location, 'latitude' => $latitude, 'longitude' => $longitude],
            ['id' => $gathering->id],
        );
    }
}
