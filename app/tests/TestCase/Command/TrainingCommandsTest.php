<?php
declare(strict_types=1);

namespace App\Test\TestCase\Command;

use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Core\Configure;
use Cake\TestSuite\TestCase;

class TrainingCommandsTest extends TestCase
{
    use ConsoleIntegrationTestTrait;

    public function testRebuildRequiresConfirmation(): void
    {
        $this->exec('training rebuild --source kingdom --target training');

        $this->assertExitError();
        $this->assertErrorContains('Pass --yes');
    }

    public function testRebuildRequiresAdministrativeJob(): void
    {
        $previous = Configure::read('Database.adminJob');
        Configure::write('Database.adminJob', false);
        try {
            $this->exec('training rebuild --source kingdom --target training --dry-run');
        } finally {
            Configure::write('Database.adminJob', $previous);
        }

        $this->assertExitError();
        $this->assertErrorContains('KMP_ADMIN_JOB');
    }

    public function testRebuildRejectsInvalidDates(): void
    {
        $previous = Configure::read('Database.adminJob');
        Configure::write('Database.adminJob', true);
        try {
            $this->exec('training rebuild --source kingdom --target training --dry-run --as-of 2026-02-30');
        } finally {
            Configure::write('Database.adminJob', $previous);
        }

        $this->assertExitError();
        $this->assertErrorContains('--as-of');
    }

    public function testEnableRequiresConfirmation(): void
    {
        $this->exec('training enable training');

        $this->assertExitError();
        $this->assertErrorContains('Pass --yes');
    }
}
