<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Application;
use App\KMP\GridColumns\ApprovalsGridColumns;
use App\Model\Entity\WorkflowApproval;
use App\Model\Table\WorkflowApprovalsTable;
use App\Services\GridSubscriptionReportService;
use App\Test\TestCase\BaseTestCase;
use Cake\Http\Exception\ForbiddenException;

/**
 * Real report generation for subscribed grid views.
 */
class GridSubscriptionReportServiceTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadRoutes();
        $this->getTableLocator()->get('WorkflowApprovals')->updateAll(
            ['status' => WorkflowApproval::STATUS_CANCELLED],
            ['status' => WorkflowApproval::STATUS_PENDING],
        );
        WorkflowApprovalsTable::clearPendingApprovalEligibilityCache();
    }

    public function testSubscribedApprovalTypeTabSurvivesDaysWithNothingPending(): void
    {
        $name = 'Subscribed Approval Type ' . uniqid();
        $definitions = $this->getTableLocator()->get('WorkflowDefinitions');
        $definitions->saveOrFail($definitions->newEntity([
            'name' => $name,
            'slug' => 'subscribed-approval-type-' . uniqid(),
            'trigger_type' => 'manual',
        ]));

        $report = $this->reports()->generate(
            self::ADMIN_MEMBER_ID,
            'Workflows.approvals.main',
            ['view_id' => ApprovalsGridColumns::typeViewId($name)],
            'http://localhost',
        );

        $this->assertSame($name, $report['viewName']);
        $this->assertSame([], $report['rows']);
    }

    public function testUnknownApprovalTypeTabStillStopsTheSubscription(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->reports()->generate(
            self::ADMIN_MEMBER_ID,
            'Workflows.approvals.main',
            ['view_id' => ApprovalsGridColumns::typeViewId('No Such Workflow ' . uniqid())],
            'http://localhost',
        );
    }

    private function reports(): GridSubscriptionReportService
    {
        $application = new Application(CONFIG);
        $application->bootstrap();
        $application->pluginBootstrap();

        return new GridSubscriptionReportService($application);
    }
}
