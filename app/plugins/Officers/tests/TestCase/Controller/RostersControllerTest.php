<?php
declare(strict_types=1);

namespace Officers\Test\TestCase\Controller;

use App\Model\Entity\Member;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Officers\Model\Entity\Officer;

/**
 * @uses \Officers\Controller\RostersController
 */
class RostersControllerTest extends HttpIntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->authenticateAsSuperUser();
    }

    /** A non-warrantable officer's roster icon explains why, as text rather than "Array". */
    public function testAddShowsNonWarrantableReasonsAsText(): void
    {
        $officer = $this->getTableLocator()->get('Officers.Officers')->find()
            ->contain(['Offices'])
            ->matching('Offices', fn($q) => $q->where(['Offices.requires_warrant' => true]))
            ->where(['Officers.status IN' => [Officer::CURRENT_STATUS, Officer::UPCOMING_STATUS]])
            ->orderBy(['Officers.id' => 'ASC'])
            ->firstOrFail();
        // A verified member with no phone number has exactly one reason; a lost status would add another.
        $members = $this->getTableLocator()->get('Members');
        $members->updateAll([
            'status' => Member::STATUS_VERIFIED_MEMBERSHIP,
            'membership_expires_on' => '2100-01-01',
            'phone_number' => null,
            'warrantable' => false,
        ], ['id' => $officer->member_id]);
        $reasons = implode(', ', $members->get($officer->member_id)->getNonWarrantableReasons());
        $this->assertSame('Phone number is not set', $reasons);
        $warrantPeriod = $this->getTableLocator()->get('WarrantPeriods')->find()
            ->orderBy(['start_date' => 'DESC'])
            ->firstOrFail();

        $this->get(sprintf(
            '/officers/rosters/add?warrantPeriod=%d&department=%d',
            $warrantPeriod->id,
            $officer->office->department_id,
        ));

        $this->assertResponseOk();
        $this->assertResponseNotContains('data-bs-title="Array"');
        $body = (string)$this->_response->getBody();
        $this->assertMatchesRegularExpression('/aria-label="Not warrantable: [^"]+"/', $body);
        $this->assertResponseContains(sprintf(
            'aria-label="%s"',
            h(__('Not warrantable: {0}', $reasons)),
        ));
        $this->assertResponseContains('data-bs-title="' . h($reasons) . '"');
    }
}
