<?php
declare(strict_types=1);

namespace App\Test\TestCase\KMP\GridColumns;

use App\KMP\GridColumns\ApprovalsGridColumns;
use App\Model\Entity\WorkflowApproval;
use App\Test\TestCase\BaseTestCase;
use Cake\Core\Plugin;
use Cake\ORM\TableRegistry;

/**
 * Tests for ApprovalsGridColumns grid column metadata.
 */
class ApprovalsGridColumnsTest extends BaseTestCase
{
    public function testGetColumnsReturnsNonEmptyArray(): void
    {
        $columns = ApprovalsGridColumns::getColumns();
        $this->assertIsArray($columns);
        $this->assertNotEmpty($columns);
    }

    public function testColumnsHaveRequiredKeys(): void
    {
        $columns = ApprovalsGridColumns::getColumns();
        foreach ($columns as $key => $column) {
            $this->assertArrayHasKey('label', $column, "Column '$key' missing 'label'");
            $this->assertArrayHasKey('type', $column, "Column '$key' missing 'type'");
            $this->assertArrayHasKey('key', $column, "Column '$key' missing 'key'");
            $this->assertEquals($key, $column['key'], "Column key mismatch for '$key'");
        }
    }

    public function testDefaultVisibleColumnsExist(): void
    {
        $visible = ApprovalsGridColumns::getDefaultVisibleColumns();
        $this->assertNotEmpty($visible, 'Should have at least one default visible column');

        foreach ($visible as $column) {
            $this->assertTrue($column['defaultVisible']);
        }

        $visibleKeys = array_keys($visible);
        $this->assertContains('workflow_name', $visibleKeys);
        $this->assertContains('status_label', $visibleKeys);
        $this->assertContains('created', $visibleKeys);
    }

    public function testFilterConfigsExist(): void
    {
        $filterable = ApprovalsGridColumns::getFilterableColumns();
        $this->assertNotEmpty($filterable, 'Should have filterable columns');

        $columns = ApprovalsGridColumns::getColumns();
        foreach ($filterable as $key) {
            $this->assertTrue(
                $columns[$key]['filterable'],
                "Column '$key' should be filterable",
            );
        }

        // status_label has dropdown filterType with filterOptions
        $statusColumn = $columns['status_label'];
        $this->assertEquals('dropdown', $statusColumn['filterType']);
        $this->assertArrayHasKey('filterOptions', $statusColumn);
        $this->assertNotEmpty($statusColumn['filterOptions']);

        $workflowColumn = $columns['workflow_name'];
        $this->assertSame('dropdown', $workflowColumn['filterType']);
        $this->assertArrayNotHasKey('filterOptionsSource', $workflowColumn);
        $this->assertArrayHasKey('workflow_name', ApprovalsGridColumns::getDropdownFilterColumns());

        $requesterColumn = $columns['requester'];
        $this->assertSame('dropdown', $requesterColumn['filterType']);
        $this->assertSame('Members', $requesterColumn['filterOptionsSource']['table']);
        $this->assertSame('id', $requesterColumn['filterOptionsSource']['valueField']);
        $this->assertSame('sca_name', $requesterColumn['filterOptionsSource']['labelField']);
        $this->assertSame('WorkflowApprovals.requester_member_id', $requesterColumn['filterQueryField']);
        $this->assertArrayHasKey('requester', ApprovalsGridColumns::getDropdownFilterColumns());

        $memberScope = $columns['member_scope'];
        $this->assertTrue($memberScope['filterOnly']);
        $this->assertTrue($memberScope['lockedFilter']);
        $this->assertFalse($memberScope['showInFilterMenu']);
        $this->assertFalse($memberScope['exportable']);
        $this->assertSame(
            ['class' => ApprovalsGridColumns::class, 'method' => 'applyMemberScopeFilter'],
            $memberScope['customFilterHandler'],
        );
    }

    public function testAdminColumnsIncludeCurrentApprover(): void
    {
        $adminColumns = ApprovalsGridColumns::getAdminColumns();
        $this->assertArrayHasKey('current_approver', $adminColumns);
        $this->assertTrue(
            $adminColumns['current_approver']['defaultVisible'],
            'Admin columns should have current_approver visible by default',
        );

        // Regular columns should NOT have current_approver visible by default
        $regularColumns = ApprovalsGridColumns::getColumns();
        $this->assertFalse($regularColumns['current_approver']['defaultVisible']);
    }

    public function testGetRowActionsReturnsExpectedActions(): void
    {
        $actions = ApprovalsGridColumns::getRowActions();
        $this->assertArrayHasKey('detail', $actions);
        $this->assertArrayHasKey('respond', $actions);
        $this->assertArrayHasKey('send_feedback', $actions);
        $this->assertSame(['is_feedback_response' => false], $actions['respond']['condition']);
        $this->assertSame(['is_feedback_response' => true], $actions['send_feedback']['condition']);
    }

    public function testGetAdminRowActionsIncludesReassign(): void
    {
        $actions = ApprovalsGridColumns::getAdminRowActions();
        $this->assertArrayHasKey('detail', $actions);
        $this->assertArrayHasKey('respond', $actions);
        $this->assertArrayHasKey('reassign', $actions);
    }

    public function testGetSystemViewsReturnsViews(): void
    {
        $views = ApprovalsGridColumns::getSystemViews();
        $this->assertArrayHasKey('sys-approvals-pending', $views);
        $this->assertArrayHasKey('sys-approvals-triage-board', $views);
        $this->assertArrayHasKey('sys-approvals-decisions', $views);
        $pendingStatusFilter = [
            'field' => 'status_label',
            'operator' => 'eq',
            'value' => WorkflowApproval::STATUS_PENDING,
        ];
        $awaitingMemberFilter = [
            'field' => 'member_scope',
            'operator' => 'eq',
            'value' => ApprovalsGridColumns::MEMBER_SCOPE_AWAITING_RESPONSE,
        ];
        $this->assertContains($pendingStatusFilter, $views['sys-approvals-pending']['config']['filters']);
        $this->assertContains($awaitingMemberFilter, $views['sys-approvals-pending']['config']['filters']);
        $this->assertContains($pendingStatusFilter, $views['sys-approvals-triage-board']['config']['filters']);
        $this->assertContains($awaitingMemberFilter, $views['sys-approvals-triage-board']['config']['filters']);
        $this->assertContains(
            [
                'field' => 'status_label',
                'operator' => 'in',
                'value' => [
                    WorkflowApproval::STATUS_APPROVED,
                    WorkflowApproval::STATUS_REJECTED,
                    WorkflowApproval::STATUS_EXPIRED,
                    WorkflowApproval::STATUS_CANCELLED,
                ],
            ],
            $views['sys-approvals-decisions']['config']['filters'],
        );
        $this->assertContains(
            [
                'field' => 'member_scope',
                'operator' => 'eq',
                'value' => ApprovalsGridColumns::MEMBER_SCOPE_RESPONDED,
            ],
            $views['sys-approvals-decisions']['config']['filters'],
        );
    }

    public function testRespondedMemberScopeWorksWithoutAwardsPlugin(): void
    {
        $plugins = Plugin::getCollection();
        $awards = $plugins->get('Awards');
        $plugins->remove('Awards');

        try {
            $query = TableRegistry::getTableLocator()->get('WorkflowApprovals')->find();
            $identity = new class {
                public function getIdentifier(): int
                {
                    return 1;
                }
            };

            $filtered = ApprovalsGridColumns::applyMemberScopeFilter(
                $query,
                ApprovalsGridColumns::MEMBER_SCOPE_RESPONDED,
                ['identity' => $identity],
            );
            $sql = $filtered->sql();

            $this->assertStringContainsString('workflow_approval_responses', $sql);
            $this->assertStringNotContainsString('awards_recommendation_feedback_request_recipients', $sql);
        } finally {
            $plugins->add($awards);
        }
    }

    public function testRespondedMemberScopeUsesAwardsFeedbackTableWhenLoaded(): void
    {
        $this->assertTrue(Plugin::isLoaded('Awards'));
        $query = TableRegistry::getTableLocator()->get('WorkflowApprovals')->find();
        $identity = new class {
            public function getIdentifier(): int
            {
                return 1;
            }
        };

        $filtered = ApprovalsGridColumns::applyMemberScopeFilter(
            $query,
            ApprovalsGridColumns::MEMBER_SCOPE_RESPONDED,
            ['identity' => $identity],
        );
        $sql = $filtered->sql();

        $this->assertStringContainsString('workflow_approval_responses', $sql);
        $this->assertStringContainsString('awards_recommendation_feedback_request_recipients', $sql);
    }

    public function testTriageBoardSystemViewIsPendingKanbanView(): void
    {
        $views = ApprovalsGridColumns::getSystemViews();
        $view = $views['sys-approvals-triage-board'];

        $this->assertSame('kanban', $view['layout']);
        $this->assertFalse($view['canManage']);
        $this->assertSame(20, $view['config']['pageSize']);
        $this->assertSame(
            ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_PENDING],
            $view['config']['filters'][0],
        );
        $this->assertSame('request', $view['config']['columns'][0]['key']);
    }

    public function testMemberSystemViewsAddCountedTypeTabsAfterPending(): void
    {
        $views = ApprovalsGridColumns::getSystemViews([
            'pendingCount' => 4,
            'pendingTypeCounts' => ['Authorization Request' => 1, 'Award Recommendation' => 3, 'Empty Type' => 0],
        ]);
        $reordered = ApprovalsGridColumns::getSystemViews([
            'pendingCount' => 4,
            'pendingTypeCounts' => ['Award Recommendation' => 3, 'Authorization Request' => 1],
        ]);

        $this->assertSame(
            ['Pending Action Items', 'Authorization Request', 'Award Recommendation', 'Triage Board', 'Decisions'],
            array_column($views, 'name'),
        );
        $this->assertSame(4, $views['sys-approvals-pending']['count']);
        $this->assertSame('4 awaiting your response', $views['sys-approvals-pending']['countLabel']);

        $byName = array_column($views, null, 'name');
        $award = $byName['Award Recommendation'];
        $this->assertSame(ApprovalsGridColumns::typeViewId('Award Recommendation'), $award['id']);
        $this->assertStringStartsWith(ApprovalsGridColumns::TYPE_VIEW_PREFIX, $award['id']);
        $this->assertSame($award['id'], array_column($reordered, null, 'name')['Award Recommendation']['id']);
        $this->assertSame(3, $award['count']);
        $this->assertSame('3 awaiting your response', $award['countLabel']);
        $this->assertFalse($award['canManage']);
        $this->assertSame(
            [
                ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_PENDING],
                [
                    'field' => 'member_scope',
                    'operator' => 'eq',
                    'value' => ApprovalsGridColumns::MEMBER_SCOPE_AWAITING_RESPONSE,
                ],
                ['field' => 'workflow_name', 'operator' => 'eq', 'value' => 'Award Recommendation'],
            ],
            $award['config']['filters'],
        );
    }

    public function testMemberSystemViewsWithoutPendingApprovalsKeepFixedTabsWithoutCounts(): void
    {
        $views = ApprovalsGridColumns::getSystemViews(['pendingCount' => 0, 'pendingTypeCounts' => []]);

        $this->assertSame(
            ['sys-approvals-pending', 'sys-approvals-triage-board', 'sys-approvals-decisions'],
            array_keys($views),
        );
        $this->assertArrayNotHasKey('count', $views['sys-approvals-pending']);
        $this->assertSame(array_keys(ApprovalsGridColumns::getSystemViews()), array_keys($views));
    }

    public function testRetainedTypeNamesResolveWithoutPendingApprovals(): void
    {
        $views = ApprovalsGridColumns::getSystemViews([
            'pendingCount' => 2,
            'pendingTypeCounts' => ['Award Recommendation' => 2],
            'retainedTypeNames' => ['Award Recommendation', 'Warrant Roster Approval', ' '],
        ]);

        $warrantId = ApprovalsGridColumns::typeViewId('Warrant Roster Approval');
        $this->assertArrayHasKey($warrantId, $views);
        $this->assertArrayNotHasKey('count', $views[$warrantId]);
        $this->assertSame(2, $views[ApprovalsGridColumns::typeViewId('Award Recommendation')]['count']);
        $this->assertCount(5, $views);
        $this->assertSame('sys-approvals-decisions', array_key_last($views));
    }

    public function testGetAdminSystemViewsReturnsViews(): void
    {
        $views = ApprovalsGridColumns::getAdminSystemViews();
        $this->assertArrayHasKey('sys-admin-pending', $views);
        $this->assertArrayHasKey('sys-admin-approved', $views);
        $this->assertArrayHasKey('sys-admin-rejected', $views);
        $this->assertArrayHasKey('sys-admin-all', $views);
    }

    public function testSearchableColumnsExist(): void
    {
        $searchable = ApprovalsGridColumns::getSearchableColumns();
        $this->assertNotEmpty($searchable);
        $this->assertContains('workflow_name', $searchable);
        $this->assertContains('request', $searchable);
        $this->assertContains('requester', $searchable);
        $this->assertContains('current_approver', $searchable);

        $columns = ApprovalsGridColumns::getColumns();
        $this->assertSame('WorkflowApprovals.request_title', $columns['request']['queryField']);
        $this->assertSame('RequesterMember.sca_name', $columns['requester']['queryField']);
    }

    public function testStatusFilterOptionsUseConstants(): void
    {
        $columns = ApprovalsGridColumns::getColumns();
        $options = $columns['status_label']['filterOptions'];
        $values = array_column($options, 'value');

        $this->assertContains(WorkflowApproval::STATUS_PENDING, $values);
        $this->assertContains(WorkflowApproval::STATUS_APPROVED, $values);
        $this->assertContains(WorkflowApproval::STATUS_REJECTED, $values);
        $this->assertContains(WorkflowApproval::STATUS_EXPIRED, $values);
        $this->assertContains(WorkflowApproval::STATUS_CANCELLED, $values);
    }

    public function testTerminalStatusLabelsUseExtractableTranslations(): void
    {
        $labels = [
            WorkflowApproval::STATUS_APPROVED => 'Approved',
            WorkflowApproval::STATUS_REJECTED => 'Rejected',
            WorkflowApproval::STATUS_EXPIRED => 'Expired',
            WorkflowApproval::STATUS_CANCELLED => 'Cancelled',
        ];

        foreach ($labels as $status => $expectedLabel) {
            $approval = new WorkflowApproval(['status' => $status]);

            $this->assertSame($expectedLabel, ApprovalsGridColumns::getStatusLabel($approval));
        }
    }
}
