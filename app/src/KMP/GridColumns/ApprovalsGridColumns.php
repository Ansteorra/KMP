<?php
declare(strict_types=1);

namespace App\KMP\GridColumns;

use App\Model\Entity\WorkflowApproval;
use App\Model\Table\WorkflowApprovalsTable;
use Cake\Core\Plugin;
use Cake\Database\Expression\QueryExpression;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;

/**
 * Approvals Grid Column Metadata
 *
 * Defines column configuration for the My Approvals Dataverse grid.
 * Used for both "Pending Approvals" and "Decisions" system views.
 */
class ApprovalsGridColumns extends BaseGridColumns
{
    private const CANCELLATION_REASON_PROCESS_RESTARTED = 'approval_process_restarted';

    public const MEMBER_SCOPE_AWAITING_RESPONSE = 'awaiting_response';

    public const MEMBER_SCOPE_RESPONDED = 'responded';

    public const TYPE_VIEW_PREFIX = 'sys-approvals-type-';

    /**
     * Column definitions for approval grids.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getColumns(): array
    {
        return [
            'workflow_name' => [
                'key' => 'workflow_name',
                'label' => 'Workflow',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'searchable' => true,
                'defaultVisible' => true,
                'required' => true,
                'width' => '180px',
                'alignment' => 'left',
                'queryField' => 'WorkflowDefinitions.name',
            ],

            'request' => [
                'key' => 'request',
                'label' => 'Request',
                'type' => 'string',
                'sortable' => false,
                'filterable' => false,
                'searchable' => true,
                'defaultVisible' => true,
                'width' => '220px',
                'alignment' => 'left',
                'queryField' => 'WorkflowApprovals.request_title',
            ],

            'requester' => [
                'key' => 'requester',
                'label' => 'Requester',
                'type' => 'relation',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptionsSource' => [
                    'table' => 'Members',
                    'valueField' => 'id',
                    'labelField' => 'sca_name',
                    'order' => ['sca_name' => 'ASC'],
                ],
                'searchable' => true,
                'defaultVisible' => true,
                'width' => '150px',
                'alignment' => 'left',
                'queryField' => 'RequesterMember.sca_name',
                'filterQueryField' => 'WorkflowApprovals.requester_member_id',
            ],

            'current_approver' => [
                'key' => 'current_approver',
                'label' => 'Assigned To',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => false,
                'width' => '150px',
                'alignment' => 'left',
                'queryField' => 'CurrentApprover.sca_name',
            ],

            'status_label' => [
                'key' => 'status_label',
                'label' => 'Status',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'defaultVisible' => true,
                'width' => '220px',
                'alignment' => 'center',
                'queryField' => 'WorkflowApprovals.status',
                'filterOptions' => [
                    ['value' => WorkflowApproval::STATUS_PENDING, 'label' => 'Pending'],
                    ['value' => WorkflowApproval::STATUS_APPROVED, 'label' => 'Approved'],
                    ['value' => WorkflowApproval::STATUS_REJECTED, 'label' => 'Rejected'],
                    ['value' => WorkflowApproval::STATUS_EXPIRED, 'label' => 'Expired'],
                    ['value' => WorkflowApproval::STATUS_CANCELLED, 'label' => 'Cancelled'],
                ],
            ],

            'member_scope' => [
                'key' => 'member_scope',
                'label' => 'Your involvement',
                'type' => 'string',
                'sortable' => false,
                'filterable' => true,
                'filterType' => 'dropdown',
                'searchable' => false,
                'defaultVisible' => false,
                'filterOnly' => true,
                'lockedFilter' => true,
                'showInFilterMenu' => false,
                'exportable' => false,
                'filterOptions' => [
                    ['value' => self::MEMBER_SCOPE_AWAITING_RESPONSE, 'label' => 'Awaiting your response'],
                    ['value' => self::MEMBER_SCOPE_RESPONDED, 'label' => 'You responded'],
                ],
                'customFilterHandler' => [
                    'class' => self::class,
                    'method' => 'applyMemberScopeFilter',
                ],
                'description' => 'Current member relationship used by My Approvals system views',
            ],

            'created' => [
                'key' => 'created',
                'label' => 'Created',
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => true,
                'width' => '140px',
                'alignment' => 'left',
                'filterType' => 'date-range',
            ],

            'modified' => [
                'key' => 'modified',
                'label' => 'Last Action',
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '140px',
                'alignment' => 'left',
                'filterType' => 'date-range',
            ],
        ];
    }

    /**
     * Apply a symbolic current-member scope stored with system and custom views.
     *
     * @param \Cake\ORM\Query\SelectQuery $query Workflow approvals query.
     * @param mixed $filterValue Saved symbolic filter value.
     * @param array<string, mixed> $context Grid filter context.
     * @return \Cake\ORM\Query\SelectQuery Filtered query.
     */
    public static function applyMemberScopeFilter(
        SelectQuery $query,
        mixed $filterValue,
        array $context = [],
    ): SelectQuery {
        $values = is_array($filterValue) ? $filterValue : [$filterValue];
        $value = isset($values[0]) ? (string)$values[0] : '';
        $identity = $context['identity'] ?? null;
        $memberId = is_object($identity) && method_exists($identity, 'getIdentifier')
            ? (int)$identity->getIdentifier()
            : (is_object($identity) ? (int)($identity->id ?? 0) : 0);
        if ($memberId <= 0) {
            return $query->where(['1 = 0']);
        }

        if ($value === self::MEMBER_SCOPE_AWAITING_RESPONSE) {
            $eligibleIds = WorkflowApprovalsTable::getPendingApprovalIdsForMember($memberId);

            return $eligibleIds === []
                ? $query->where(['1 = 0'])
                : $query->where(['WorkflowApprovals.id IN' => $eligibleIds]);
        }

        if ($value === self::MEMBER_SCOPE_RESPONDED) {
            $responses = TableRegistry::getTableLocator()->get('WorkflowApprovalResponses');
            $memberResponses = $responses->find()
                ->select([$responses->aliasField('id')])
                ->where([$responses->aliasField('member_id') => $memberId])
                ->where(function (QueryExpression $exp) use ($responses) {
                    return $exp->equalFields(
                        $responses->aliasField('workflow_approval_id'),
                        'WorkflowApprovals.id',
                    );
                });
            $query->where(fn(QueryExpression $exp) => $exp->exists($memberResponses));

            if (Plugin::isLoaded('Awards')) {
                $feedback = TableRegistry::getTableLocator()
                    ->get('Awards.RecommendationFeedbackRequestRecipients');
                $feedbackRecipients = $feedback->find()
                    ->select([$feedback->aliasField('id')])
                    ->where(function (QueryExpression $exp) use ($feedback) {
                        return $exp->equalFields(
                            $feedback->aliasField('workflow_approval_id'),
                            'WorkflowApprovals.id',
                        );
                    });
                $query->where(fn(QueryExpression $exp) => $exp->notExists($feedbackRecipients));
            }

            return $query;
        }

        return $query->where(['1 = 0']);
    }

    /**
     * Normalize workflow approval config from database JSON.
     *
     * @param array<string, mixed>|string|null $approverConfig Approval config
     * @return array<string, mixed>
     */
    public static function normalizeApproverConfig(array|string|null $approverConfig): array
    {
        if (is_array($approverConfig)) {
            return $approverConfig;
        }
        if (is_string($approverConfig)) {
            $decoded = json_decode($approverConfig, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    /**
     * Determine whether an approval represents a feedback response.
     *
     * @param array<string, mixed>|string|null $approverConfig Approval config
     * @return bool
     */
    public static function isFeedbackResponse(array|string|null $approverConfig): bool
    {
        $config = self::normalizeApproverConfig($approverConfig);

        return !empty($config['feedback_response']);
    }

    /**
     * Compute the pending status label for a grid approval.
     *
     * @param \App\Model\Entity\WorkflowApproval $approval Approval entity
     * @param array<string, mixed>|null $approverConfig Normalized approver config
     * @return string
     */
    public static function getPendingStatusLabel(WorkflowApproval $approval, ?array $approverConfig = null): string
    {
        $approverConfig ??= self::normalizeApproverConfig($approval->approver_config);
        if (isset($approverConfig['pending_status_label']) && $approverConfig['pending_status_label'] !== '') {
            return __($approverConfig['pending_status_label']);
        }
        if (!empty($approverConfig['feedback_response'])) {
            return __('Feedback requested');
        }
        if (!empty($approverConfig['blocked_no_approvers'])) {
            return __('Blocked — no eligible approvers');
        }

        return __('Pending ({0}/{1})', $approval->approved_count, $approval->required_count);
    }

    /**
     * Compute the approver-facing status label for any approval state.
     *
     * @param \App\Model\Entity\WorkflowApproval $approval Approval entity
     * @param array<string, mixed>|null $approverConfig Normalized approver config
     * @return string
     */
    public static function getStatusLabel(WorkflowApproval $approval, ?array $approverConfig = null): string
    {
        if ($approval->status === WorkflowApproval::STATUS_PENDING) {
            return self::getPendingStatusLabel($approval, $approverConfig);
        }
        if (self::wasResetForProcessUpdate($approval)) {
            return __('Reset — approval process updated');
        }

        return match ($approval->status) {
            WorkflowApproval::STATUS_APPROVED => __('Approved'),
            WorkflowApproval::STATUS_REJECTED => __('Rejected'),
            WorkflowApproval::STATUS_EXPIRED => __('Expired'),
            WorkflowApproval::STATUS_CANCELLED => __('Cancelled'),
            default => ucfirst((string)$approval->status),
        };
    }

    /**
     * Explain a process-update reset without exposing arbitrary internal cancellation details.
     *
     * @param \App\Model\Entity\WorkflowApproval $approval Approval entity
     * @return string|null
     */
    public static function getStatusExplanation(WorkflowApproval $approval): ?string
    {
        if (!self::wasResetForProcessUpdate($approval)) {
            return null;
        }

        return __(
            'This approval was cancelled because the approval process changed. ' .
            'A new approval was started using the current process, so earlier decisions do not count toward it.',
        );
    }

    /**
     * Determine whether this cancelled approval was replaced after a process update.
     *
     * @param \App\Model\Entity\WorkflowApproval $approval Approval entity
     * @return bool
     */
    private static function wasResetForProcessUpdate(WorkflowApproval $approval): bool
    {
        if ($approval->status !== WorkflowApproval::STATUS_CANCELLED) {
            return false;
        }

        $errorInfo = $approval->workflow_instance?->error_info;
        if (is_string($errorInfo)) {
            $errorInfo = json_decode($errorInfo, true);
        }

        return is_array($errorInfo)
            && ($errorInfo['cancellation_reason'] ?? null) === self::CANCELLATION_REASON_PROCESS_RESTARTED;
    }

    /**
     * Row actions for the approvals grid.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getRowActions(): array
    {
        return [
            'detail' => [
                'key' => 'detail',
                'type' => 'button',
                'label' => 'Details',
                'icon' => 'chevron-down',
                'class' => 'btn btn-sm btn-outline-secondary',
                'dataAttributes' => [
                    'action' => 'click->approval-detail#toggle',
                ],
            ],
            'respond' => [
                'key' => 'respond',
                'type' => 'modal',
                'label' => 'Respond',
                'icon' => 'corner-up-left',
                'class' => 'btn btn-sm btn-primary',
                'modalTarget' => '#approvalResponseModal',
                'statusFilter' => [WorkflowApproval::STATUS_PENDING],
                'condition' => ['is_feedback_response' => false],
                'dataAttributes' => [
                    'controller' => 'outlet-btn',
                    'action' => 'click->outlet-btn#fireNotice',
                    'outlet-btn-btn-data-value' => [
                        'id' => 'id',
                        'approver_config' => 'approver_config',
                        'required_count' => 'required_count',
                        'approved_count' => 'approved_count',
                    ],
                ],
            ],
            'send_feedback' => [
                'key' => 'send_feedback',
                'type' => 'modal',
                'label' => 'Send Feedback',
                'icon' => 'message',
                'class' => 'btn btn-sm btn-primary',
                'modalTarget' => '#approvalResponseModal',
                'statusFilter' => [WorkflowApproval::STATUS_PENDING],
                'condition' => ['is_feedback_response' => true],
                'dataAttributes' => [
                    'controller' => 'outlet-btn',
                    'action' => 'click->outlet-btn#fireNotice',
                    'outlet-btn-btn-data-value' => [
                        'id' => 'id',
                        'approver_config' => 'approver_config',
                        'required_count' => 'required_count',
                        'approved_count' => 'approved_count',
                    ],
                ],
            ],
        ];
    }

    /**
     * System views for the approvals grid.
     *
     * With member context, a tab for each workflow with approvals awaiting the
     * member follows Pending. Without it, only the fixed views used by saved
     * views and Kanban lanes are returned.
     *
     * @param array<string, mixed> $options Member context:
     *   - pendingTypeCounts (array<string, int>): awaiting approvals keyed by workflow name.
     *   - pendingCount (int): all approvals awaiting the member.
     *   - retainedTypeNames (list<string>): workflow names whose tabs must resolve with nothing pending.
     * @return array<string, array<string, mixed>>
     */
    public static function getSystemViews(array $options = []): array
    {
        $views = self::getFixedSystemViews();
        if (!array_key_exists('pendingTypeCounts', $options)) {
            return $views;
        }

        $pendingView = $views['sys-approvals-pending'];
        $memberViews = [
            'sys-approvals-pending' => self::withAwaitingCount($pendingView, (int)($options['pendingCount'] ?? 0)),
        ];
        foreach ((array)$options['pendingTypeCounts'] as $workflowName => $count) {
            $workflowName = (string)$workflowName;
            if (trim($workflowName) !== '' && (int)$count > 0) {
                $view = self::buildTypeView($pendingView, $workflowName, (int)$count);
                $memberViews[$view['id']] = $view;
            }
        }
        foreach ((array)($options['retainedTypeNames'] ?? []) as $workflowName) {
            $workflowName = (string)$workflowName;
            if (trim($workflowName) !== '' && !isset($memberViews[self::typeViewId($workflowName)])) {
                $view = self::buildTypeView($pendingView, $workflowName, 0);
                $memberViews[$view['id']] = $view;
            }
        }
        $memberViews['sys-approvals-triage-board'] = $views['sys-approvals-triage-board'];
        $memberViews['sys-approvals-decisions'] = $views['sys-approvals-decisions'];

        return $memberViews;
    }

    /**
     * Stable view ID for a workflow-type tab, independent of tab order.
     *
     * @param string $workflowName Workflow definition name.
     * @return string
     */
    public static function typeViewId(string $workflowName): string
    {
        return self::TYPE_VIEW_PREFIX . hash('sha256', $workflowName);
    }

    /**
     * Build a Pending view narrowed to one workflow.
     *
     * @param array<string, mixed> $pendingView Fixed Pending view definition.
     * @param string $workflowName Workflow definition name.
     * @param int $count Approvals of this type awaiting the member.
     * @return array<string, mixed>
     */
    private static function buildTypeView(array $pendingView, string $workflowName, int $count): array
    {
        $view = $pendingView;
        $view['id'] = self::typeViewId($workflowName);
        $view['name'] = $workflowName;
        $view['description'] = __('Approvals of this type waiting for your response');
        $view['config']['filters'][] = ['field' => 'workflow_name', 'operator' => 'eq', 'value' => $workflowName];

        return self::withAwaitingCount($view, $count);
    }

    /**
     * Add a tab badge count and its screen-reader wording when items are waiting.
     *
     * @param array<string, mixed> $view System view definition.
     * @param int $count Approvals awaiting the member.
     * @return array<string, mixed>
     */
    private static function withAwaitingCount(array $view, int $count): array
    {
        if ($count > 0) {
            $view['count'] = $count;
            $view['countLabel'] = __('{0} awaiting your response', $count);
        }

        return $view;
    }

    /**
     * Fixed My Approvals views that exist for every member.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function getFixedSystemViews(): array
    {
        return [
            'sys-approvals-pending' => [
                'id' => 'sys-approvals-pending',
                'name' => __('Pending Action Items'),
                'description' => __('Items waiting for your response'),
                'canManage' => false,
                'config' => [
                    'filters' => [
                        ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_PENDING],
                        [
                            'field' => 'member_scope',
                            'operator' => 'eq',
                            'value' => self::MEMBER_SCOPE_AWAITING_RESPONSE,
                        ],
                    ],
                ],
            ],
            'sys-approvals-triage-board' => [
                'id' => 'sys-approvals-triage-board',
                'name' => __('Triage Board'),
                'description' => __('Organize your pending approvals by private triage state'),
                'canManage' => false,
                'layout' => 'kanban',
                'config' => [
                    'filters' => [
                        ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_PENDING],
                        [
                            'field' => 'member_scope',
                            'operator' => 'eq',
                            'value' => self::MEMBER_SCOPE_AWAITING_RESPONSE,
                        ],
                    ],
                    'columns' => [
                        ['key' => 'request', 'visible' => true, 'order' => 0],
                        ['key' => 'workflow_name', 'visible' => true, 'order' => 1],
                        ['key' => 'requester', 'visible' => true, 'order' => 2],
                        ['key' => 'modified', 'visible' => true, 'order' => 3],
                    ],
                    'pageSize' => 20,
                ],
            ],
            'sys-approvals-decisions' => [
                'id' => 'sys-approvals-decisions',
                'name' => __('Decisions'),
                'description' => __('Your past approval decisions'),
                'canManage' => false,
                'config' => [
                    'filters' => [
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
                        [
                            'field' => 'member_scope',
                            'operator' => 'eq',
                            'value' => self::MEMBER_SCOPE_RESPONDED,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Row actions for the admin All Approvals grid.
     * Includes reassignment for pending approvals with an assigned approver.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAdminRowActions(): array
    {
        $base = self::getRowActions();
        $base['reassign'] = [
            'key' => 'reassign',
            'type' => 'modal',
            'label' => 'Reassign',
            'icon' => 'user-cog',
            'class' => 'btn btn-sm btn-outline-warning',
            'modalTarget' => '#approvalReassignModal',
            'statusFilter' => [WorkflowApproval::STATUS_PENDING],
            'dataAttributes' => [
                'controller' => 'outlet-btn',
                'action' => 'click->outlet-btn#fireNotice',
                'outlet-btn-btn-data-value' => [
                    'id' => 'id',
                    'approver_config' => 'approver_config',
                    'current_approver_id' => 'current_approver_id',
                ],
            ],
        ];

        return $base;
    }

    /**
     * Admin columns include Assigned To visible by default.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAdminColumns(): array
    {
        $columns = self::getColumns();
        $columns['current_approver']['defaultVisible'] = true;

        return $columns;
    }

    /**
     * System views for the admin All Approvals grid.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function getAdminSystemViews(): array
    {
        return [
            'sys-admin-pending' => [
                'id' => 'sys-admin-pending',
                'name' => __('Pending'),
                'description' => __('All pending approvals across the system'),
                'canManage' => false,
                'config' => [
                    'filters' => [
                        ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_PENDING],
                    ],
                ],
            ],
            'sys-admin-approved' => [
                'id' => 'sys-admin-approved',
                'name' => __('Approved'),
                'description' => __('All approved requests'),
                'canManage' => false,
                'config' => [
                    'filters' => [
                        ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_APPROVED],
                    ],
                ],
            ],
            'sys-admin-rejected' => [
                'id' => 'sys-admin-rejected',
                'name' => __('Rejected'),
                'description' => __('All rejected requests'),
                'canManage' => false,
                'config' => [
                    'filters' => [
                        ['field' => 'status_label', 'operator' => 'eq', 'value' => WorkflowApproval::STATUS_REJECTED],
                    ],
                ],
            ],
            'sys-admin-all' => [
                'id' => 'sys-admin-all',
                'name' => __('All'),
                'description' => __('All approvals regardless of status'),
                'canManage' => false,
                'config' => [],
            ],
        ];
    }
}
