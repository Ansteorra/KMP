<?php
declare(strict_types=1);

namespace App\Test\TestCase\Plugins\Queue;

use App\Test\TestCase\Support\HttpIntegrationTestCase;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;

class QueueDashboardTest extends HttpIntegrationTestCase
{
    public function testQueueDashboardUsesPostgresStatisticsWithADriverSubclass(): void
    {
        $this->authenticateAsSuperUser();
        $jobs = $this->getTableLocator()->get('Queue.QueuedJobs');
        $original = $jobs->getConnection();
        // Model the web driver's inheritance without requiring a PgBouncer socket in CI.
        $driver = new class extends Postgres {
        };
        $connection = new Connection(['driver' => $driver::class] + $original->config());
        $connection->begin();
        try {
            $jobs->setConnection($connection);
            $connection->insert('queued_jobs', [
                'job_task' => 'QueueDashboardCompleted',
                'created' => '2026-01-10 12:00:00',
                'notbefore' => '2026-01-10 12:00:30',
                'fetched' => '2026-01-10 12:00:32',
                'completed' => '2026-01-10 12:00:35',
            ]);
            $connection->insert('queued_jobs', [
                'job_task' => 'Queue.Mailer',
                'created' => '2026-01-10 11:00:00',
                'fetched' => '2026-01-10 11:01:00',
                'attempts' => 2,
                'failure_message' => 'Earlier mail failure',
            ]);

            $this->get('/queue/queue');
            $this->assertResponseOk();
            $this->assertResponseContains('Earlier mail failure');
            $this->assertResponseContains('QueueDashboardCompleted');
            $this->assertResponseContains('Average Execution delay: 2s');
            $this->assertResponseContains('Average Execution time: 3s');
            $daily = $jobs->getFullStats('QueueDashboardCompleted');
            $this->assertSame(['2026-01-10' => 3], $daily['QueueDashboardCompleted']);
        } finally {
            $jobs->setConnection($original);
            $connection->rollback();
        }
    }
}
