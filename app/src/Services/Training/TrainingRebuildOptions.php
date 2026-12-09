<?php
declare(strict_types=1);

namespace App\Services\Training;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Validated options for a training tenant rebuild.
 */
final class TrainingRebuildOptions
{
    public const DEFAULT_EVENT_COUNT = 16;
    public const DEFAULT_HORIZON_MONTHS = 4;

    /**
     * Password set on every training persona; matches the POC and local seed password.
     */
    public const PASSWORD = 'TestPassword';

    /**
     * @param \DateTimeImmutable $asOf Day the generated calendar starts
     * @param int $horizonMonths Months of events to generate
     * @param int $eventCount Kingdom events to generate
     * @param int|null $recommendationCount Recommendations to submit, or the seed default
     * @param string $seedPath Persona seed file
     * @param int $randomSeed Seed for repeatable selections
     * @param bool $dryRun Read production configuration without changing the training tenant
     * @param bool $newTrainingTenant Allow a new tenant, not yet a training tenant, to become one
     */
    public function __construct(
        public readonly DateTimeImmutable $asOf,
        public readonly int $horizonMonths = self::DEFAULT_HORIZON_MONTHS,
        public readonly int $eventCount = self::DEFAULT_EVENT_COUNT,
        public readonly ?int $recommendationCount = null,
        public readonly string $seedPath = TrainingTenantBuilder::DEFAULT_SEED_PATH,
        public readonly int $randomSeed = 1,
        public readonly bool $dryRun = false,
        public readonly bool $newTrainingTenant = false,
    ) {
        if (
            $horizonMonths < TrainingScenarioPlanner::MIN_HORIZON_MONTHS
            || $horizonMonths > TrainingScenarioPlanner::MAX_HORIZON_MONTHS
        ) {
            throw new InvalidArgumentException(sprintf(
                'Event horizon must be between %d and %d months.',
                TrainingScenarioPlanner::MIN_HORIZON_MONTHS,
                TrainingScenarioPlanner::MAX_HORIZON_MONTHS,
            ));
        }
        if ($eventCount < 0 || $eventCount > TrainingScenarioPlanner::MAX_EVENTS) {
            throw new InvalidArgumentException(sprintf(
                'Event count must be between 0 and %d.',
                TrainingScenarioPlanner::MAX_EVENTS,
            ));
        }
        $maxRecommendations = TrainingSeed::MAX_RECOMMENDATIONS;
        if ($recommendationCount !== null && ($recommendationCount < 0 || $recommendationCount > $maxRecommendations)) {
            throw new InvalidArgumentException(sprintf(
                'Recommendation count must be between 0 and %d.',
                $maxRecommendations,
            ));
        }
    }
}
