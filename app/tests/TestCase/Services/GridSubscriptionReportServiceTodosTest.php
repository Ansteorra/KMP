<?php
declare(strict_types=1);

namespace App\Test\TestCase\Services;

use App\Application;
use App\KMP\GridColumns\ActionItemsGridColumns;
use App\Model\Entity\ActionItem;
use App\Services\GridSubscriptionReportService;
use App\Test\TestCase\BaseTestCase;
use Cake\Http\Exception\ForbiddenException;

/**
 * Real report generation for subscribed My To-Dos type tabs.
 */
class GridSubscriptionReportServiceTodosTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadRoutes();
    }

    public function testSubscribedTodoTypeTabSurvivesDaysWithNothingOpen(): void
    {
        $title = 'Subscribed To-Do Type ' . uniqid();
        $table = $this->getTableLocator()->get('ActionItems');
        // The type still exists, but only another member can act on it today.
        $table->saveOrFail($table->newEntity([
            'entity_type' => 'Awards.Bestowals',
            'entity_id' => 999999,
            'title' => $title,
            'assignee_type' => ActionItem::ASSIGNEE_TYPE_MEMBER,
            'assignee_config' => ['member_id' => self::TEST_MEMBER_BRYCE_ID],
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'status' => ActionItem::STATUS_OPEN,
            'is_gating' => true,
            'sort_order' => 1,
        ]));

        $report = $this->reports()->generate(
            self::TEST_MEMBER_AGATHA_ID,
            'Core.actionItems.myTasks',
            ['view_id' => ActionItemsGridColumns::typeViewId($title)],
            'http://localhost',
        );

        $this->assertSame($title, $report['viewName']);
        $this->assertSame([], $report['rows']);
    }

    public function testUnknownTodoTypeTabStillStopsTheSubscription(): void
    {
        $this->expectException(ForbiddenException::class);

        $this->reports()->generate(
            self::TEST_MEMBER_AGATHA_ID,
            'Core.actionItems.myTasks',
            ['view_id' => ActionItemsGridColumns::typeViewId('No Such To-Do ' . uniqid())],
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
