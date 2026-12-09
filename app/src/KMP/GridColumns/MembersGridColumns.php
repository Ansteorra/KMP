<?php
declare(strict_types=1);

namespace App\KMP\GridColumns;

/**
 * Members Grid Column Metadata
 *
 * Defines available columns for the Members data grid including rendering,
 * sorting, filtering, and visibility settings.
 *
 * @see https://github.com/Ansteorra/KMP/blob/main/docs/9.3-dataverse-grid-complete-guide.md For field naming and grid configuration
 */
class MembersGridColumns extends BaseGridColumns
{
    /**
     * @var bool Whether PII columns should be included
     */
    protected static bool $includePii = true;

    protected static bool $queryPii = false;

    /** Restrict private-field queries when permission is scoped to individual records. */
    public static function setQueryPii(bool $allowed): bool
    {
        $previous = static::$queryPii;
        static::$queryPii = $allowed;

        return $previous;
    }

    /**
     * Control inclusion of PII columns for the current request.
     *
     * @param bool $includePii Include PII columns when true
     * @return bool Previous include state
     */
    public static function setIncludePii(bool $includePii): bool
    {
        $previous = static::$includePii;
        static::$includePii = $includePii;

        return $previous;
    }

    /**
     * Get columns.
     *
     * @return array
     */
    public static function getColumns(): array
    {
        $columns = [

            'sca_name' => [
                'key' => 'sca_name',
                'label' => 'SCA Name',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => true,
                'required' => true,
                'width' => '200px',
                'alignment' => 'left',
                'clickAction' => 'navigate:/members/view/:id',
                'clickActionPermission' => 'view',
            ],

            'membership_number' => [
                'key' => 'membership_number',
                'label' => 'Membership #',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => true,
                'required' => true,
                'width' => '140px',
                'alignment' => 'left',
            ],

            'first_name' => [
                'key' => 'first_name',
                'label' => 'First Name',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => false,
                'width' => '150px',
                'alignment' => 'left',
            ],

            'last_name' => [
                'key' => 'last_name',
                'label' => 'Last Name',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => false,
                'width' => '150px',
                'alignment' => 'left',
            ],

            'email_address' => [
                'key' => 'email_address',
                'label' => 'Email',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'searchable' => true,
                'defaultVisible' => true,
                'width' => '200px',
                'alignment' => 'left',
            ],

            'status' => [
                'key' => 'status',
                'label' => 'Status',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'defaultVisible' => true,
                'width' => '120px',
                'alignment' => 'center',
                'filterOptions' => [
                    ['value' => 'active', 'label' => 'Active'],
                    ['value' => 'verified', 'label' => 'Verified'],
                    ['value' => 'deactivated', 'label' => 'Deactivated'],
                    ['value' => 'unverified minor', 'label' => 'Unverified Minor'],
                    ['value' => '< 18 member verified', 'label' => 'Minor Member Verified'],
                    ['value' => '< 18 parent verified', 'label' => 'Minor Parent Verified'],
                    ['value' => 'verified < 18', 'label' => 'Fully Verified Minor'],
                ],
            ],

            'branch_id' => [
                'key' => 'branch_id',
                'label' => 'Branch',
                'type' => 'relation',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'filterOptionsSource' => 'Branches',
                'defaultVisible' => true,
                'width' => '150px',
                'alignment' => 'left',
                'renderField' => 'branch.name',
                'queryField' => 'Branches.name',
                'filterQueryField' => 'Members.branch_id',
            ],

            'phone' => [
                'key' => 'phone',
                'label' => 'Phone',
                'type' => 'string',
                'sortable' => false,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '140px',
                'alignment' => 'left',
            ],

            'is_minor' => [
                'key' => 'is_minor',
                'label' => 'Minor',
                'type' => 'boolean',
                'sortable' => true,
                'filterable' => false,
                'filterType' => 'dropdown',
                'defaultVisible' => false,
                'width' => '80px',
                'alignment' => 'center',
            ],

            'parent_id' => [
                'key' => 'parent_id',
                'label' => 'Parent',
                'type' => 'relation',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '150px',
                'alignment' => 'left',
                'renderField' => 'parent.sca_name',
                'queryField' => 'Parents.sca_name',
            ],

            'address' => [
                'key' => 'address',
                'label' => 'Address',
                'type' => 'string',
                'sortable' => false,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '200px',
                'alignment' => 'left',
            ],

            'city' => [
                'key' => 'city',
                'label' => 'City',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '130px',
                'alignment' => 'left',
            ],

            'state_province' => [
                'key' => 'state_province',
                'label' => 'State',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '80px',
                'alignment' => 'left',
            ],

            'zip_postal_code' => [
                'key' => 'zip_postal_code',
                'label' => 'Zip',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '100px',
                'alignment' => 'left',
            ],

            'country' => [
                'key' => 'country',
                'label' => 'Country',
                'type' => 'string',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '120px',
                'alignment' => 'left',
            ],

            'created' => [
                'key' => 'created',
                'label' => 'Created',
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '150px',
                'alignment' => 'left',
            ],

            'modified' => [
                'key' => 'modified',
                'label' => 'Modified',
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => false,
                'width' => '150px',
                'alignment' => 'left',
            ],

            'last_login' => [
                'key' => 'last_login',
                'label' => 'Last Login',
                'type' => 'datetime',
                'sortable' => true,
                'filterable' => true,
                'defaultVisible' => true,
                'width' => '150px',
                'alignment' => 'left',
            ],

            'warrantable' => [
                'key' => 'warrantable',
                'label' => 'Warrantable',
                'type' => 'boolean',
                'sortable' => true,
                'filterable' => true,
                'filterType' => 'dropdown',
                'defaultVisible' => false,
                'width' => '100px',
                'alignment' => 'right',
                'clickAction' => 'toggleSubRow:warrantreasons',
                'subRowTemplate' => 'warrantsSubRow',
                'filterOptions' => [
                    ['value' => '1', 'label' => 'Yes'],
                    ['value' => '0', 'label' => 'No'],
                ],
            ],
        ];

        if (!static::$includePii) {
            foreach (static::getPiiColumnKeys() as $piiKey) {
                unset($columns[$piiKey]);
            }
        }

        if (!static::$queryPii) {
            foreach (static::getPiiColumnKeys() as $piiKey) {
                if (isset($columns[$piiKey])) {
                    $columns[$piiKey]['searchable'] = false;
                    $columns[$piiKey]['sortable'] = false;
                    $columns[$piiKey]['filterable'] = false;
                }
            }
        }

        // Add actions column as the last column
        /**
         *$columns['actions'] = [
         *    'key' => 'actions',
         *    'label' => '',
         *    'type' => 'actions',
         *    'required' => true,
         *    'defaultVisible' => true,
         *    'sortable' => false,
         *    'exportable' => false,
         *    'width' => '160px',
         *    'alignment' => 'right',
         *    'cellRenderer' => function ($value, $row, $view) {
         *        $currentMember = $view->get('currentMember');
         *        $buttons = [];
         *        // Edit button
         *        if ($currentMember && $currentMember->can('edit', $row)) {
         *            $buttons[] = $view->Html->link('<kmp-icon name="pencil"  aria-hidden="true"></kmp-icon> Edit', [
         *                'controller' => 'Members',
         *                'action' => 'edit',
         *                $row['id']
         *            ], [
         *                'escape' => false,
         *                'class' => 'btn btn-sm btn-outline-primary me-1',
         *                'data-turbo-frame' => '_top',
         *            ]);
         *        }
         *        // Authorize button (example)
         *        if ($currentMember && $currentMember->can('authorize', $row)) {
         *            $buttons[] = $view->Html->link('<kmp-icon name="shield-check"  aria-hidden="true"></kmp-icon> Authorize', [
         *                'controller' => 'Authorizations',
         *                'action' => 'add',
         *                'member_id' => $row['id']
         *            ], [
         *                'escape' => false,
         *                'class' => 'btn btn-sm btn-outline-success me-1',
         *                'data-turbo-frame' => '_top',
         *            ]);
         *        }
         *        // Delete button
         *        if ($currentMember && $currentMember->can('delete', $row)) {
         *            $buttons[] = $view->Form->postLink('<kmp-icon name="trash"  aria-hidden="true"></kmp-icon> Delete', [
         *                'controller' => 'Members',
         *                'action' => 'delete',
         *                $row['id']
         *            ], [
         *                'escapeTitle' => false,
         *                'class' => 'btn btn-sm btn-outline-danger',
         *                'confirm' => 'Are you sure you want to delete this member?',
         *                'data-turbo-frame' => '_top',
         *            ]);
         *        }
         *        return implode(' ', $buttons);
         *    },
         *];
         */

        return $columns;
    }

    /**
     * Get available system views for the Members grid.
     *
     * @param array<string, mixed> $options Optional context (unused)
     * @return array<string, array<string, mixed>>
     */
    public static function getSystemViews(array $options = []): array
    {
        return [];
    }

    /**
     * List of PII-related column keys.
     *
     * @return array<string>
     */
    protected static function getPiiColumnKeys(): array
    {
        return [
            'membership_number',
            'membership_expires_on',
            'first_name',
            'last_name',
            'email_address',
            'phone',
            'address',
            'city',
            'state_province',
            'zip_postal_code',
            'country',
            'parent_id',
            'is_minor',
            'last_login',
            'warrantable',
            'created',
            'modified',
        ];
    }
}
