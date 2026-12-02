<?php
declare(strict_types=1);

namespace App\Test\TestCase\KMP\GridColumns;

use App\KMP\GridColumns\ActionItemsGridColumns;
use App\Model\Entity\ActionItem;
use App\Test\TestCase\BaseTestCase;

/**
 * Tests for My To-Dos grid column metadata.
 */
class ActionItemsGridColumnsTest extends BaseTestCase
{
    public function testTodoDropdownFiltersAreConfigured(): void
    {
        $columns = ActionItemsGridColumns::getColumns();
        $dropdowns = ActionItemsGridColumns::getDropdownFilterColumns();

        $this->assertSame('dropdown', $columns['title']['filterType']);
        $this->assertArrayHasKey('title', $dropdowns);

        $this->assertSame('dropdown', $columns['requirement']['filterType']);
        $this->assertSame('ActionItems.is_gating', $columns['requirement']['queryField']);
        $this->assertSame([
            ['value' => '1', 'label' => 'Required'],
            ['value' => '0', 'label' => 'Optional'],
        ], $columns['requirement']['filterOptions']);
        $this->assertArrayHasKey('requirement', $dropdowns);

        $this->assertSame('dropdown', $columns['gathering']['filterType']);
        $this->assertTrue($columns['gathering']['filterOnly']);
        $this->assertSame(
            ActionItemsGridColumns::NO_GATHERING_FILTER_VALUE,
            $columns['gathering']['filterOptions'][0]['value'],
        );
        $this->assertSame(
            ['class' => ActionItemsGridColumns::class, 'method' => 'applyGatheringFilter'],
            $columns['gathering']['customFilterHandler'],
        );
        $this->assertArrayHasKey('gathering', $dropdowns);
    }

    public function testSystemViewsUseLockedHiddenMemberScopeFilters(): void
    {
        $columns = ActionItemsGridColumns::getColumns();
        $memberScope = $columns['member_scope'];

        $this->assertTrue($memberScope['filterOnly']);
        $this->assertTrue($memberScope['lockedFilter']);
        $this->assertFalse($memberScope['showInFilterMenu']);
        $this->assertFalse($memberScope['exportable']);
        $this->assertSame(
            ['class' => ActionItemsGridColumns::class, 'method' => 'applyMemberScopeFilter'],
            $memberScope['customFilterHandler'],
        );

        $views = ActionItemsGridColumns::getSystemViews();
        $this->assertContains(
            ['field' => 'status_label', 'operator' => 'eq', 'value' => ActionItem::STATUS_OPEN],
            $views['sys-todos-open']['config']['filters'],
        );
        $this->assertContains(
            [
                'field' => 'member_scope',
                'operator' => 'eq',
                'value' => ActionItemsGridColumns::MEMBER_SCOPE_ACTIONABLE,
            ],
            $views['sys-todos-open']['config']['filters'],
        );
        $this->assertContains(
            ['field' => 'status_label', 'operator' => 'eq', 'value' => ActionItem::STATUS_COMPLETED],
            $views['sys-todos-completed']['config']['filters'],
        );
        $this->assertContains(
            [
                'field' => 'member_scope',
                'operator' => 'eq',
                'value' => ActionItemsGridColumns::MEMBER_SCOPE_COMPLETED_BY_ME,
            ],
            $views['sys-todos-completed']['config']['filters'],
        );
    }

    public function testGatheringFilterReturnsNoRowsWhenAllValuesAreInvalid(): void
    {
        $query = $this->getTableLocator()->get('ActionItems')->find();

        $filtered = ActionItemsGridColumns::applyGatheringFilter(
            $query,
            ['not-a-gathering', '0', '-1'],
        );

        $this->assertStringContainsString('(1 = 0', $filtered->sql());
    }

    public function testMemberSystemViewsFallBackToCompletedWithoutOpenTypes(): void
    {
        $views = ActionItemsGridColumns::getSystemViews(['openTitles' => []]);

        $this->assertSame(['sys-todos-completed'], array_keys($views));
    }

    public function testMemberSystemViewsDeduplicateTypesAndKeepStableIds(): void
    {
        $views = ActionItemsGridColumns::getSystemViews(['openTitles' => ['Scroll', 'Regalia', 'Scroll']]);
        $reordered = ActionItemsGridColumns::getSystemViews(['openTitles' => ['Regalia', 'Scroll']]);

        $this->assertSame(['Open To-Dos', 'Scroll', 'Regalia', 'Completed'], array_column($views, 'name'));
        $this->assertSame('sys-todos-completed', array_key_last($views));
        $byName = array_column($views, null, 'name');
        $reorderedByName = array_column($reordered, null, 'name');
        $this->assertSame($byName['Scroll']['id'], $reorderedByName['Scroll']['id']);
        $this->assertContains(
            ['field' => 'title', 'operator' => 'eq', 'value' => 'Scroll'],
            $byName['Scroll']['config']['filters'],
        );
        $this->assertFalse($byName['Scroll']['canManage']);
    }

    public function testRetainedTitlesResolveWithoutOpenItems(): void
    {
        $views = ActionItemsGridColumns::getSystemViews([
            'openTitles' => [],
            'retainedTitles' => ['Scroll'],
        ]);

        $this->assertSame(
            ['sys-todos-open', ActionItemsGridColumns::typeViewId('Scroll'), 'sys-todos-completed'],
            array_keys($views),
        );
        $this->assertContains(
            ['field' => 'title', 'operator' => 'eq', 'value' => 'Scroll'],
            $views[ActionItemsGridColumns::typeViewId('Scroll')]['config']['filters'],
        );

        $merged = ActionItemsGridColumns::getSystemViews([
            'openTitles' => ['Scroll', 'Regalia'],
            'retainedTitles' => ['Scroll'],
        ]);
        $this->assertSame(['Open To-Dos', 'Scroll', 'Regalia', 'Completed'], array_column($merged, 'name'));
    }
}
