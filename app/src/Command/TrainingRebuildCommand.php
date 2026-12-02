<?php
declare(strict_types=1);

namespace App\Command;

use App\Services\Platform\AdministrativeDatabase;
use App\Services\Secrets\SecretStoreFactory;
use App\Services\TenantConnectionManager;
use App\Services\Training\TrainingRebuildOptions;
use App\Services\Training\TrainingScenarioPlanner;
use App\Services\Training\TrainingTenantBuilder;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\Datasource\ConnectionManager;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Wipe and rebuild a training tenant from production configuration.
 */
class TrainingRebuildCommand extends Command
{
    /**
     * @inheritDoc
     */
    public static function defaultName(): string
    {
        return 'training rebuild';
    }

    /**
     * @inheritDoc
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return parent::buildOptionParser($parser)
            ->setDescription(
                'Replace a training tenant with production security and catalogue configuration, '
                . 'training personas, kingdom events, award recommendations, and pending warrants.',
            )
            ->addOption('source', ['help' => 'Production tenant slug supplying configuration.', 'required' => true])
            ->addOption('target', [
                'help' => 'Tenant slug to wipe and rebuild: an existing training tenant, or a new tenant '
                    . 'with at most one member, which becomes a training tenant.',
                'required' => true,
            ])
            ->addOption('as-of', ['help' => 'Training calendar start date (YYYY-MM-DD). Defaults to today (UTC).'])
            ->addOption('horizon-months', [
                'help' => sprintf(
                    'Months of kingdom events (%d-%d).',
                    TrainingScenarioPlanner::MIN_HORIZON_MONTHS,
                    TrainingScenarioPlanner::MAX_HORIZON_MONTHS,
                ),
                'default' => (string)TrainingRebuildOptions::DEFAULT_HORIZON_MONTHS,
            ])
            ->addOption('events', [
                'help' => sprintf('Kingdom events to create (max %d).', TrainingScenarioPlanner::MAX_EVENTS),
                'default' => (string)TrainingRebuildOptions::DEFAULT_EVENT_COUNT,
            ])
            ->addOption('recommendations', ['help' => 'Recommendations to submit. Defaults to the seed file value.'])
            ->addOption('seed-file', [
                'help' => 'Persona seed JSON.',
                'default' => TrainingTenantBuilder::DEFAULT_SEED_PATH,
            ])
            ->addOption('dry-run', [
                'help' => 'Validate tenants and read production configuration without changing anything.',
                'boolean' => true,
                'default' => false,
            ])
            ->addOption('yes', [
                'help' => 'Confirm the training tenant will be wiped.',
                'boolean' => true,
                'default' => false,
            ]);
    }

    /**
     * @inheritDoc
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        try {
            $dryRun = (bool)$args->getOption('dry-run');
            if (!$dryRun && !(bool)$args->getOption('yes')) {
                throw new RuntimeException('Pass --yes to confirm the training tenant will be wiped.');
            }
            AdministrativeDatabase::requireJob();
            $password = (string)env('KMP_TRAINING_PASSWORD', '');
            if (!$dryRun && $password === '') {
                throw new RuntimeException('Set KMP_TRAINING_PASSWORD to the password for training personas.');
            }
            $asOf = $this->asOf($args->getOption('as-of'));
            $options = new TrainingRebuildOptions(
                asOf: $asOf,
                password: $dryRun && $password === '' ? str_repeat('x', 12) : $password,
                horizonMonths: $this->integer($args->getOption('horizon-months'), 'horizon-months'),
                eventCount: $this->integer($args->getOption('events'), 'events'),
                recommendationCount: $args->getOption('recommendations') === null
                    ? null
                    : $this->integer($args->getOption('recommendations'), 'recommendations'),
                seedPath: (string)$args->getOption('seed-file'),
                randomSeed: (int)$asOf->format('Ymd'),
                dryRun: $dryRun,
            );

            /** @var \Cake\Database\Connection $platform */
            $platform = ConnectionManager::get('platform');
            $builder = new TrainingTenantBuilder(
                $platform,
                new TenantConnectionManager(SecretStoreFactory::fromConfig()),
                static function (string $message) use ($io): void {
                    $io->out($message);
                },
            );
            $result = $builder->rebuild(
                (string)$args->getOption('source'),
                (string)$args->getOption('target'),
                $options,
            );
            foreach ($result['counts'] as $name => $count) {
                $io->out(sprintf('  %-32s %d', $name, $count));
            }
            if ($result['warnings'] !== []) {
                $io->warning(sprintf(
                    '%d seed reference(s) did not match production; update resources/training/training-seed.json.',
                    count($result['warnings']),
                ));
            }
            $io->success($dryRun ? 'Training rebuild dry run passed.' : 'Training tenant rebuilt.');

            return self::CODE_SUCCESS;
        } catch (InvalidArgumentException | RuntimeException $e) {
            $io->err($e->getMessage());

            return self::CODE_ERROR;
        } catch (Throwable $e) {
            $io->err('Training rebuild failed: ' . $e->getMessage());

            return self::CODE_ERROR;
        }
    }

    /**
     * @param mixed $value Option value
     * @return \DateTimeImmutable
     */
    private function asOf(mixed $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        if ($value === null || $value === '') {
            return new DateTimeImmutable('today', $utc);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$value, $utc);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('--as-of must be a valid YYYY-MM-DD date.');
        }

        return $date;
    }

    /**
     * @param mixed $value Option value
     * @param string $name Option name
     * @return int
     */
    private function integer(mixed $value, string $name): int
    {
        if (!is_string($value) || !ctype_digit($value)) {
            throw new InvalidArgumentException(sprintf('--%s must be a whole number.', $name));
        }

        return (int)$value;
    }
}
