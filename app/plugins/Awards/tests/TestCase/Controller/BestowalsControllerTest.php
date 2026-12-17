<?php
declare(strict_types=1);

namespace Awards\Test\TestCase\Controller;

use App\Services\ServiceResult;
use App\Services\WorkflowEngine\Conditions\CoreConditions;
use App\Services\WorkflowEngine\TriggerDispatcher;
use App\Services\WorkflowEngine\WorkflowEngineInterface;
use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Awards\Model\Entity\Bestowal;
use Awards\Model\Entity\Recommendation;
use Awards\Services\AwardsWorkflowActions;
use Awards\Services\BestowalCancellationService;
use Awards\Services\BestowalCourtSlotService;
use Awards\Services\BestowalCreationService;
use Cake\Core\ContainerInterface as CakeContainerInterface;
use Cake\I18n\DateTime;
use Cake\ORM\TableRegistry;
use Closure;
use DOMDocument;
use DOMXPath;
use Exception;

/**
 * BestowalsController integration tests.
 */
class BestowalsControllerTest extends HttpIntegrationTestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->authenticateAsSuperUser();

        $this->mockServiceClean(CakeContainerInterface::class, function () {
            $container = $this->createMock(CakeContainerInterface::class);
            $actions = new AwardsWorkflowActions();
            $conditions = new CoreConditions();

            $container->method('has')->willReturnCallback(
                static fn($class): bool => in_array($class, [AwardsWorkflowActions::class, CoreConditions::class], true),
            );
            $container->method('get')->willReturnCallback(
                static fn($class): object => match ($class) {
                    AwardsWorkflowActions::class => $actions,
                    CoreConditions::class => $conditions,
                    default => throw new Exception("Unexpected workflow service {$class}"),
                },
            );

            return $container;
        });
    }

    /**
     * @return void
     */
    public function testCourtChoicesKeepScheduleOrderInFormsAndJson(): void
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $source = $gatherings->find()->firstOrFail();
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'name' => 'Court choices order fixture', 'created_by' => self::ADMIN_MEMBER_ID,
            'branch_id' => $source->branch_id, 'gathering_type_id' => $source->gathering_type_id,
            'start_date' => $source->start_date, 'end_date' => $source->end_date, 'location' => 'Test Hall',
        ]));
        $activity = $this->getTableLocator()->get('GatheringActivities')->find()->firstOrFail();
        $award = $this->getTableLocator()->get('Awards.Awards')->find()->firstOrFail();
        $links = $this->getTableLocator()->get('Awards.AwardGatheringActivities');
        if (!$links->exists(['award_id' => $award->id, 'gathering_activity_id' => $activity->id])) {
            $links->saveOrFail($links->newEntity([
                'award_id' => $award->id, 'gathering_activity_id' => $activity->id,
            ]));
        }
        $sessions = $this->getTableLocator()->get('GatheringScheduledActivities');
        $sessionIds = [];
        foreach (['Later Court' => 24, 'Earlier Court' => 1, 'Simultaneous Court' => 1] as $title => $hours) {
            $session = $sessions->saveOrFail($sessions->newEntity([
                'gathering_id' => $gathering->id, 'gathering_activity_id' => $activity->id,
                'display_title' => $title, 'start_datetime' => $gathering->start_date->addHours($hours),
                'end_datetime' => $gathering->start_date->addHours($hours + 1),
                'has_end_time' => true, 'pre_register' => false, 'is_other' => false,
                'created_by' => self::ADMIN_MEMBER_ID,
            ]));
            $sessionIds[] = (int)$session->id;
        }
        [$lateId, $earlyId, $simultaneousId] = $sessionIds;
        $expectedOrder = [$earlyId, $simultaneousId, $lateId, BestowalCourtSlotService::ROAMING_COURT_VALUE];
        $service = new BestowalCourtSlotService();
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID, 'award_id' => $award->id,
            'gathering_id' => $gathering->id, 'gathering_scheduled_activity_id' => $lateId,
            'source' => Bestowal::SOURCE_AD_HOC, 'stack_rank' => 0,
        ]));
        $this->assertSame($expectedOrder, array_keys($service->buildOptions((int)$gathering->id, $lateId)));
        $this->assertSame($expectedOrder, array_keys($service->buildEligibleOptionsForBestowal($bestowal)));

        $this->get('/awards/bestowals/court-slots-for-gathering/' . $gathering->id);
        $this->assertResponseOk();
        $payload = json_decode((string)$this->_response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($expectedOrder, $payload['optionOrder']);
        $this->assertSame($expectedOrder, array_keys($payload['options']));
        $this->assertArrayHasKey($earlyId, $payload['optionDates']);

        $this->configRequest(['headers' => ['Turbo-Frame' => 'editBestowalQuick']]);
        $this->get('/awards/bestowals/turbo-edit-form/' . $bestowal->id);
        $this->assertResponseOk();
        $dom = new DOMDocument();
        $dom->loadHTML((string)$this->_response->getBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $options = $xpath->query('//select[@name="gathering_scheduled_activity_id"]/option[@value!=""]');
        $this->assertSame(array_map(strval(...), $expectedOrder), array_map(
            static fn($option): string => $option->getAttribute('value'),
            iterator_to_array($options),
        ));
        $selected = $xpath->query('//select[@name="gathering_scheduled_activity_id"]/option[@selected]');
        $this->assertSame((string)$lateId, $selected->item(0)->getAttribute('value'));
    }

    /** @return void */
    public function testGridDataSortByGatheringNameAsc(): void
    {
        $this->get(
            '/awards/bestowals/grid-data?ignore_default=1&sort=gathering_name&direction=asc',
        );
        $this->assertResponseOk();
    }

    /**
     * @return void
     */
    public function testGridDataSortByMemberScaNameAsc(): void
    {
        $this->get(
            '/awards/bestowals/grid-data?ignore_default=1&sort=member_sca_name&direction=asc',
        );
        $this->assertResponseOk();
    }

    /**
     * @return void
     */
    public function testTurboEditFormReturnsFormForTurboFrame(): void
    {
        $gathering = $this->getTableLocator()->get('Gatherings')
            ->find()
            ->select(['id'])
            ->firstOrFail();
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->firstOrFail();
        $award->specialties = ['Scribal Arts', 'Court Heraldry'];
        $this->getTableLocator()->get('Awards.Awards')->saveOrFail($award);

        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'specialty' => 'Scribal Arts',
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 0,
        ]);
        $bestowals->saveOrFail($bestowal);

        $this->configRequest([
            'headers' => [
                'Turbo-Frame' => 'editBestowalQuick',
            ],
        ]);
        $this->get('/awards/bestowals/turbo-edit-form/' . $bestowal->id);
        $this->assertResponseOk();
        $this->assertResponseContains('id="bestowal_form"');
        $this->assertResponseContains('turbo-frame id="editBestowalQuick"');
        $this->assertResponseContains('data-awards-bestowal-edit-target="specialtyBlock"');
        $this->assertResponseContains('name="specialty_hidden"');
        $this->assertResponseContains('name="specialty"');
        $this->assertResponseContains('Select a configured specialty or type the specialty to record.');
        $this->assertResponseContains('name="note"');
        $this->assertResponseContains('Shared Note');

        $body = (string)$this->_response->getBody();
        $awardPosition = strpos($body, 'Award to Bestow');
        $specialtyPosition = strpos($body, 'Specialty');
        $courtPosition = strpos($body, 'Court Planning');
        $this->assertNotFalse($awardPosition);
        $this->assertNotFalse($specialtyPosition);
        $this->assertNotFalse($courtPosition);
        $this->assertGreaterThan($awardPosition, $specialtyPosition);
        $this->assertLessThan($courtPosition, $specialtyPosition);
    }

    public function testTurboEditFormHandlesEmptySpecialtyCombo(): void
    {
        $gathering = $this->getTableLocator()->get('Gatherings')
            ->find()
            ->select(['id'])
            ->firstOrFail();
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->firstOrFail();
        $award->specialties = ['Scribal Arts', 'Court Heraldry'];
        $this->getTableLocator()->get('Awards.Awards')->saveOrFail($award);

        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 0,
        ]);
        $bestowals->saveOrFail($bestowal);

        $this->configRequest([
            'headers' => [
                'Turbo-Frame' => 'editBestowalQuick',
            ],
        ]);
        $this->get('/awards/bestowals/turbo-edit-form/' . $bestowal->id);

        $this->assertResponseOk();
        $this->assertResponseContains('data-awards-bestowal-edit-target="specialtyBlock"');
        $this->assertResponseContains('name="specialty_hidden"');
        $this->assertResponseContains('name="specialty"');
    }

    /**
     * @return void
     */
    public function testViewShowsLinkedRecommendationReasons(): void
    {
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->select(['id'])
            ->firstOrFail();

        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'source' => Bestowal::SOURCE_RECOMMENDATION,
            'stack_rank' => 0,
        ]);
        $bestowals->saveOrFail($bestowal);

        $firstReason = 'First linked bestowal court-note reason ' . uniqid('', true);
        $secondReason = 'Second linked bestowal herald reason ' . uniqid('', true);
        $firstRecommendation = $this->createRecommendation((int)$award->id, $firstReason);
        $secondRecommendation = $this->createRecommendation((int)$award->id, $secondReason);

        $bestowalRecommendations = $this->getTableLocator()->get('Awards.BestowalRecommendations');
        foreach ([$firstRecommendation, $secondRecommendation] as $recommendation) {
            $bestowalRecommendations->saveOrFail($bestowalRecommendations->newEntity([
                'bestowal_id' => $bestowal->id,
                'recommendation_id' => $recommendation->id,
            ]));
        }
        $sharedNoteBody = 'Shared bestowal view note ' . uniqid('', true);
        $bestowals->Notes->saveOrFail($bestowals->Notes->newEntity([
            'author_id' => self::ADMIN_MEMBER_ID,
            'entity_type' => Bestowal::ACTION_ITEM_ENTITY_TYPE,
            'entity_id' => $bestowal->id,
            'subject' => 'Bestowal Updated',
            'body' => $sharedNoteBody,
            'private' => false,
        ]));

        $this->get('/awards/bestowals/view/' . $bestowal->id);

        $this->assertResponseOk();
        $this->assertResponseContains('Linked Recommendations');
        $this->assertResponseContains('Reason:');
        $this->assertResponseContains(h($firstReason));
        $this->assertResponseContains(h($secondReason));
        $this->assertResponseContains('id="nav-notes-tab"');
        $this->assertResponseContains('id="nav-notes"');
        $this->assertResponseContains(h($sharedNoteBody));
    }

    public function testViewLinksGatheringToAwardBestowalsTab(): void
    {
        $gathering = $this->getTableLocator()->get('Gatherings')
            ->find()
            ->select(['id', 'public_id'])
            ->firstOrFail();
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->select(['id'])
            ->firstOrFail();
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 0,
        ]));

        $this->get('/awards/bestowals/view/' . $bestowal->id);

        $this->assertResponseOk();
        $this->assertResponseContains(
            '/gatherings/view/' . $gathering->public_id . '?tab=gathering-bestowals',
        );
    }

    /**
     * @return void
     */
    public function testGridDataShowsLinkedRecommendationReasons(): void
    {
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->select(['id'])
            ->firstOrFail();

        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'source' => Bestowal::SOURCE_RECOMMENDATION,
            'stack_rank' => 0,
        ]);
        $bestowals->saveOrFail($bestowal);

        $firstReason = 'First grid linked recommendation reason ' . uniqid('', true);
        $secondReason = 'Second grid linked recommendation reason ' . uniqid('', true);
        $firstRecommendation = $this->createRecommendation((int)$award->id, $firstReason);
        $secondRecommendation = $this->createRecommendation((int)$award->id, $secondReason);

        $bestowalRecommendations = $this->getTableLocator()->get('Awards.BestowalRecommendations');
        foreach ([$firstRecommendation, $secondRecommendation] as $recommendation) {
            $bestowalRecommendations->saveOrFail($bestowalRecommendations->newEntity([
                'bestowal_id' => $bestowal->id,
                'recommendation_id' => $recommendation->id,
            ]));
        }

        $this->get('/awards/bestowals/grid-data?ignore_default=1');

        $this->assertResponseOk();
        $this->assertResponseContains('Recommendation Reasons');
        $this->assertResponseContains('Show 2 linked recommendation reasons');
        $this->assertResponseContains(h($firstReason));
        $this->assertResponseContains(h($secondReason));
    }

    /**
     * @return void
     */
    public function testGridDataShowsRoamingCourtInCourtSlotColumn(): void
    {
        $gathering = $this->getTableLocator()->get('Gatherings')
            ->find()
            ->select(['id'])
            ->firstOrFail();
        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->select(['id'])
            ->firstOrFail();

        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'roaming_court' => true,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 0,
        ]);
        $bestowals->saveOrFail($bestowal);

        $this->get('/awards/bestowals/grid-data?ignore_default=1');
        $this->assertResponseOk();
        $this->assertResponseContains(
            h((new BestowalCourtSlotService())->formatCourtSlotDisplay($bestowal)),
        );
    }

    /**
     * @return void
     */
    public function testAdHocDispatchesRegisteredWorkflowTrigger(): void
    {
        $this->ensureActiveWorkflow('awards-bestowal-ad-hoc');

        $events = [];
        $this->mockServiceClean(TriggerDispatcher::class, function () use (&$events) {
            $mock = $this->createMock(TriggerDispatcher::class);
            $mock->expects($this->exactly(2))
                ->method('dispatch')
                ->willReturnCallback(function (string $event, array $context) use (&$events): array {
                    $events[] = $event;

                    if ($event === 'Awards.AdHocBestowalRequested') {
                        $this->assertArrayHasKey('data', $context);
                        $this->assertSame(self::ADMIN_MEMBER_ID, $context['actorId']);
                        $this->assertSame('General court record note.', $context['data']['note']);

                        return [$this->successfulWorkflowDispatchResult([
                            'bestowalId' => 123,
                            'eventPayload' => [
                                'bestowalId' => 123,
                                'actorId' => self::ADMIN_MEMBER_ID,
                            ],
                        ])];
                    }

                    $this->assertSame(BestowalCreationService::EVENT_NAME, $event);

                    return [];
                });

            return $mock;
        });

        $this->post('/awards/bestowals/ad-hoc', [
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_ids' => [1],
            'bestowed_at' => '2026-04-01 12:00:00',
            'gathering_id' => 1,
            'note' => 'General court record note.',
        ]);

        $this->assertSame(['Awards.AdHocBestowalRequested', BestowalCreationService::EVENT_NAME], $events);
        $this->assertRedirectContains('/awards/bestowals/view/123');
    }

    public function testAdHocPreservesValidatedGridReturnQuery(): void
    {
        $this->ensureActiveWorkflow('awards-bestowal-ad-hoc');
        $this->mockServiceClean(TriggerDispatcher::class, function () {
            $mock = $this->createMock(TriggerDispatcher::class);
            $mock->expects($this->exactly(2))->method('dispatch')->willReturnCallback(
                function (string $event): array {
                    if ($event === 'Awards.AdHocBestowalRequested') {
                        return [$this->successfulWorkflowDispatchResult([
                            'bestowalId' => self::ADMIN_MEMBER_ID,
                        ])];
                    }

                    return [];
                },
            );

            return $mock;
        });
        $context = '/awards/bestowals?page=3&limit=50&filter[status][]=open';
        $this->post('/awards/bestowals/ad-hoc', [
            'page_context_url' => $context,
        ]);

        $this->assertRedirect($context);
    }

    public function testAdHocRejectsExternalGridReturnBeforeMutation(): void
    {
        $this->mockServiceClean(TriggerDispatcher::class, function () {
            $mock = $this->createMock(TriggerDispatcher::class);
            $mock->expects($this->never())->method('dispatch');

            return $mock;
        });
        $this->post('/awards/bestowals/ad-hoc', [
            'page_context_url' => 'https://example.test/away',
        ]);

        $this->assertResponseCode(400);
    }

    public function testIndexRendersSharedAdHocGeneralNoteField(): void
    {
        $this->get('/awards/bestowals');

        $this->assertResponseOk();
        $this->assertResponseContains('name="note"');
        $this->assertResponseContains('General Note');
    }

    public function testQuickEntryRecordsGivenAwardAtPastGatheringWithoutTodos(): void
    {
        $this->ensureActiveWorkflow('awards-bestowal-ad-hoc');
        $gathering = $this->getTableLocator()->get('Gatherings')->find()
            ->where(['start_date <' => DateTime::now()->subDays(2), 'cancelled_at IS' => null])
            ->firstOrFail();
        $lookup = '/awards/bestowals/gatherings-for-bestowal-auto-complete?q=' . rawurlencode($gathering->name);
        $this->get($lookup);
        $this->assertResponseOk();
        $this->assertResponseNotContains($gathering->name);

        $this->get($lookup . '&started_only=1');
        $this->assertResponseOk();
        $this->assertResponseContains($gathering->name);

        $award = $this->getTableLocator()->get('Awards.Awards')->find()->firstOrFail();
        $this->post('/awards/bestowals/ad-hoc', [
            'record_given' => '1',
            'member_sca_name' => 'Quick entry visitor',
            'award_id' => $award->id,
            'gathering_id' => $gathering->id,
            'page_context_url' => '/awards/bestowals',
        ]);

        $bestowal = $this->getTableLocator()->get('Awards.Bestowals')->find()
            ->where(['member_sca_name' => 'Quick entry visitor'])
            ->firstOrFail();
        $this->assertRedirectContains('/awards/bestowals/view/' . $bestowal->id);
        $this->assertSame(Bestowal::LIFECYCLE_GIVEN, $bestowal->lifecycle_status);
        $this->assertSame($gathering->id, $bestowal->gathering_id);
        $this->assertSame(
            $gathering->start_date->getTimestamp(),
            $bestowal->bestowed_at->getTimestamp(),
        );
        $this->assertNull($bestowal->primary_recommendation_id);
        $this->assertFalse($this->getTableLocator()->get('ActionItems')->exists([
            'entity_type' => Bestowal::ACTION_ITEM_ENTITY_TYPE,
            'entity_id' => $bestowal->id,
        ]));
    }

    public function testEditUsesEphemeralWorkflowWithoutNestedTransactionFailure(): void
    {
        $this->ensureActiveWorkflow('awards-bestowal-update');

        $award = $this->getTableLocator()->get('Awards.Awards')
            ->find()
            ->firstOrFail();
        $recommendation = $this->createRecommendation((int)$award->id, 'Bestowal update test');
        $createResult = (new BestowalCreationService())->createFromRecommendation(
            (int)$recommendation->id,
            self::ADMIN_MEMBER_ID,
        );
        $this->assertTrue($createResult['success'], $createResult['error'] ?? json_encode($createResult));
        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->get((int)$createResult['data']['bestowalId']);
        $bestowal->noble_notes = 'Original note';
        $bestowals->saveOrFail($bestowal);

        $this->configRequest([
            'headers' => [
                'Accept' => 'text/vnd.turbo-stream.html',
            ],
        ]);
        $this->post('/awards/bestowals/edit/' . $bestowal->id, [
            'id' => $bestowal->id,
            'award_id' => $award->id,
            'page_context_url' => '/awards/bestowals',
            'gathering_scheduled_activity_id' => BestowalCourtSlotService::ROAMING_COURT_VALUE,
            'noble_notes' => 'Updated note',
        ]);

        $this->assertResponseOk();
        $this->assertResponseNotContains('Cannot commit transaction');

        $saved = $bestowals->get($bestowal->id);
        $this->assertSame('Updated note', $saved->noble_notes);
        $this->assertTrue((bool)$saved->roaming_court);
        $this->assertNull($saved->gathering_scheduled_activity_id);
    }

    /**
     * Cancellation UI requires and dispatches an explicit audit reason.
     */
    public function testViewCancellationModalDispatchesRequiredReason(): void
    {
        $this->ensureActiveWorkflow('awards-bestowal-cancel');
        $award = $this->getTableLocator()->get('Awards.Awards')->find()->firstOrFail();
        $recommendation = $this->createRecommendation((int)$award->id, 'Cancellation UI test');
        $createResult = (new BestowalCreationService())->createFromRecommendation(
            (int)$recommendation->id,
            self::ADMIN_MEMBER_ID,
        );
        $this->assertTrue($createResult['success'], $createResult['error'] ?? json_encode($createResult));
        $bestowalId = (int)$createResult['data']['bestowalId'];

        $this->get('/awards/bestowals/view/' . $bestowalId);

        $this->assertResponseOk();
        $this->assertResponseContains('data-bs-target="#cancelBestowalModal"');
        $this->assertResponseContains('id="cancelBestowalModal"');
        $this->assertResponseContains('name="close_reason"');
        $this->assertResponseContains('id="cancel-bestowal-reason"');
        $this->assertResponseContains('for="cancel-bestowal-reason"');
        $this->assertResponseContains('required="required"');
        $this->assertResponseContains('All open bestowal to-dos will be cancelled.');
        $this->assertResponseContains('begin a new approval cycle.');

        $events = [];
        $reason = 'The award requires complete reconsideration.';
        $this->mockServiceClean(TriggerDispatcher::class, function () use (&$events, $bestowalId, $reason) {
            $mock = $this->createMock(TriggerDispatcher::class);
            $mock->expects($this->exactly(2))
                ->method('dispatch')
                ->willReturnCallback(
                    function (string $event, array $context) use (&$events, $bestowalId, $reason): array {
                        $events[] = $event;
                        if ($event === 'Awards.BestowalCancelRequested') {
                            $this->assertSame($bestowalId, $context['bestowalId']);
                            $this->assertSame($reason, $context['closeReason']);
                            $this->assertSame(self::ADMIN_MEMBER_ID, $context['actorId']);

                            return [$this->successfulWorkflowDispatchResult([
                                'bestowalId' => $bestowalId,
                                'eventPayload' => [
                                    'bestowalId' => $bestowalId,
                                    'closeReason' => $reason,
                                ],
                            ])];
                        }

                        $this->assertSame(BestowalCancellationService::EVENT_NAME, $event);
                        $this->assertSame($bestowalId, $context['bestowalId']);
                        $this->assertSame($reason, $context['closeReason']);

                        return [];
                    },
                );

            return $mock;
        });

        $this->post('/awards/bestowals/cancel/' . $bestowalId, [
            'close_reason' => $reason,
        ]);

        $this->assertSame(
            ['Awards.BestowalCancelRequested', BestowalCancellationService::EVENT_NAME],
            $events,
        );
        $this->assertRedirectContains('/awards/bestowals/view/' . $bestowalId);
    }

    public function testEmptyGatheringSearchListsEligibleGatheringsAfterCurrentCancelledAssignment(): void
    {
        $award = $this->getTableLocator()->get('Awards.Awards')->find()->firstOrFail();
        $suffix = uniqid('', true);
        $activities = $this->getTableLocator()->get('GatheringActivities');
        $activity = $activities->saveOrFail($activities->newEntity(['name' => 'Lookup Court ' . $suffix]));
        $awardActivities = $this->getTableLocator()->get('Awards.AwardGatheringActivities');
        $awardActivities->saveOrFail($awardActivities->newEntity([
            'award_id' => $award->id,
            'gathering_activity_id' => $activity->id,
        ]));
        $cancelled = $this->createGatheringWithActivity(
            'Lookup Cancelled ' . $suffix,
            (int)$activity->id,
            DateTime::now()->subDays(5),
        );
        $cancelled->cancelled_at = DateTime::now()->subDays(6);
        $this->getTableLocator()->get('Gatherings')->saveOrFail($cancelled);
        $first = $this->createGatheringWithActivity('Lookup First ' . $suffix, (int)$activity->id, DateTime::now()->addDays(10));
        $second = $this->createGatheringWithActivity('Lookup Second ' . $suffix, (int)$activity->id, DateTime::now()->addDays(20));

        $bestowals = $this->getTableLocator()->get('Awards.Bestowals');
        $bestowal = $bestowals->saveOrFail($bestowals->newEntity([
            'member_id' => self::ADMIN_MEMBER_ID,
            'award_id' => $award->id,
            'gathering_id' => $cancelled->id,
            'lifecycle_status' => Bestowal::LIFECYCLE_OPEN,
            'source' => Bestowal::SOURCE_AD_HOC,
            'stack_rank' => 0,
        ]));

        $this->get('/awards/bestowals/gatherings-for-bestowal-auto-complete/' . $bestowal->id
            . '?award_id=' . $award->id . '&selected_id=' . $cancelled->id);

        $this->assertResponseOk();
        $body = (string)$this->_response->getBody();
        $currentHeading = strpos($body, 'Current assignment');
        $cancelledPosition = strpos($body, $cancelled->name);
        $firstPosition = strpos($body, $first->name);
        $secondPosition = strpos($body, $second->name);
        $this->assertNotFalse($currentHeading);
        $this->assertNotFalse($cancelledPosition);
        $this->assertNotFalse($firstPosition, 'Eligible gatherings must be listed without a search term.');
        $this->assertNotFalse($secondPosition, 'Eligible gatherings must be listed without a search term.');
        $this->assertLessThan($cancelledPosition, $currentHeading);
        $this->assertLessThan($firstPosition, $cancelledPosition);
        $this->assertResponseContains('Cancelled</span>');

        $this->get('/awards/bestowals/gatherings-for-bestowal-auto-complete/' . $bestowal->id
            . '?award_id=' . $award->id . '&selected_id=' . $cancelled->id . '&q=' . rawurlencode($second->name));

        $this->assertResponseOk();
        $this->assertResponseContains($second->name);
        $this->assertResponseContains($cancelled->name);
        $this->assertResponseNotContains($first->name);

        // Keep an unsaved selection through filtering, but only the saved gathering is current.
        $this->get('/awards/bestowals/gatherings-for-bestowal-auto-complete/' . $bestowal->id
            . '?award_id=' . $award->id . '&selected_id=' . $first->id . '&q=unmatched');

        $this->assertResponseOk();
        $this->assertResponseContains($cancelled->name);
        $this->assertResponseContains($first->name);
        $this->assertResponseNotContains($second->name);
        $body = (string)$this->_response->getBody();
        $this->assertSame(1, substr_count($body, 'Current</span>'));
        $this->assertLessThan(strpos($body, $first->name), strpos($body, $cancelled->name));

        $this->configRequest(['headers' => ['Turbo-Frame' => 'editBestowalQuick']]);
        $this->get('/awards/bestowals/turbo-edit-form/' . $bestowal->id);

        $this->assertResponseOk();
        $this->assertResponseContains('This bestowal is scheduled for a cancelled gathering.');
    }

    private function createGatheringWithActivity(string $name, int $activityId, DateTime $start): object
    {
        $gatherings = $this->getTableLocator()->get('Gatherings');
        $gatheringType = $this->getTableLocator()->get('GatheringTypes')->find()->select(['id'])->firstOrFail();
        $gathering = $gatherings->saveOrFail($gatherings->newEntity([
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'gathering_type_id' => $gatheringType->id,
            'name' => $name,
            'start_date' => $start,
            'end_date' => $start->addDays(1),
            'created_by' => self::ADMIN_MEMBER_ID,
        ]));
        $links = $this->getTableLocator()->get('GatheringsGatheringActivities');
        $links->saveOrFail($links->newEntity([
            'gathering_id' => $gathering->id,
            'gathering_activity_id' => $activityId,
            'sort_order' => 1,
            'not_removable' => false,
        ]));

        return $gathering;
    }

    /**
     * Mock a service with CakePHP's integration-test container.
     *
     * @param string $class Class name
     * @param \Closure $factory Factory
     * @return void
     */
    private function mockServiceClean(string $class, Closure $factory): void
    {
        if ($class !== TriggerDispatcher::class) {
            $this->mockService($class, $factory);

            return;
        }

        $dispatcher = $factory();
        $engine = $this->createMock(WorkflowEngineInterface::class);
        $engine->method('dispatchTrigger')
            ->willReturnCallback(
                fn(string $eventName, array $eventData = [], ?int $triggeredBy = null): array => $dispatcher->dispatch(
                    $eventName,
                    $eventData,
                    $triggeredBy,
                ),
            );
        $this->mockService(WorkflowEngineInterface::class, static fn() => $engine);
    }

    /**
     * @param string $slug Workflow slug
     * @return void
     */
    private function ensureActiveWorkflow(string $slug): void
    {
        $definitions = TableRegistry::getTableLocator()->get('WorkflowDefinitions');
        $definition = $definitions->find()->where(['slug' => $slug])->firstOrFail();
        if (!$definition->current_version_id) {
            $versions = TableRegistry::getTableLocator()->get('WorkflowVersions');
            $version = $versions->saveOrFail($versions->newEntity([
                'workflow_definition_id' => $definition->id,
                'version_number' => 1,
                'status' => 'published',
                'definition' => ['nodes' => [], 'edges' => []],
                'created_by' => self::ADMIN_MEMBER_ID,
                'modified_by' => self::ADMIN_MEMBER_ID,
            ]));
            $definition->current_version_id = $version->id;
        }

        $definition->is_active = true;
        $definitions->saveOrFail($definition);
    }

    /**
     * @param int $awardId Award ID
     * @param string $reason Recommendation reason
     * @return \Awards\Model\Entity\Recommendation
     */
    private function createRecommendation(int $awardId, string $reason): Recommendation
    {
        $recommendations = $this->getTableLocator()->get('Awards.Recommendations');
        $states = Recommendation::getStates();
        $this->assertNotEmpty($states, 'Expected configured recommendation states');

        $recommendation = $recommendations->newEntity([
            'stack_rank' => 0,
            'requester_id' => self::ADMIN_MEMBER_ID,
            'member_id' => self::ADMIN_MEMBER_ID,
            'branch_id' => self::KINGDOM_BRANCH_ID,
            'award_id' => $awardId,
            'state' => $states[0],
            'requester_sca_name' => 'Admin von Admin',
            'member_sca_name' => 'Admin von Admin',
            'contact_email' => 'admin@amp.ansteorra.org',
            'contact_number' => '555-555-0100',
            'reason' => $reason,
            'call_into_court' => 'Never',
            'court_availability' => 'Any',
            'created_by' => self::ADMIN_MEMBER_ID,
            'modified_by' => self::ADMIN_MEMBER_ID,
        ]);

        return $recommendations->saveOrFail($recommendation);
    }

    /**
     * @param array<string, mixed> $data Workflow result data
     * @return \App\Services\ServiceResult
     */
    private function successfulWorkflowDispatchResult(array $data): ServiceResult
    {
        return new ServiceResult(true, null, [
            'workflowResult' => [
                'success' => true,
                'data' => $data,
            ],
        ]);
    }
}
