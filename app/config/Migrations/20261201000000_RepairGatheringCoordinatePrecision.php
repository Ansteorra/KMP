<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Restore the fractional digits of gathering coordinates.
 *
 * Logical restores before this fix recreated `DECIMAL(10,8)` as `DECIMAL(8,0)`, so saved coordinates were rounded to
 * whole degrees. The rounded values are kept: the gathering map repair page re-geocodes those addresses and only
 * accepts results that round to the stored values.
 */
class RepairGatheringCoordinatePrecision extends BaseMigration
{
    /** Widen coordinate columns that a restore created with the wrong precision. */
    public function up(): void
    {
        $columns = $this->fetchAll(
            "SELECT column_name, numeric_precision, numeric_scale FROM information_schema.columns
            WHERE table_schema = current_schema() AND table_name = 'gatherings'
                AND column_name IN ('latitude', 'longitude')",
        );
        foreach ($columns as $column) {
            $expectedPrecision = $column['column_name'] === 'latitude' ? 10 : 11;
            if ((int)$column['numeric_scale'] !== 8 || (int)$column['numeric_precision'] !== $expectedPrecision) {
                $this->execute('ALTER TABLE gatherings
                    ALTER COLUMN latitude TYPE NUMERIC(10,8),
                    ALTER COLUMN longitude TYPE NUMERIC(11,8)');

                return;
            }
        }
    }

    /** The original precision is correct, so there is nothing to undo. */
    public function down(): void
    {
    }
}
