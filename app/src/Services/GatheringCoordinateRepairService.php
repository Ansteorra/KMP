<?php
declare(strict_types=1);

namespace App\Services;

use App\Model\Table\GatheringsTable;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\TableRegistry;

/**
 * Finds and repairs gathering coordinates that a logical restore rounded to whole degrees.
 *
 * Replacement coordinates come from re-geocoding the saved address in the browser. The server only accepts a
 * replacement that rounds to the stored values, so a lookup that lands on a different place is never saved.
 */
class GatheringCoordinateRepairService
{
    /** Largest distance in degrees between a true coordinate and its whole-degree rounding. */
    public const ROUNDING_TOLERANCE = 0.5;

    private GatheringsTable $gatherings;

    /**
     * @param \App\Model\Table\GatheringsTable|null $gatherings Gatherings table
     */
    public function __construct(?GatheringsTable $gatherings = null)
    {
        /** @var \App\Model\Table\GatheringsTable $table */
        $table = $gatherings ?? TableRegistry::getTableLocator()->get('Gatherings');
        $this->gatherings = $table;
    }

    /**
     * Gatherings with an address whose coordinates are both whole degrees.
     *
     * @return array<\App\Model\Entity\Gathering>
     */
    public function candidates(): array
    {
        return $this->candidateQuery()
            ->select(['id', 'public_id', 'name', 'location', 'latitude', 'longitude', 'start_date'])
            ->orderBy(['Gatherings.start_date' => 'DESC', 'Gatherings.id' => 'DESC'])
            ->all()
            ->toList();
    }

    /**
     * Save looked-up coordinates for still-rounded gatherings.
     *
     * @param array<mixed> $repairs Posted rows keyed by gathering id: `latitude`, `longitude`, `apply`
     * @return array{updated: int, rejected: list<string>}
     */
    public function apply(array $repairs): array
    {
        $updated = 0;
        $rejected = [];
        foreach ($repairs as $id => $repair) {
            if (!is_array($repair) || empty($repair['apply'])) {
                continue;
            }
            $error = $this->gatherings->getConnection()->transactional(
                fn(): ?string => $this->applyOne((int)$id, $repair['latitude'] ?? null, $repair['longitude'] ?? null),
            );
            if ($error === null) {
                $updated++;
            } else {
                $rejected[] = $error;
            }
        }

        return ['updated' => $updated, 'rejected' => $rejected];
    }

    /**
     * Whether a looked-up coordinate rounds to the stored whole-degree coordinate.
     */
    public static function matchesRounded(float $stored, float $candidate): bool
    {
        return abs($candidate - $stored) <= self::ROUNDING_TOLERANCE;
    }

    /**
     * Apply one repair inside the caller's transaction.
     *
     * @return string|null Reason the repair was refused
     */
    private function applyOne(int $id, mixed $latitude, mixed $longitude): ?string
    {
        /** @var \App\Model\Entity\Gathering|null $gathering */
        $gathering = $this->candidateQuery()
            ->where(['Gatherings.id' => $id])
            ->epilog('FOR UPDATE')
            ->first();
        if ($gathering === null) {
            return __('Gathering {0} no longer needs repair or was not found.', $id);
        }

        $newLatitude = $this->coordinate($latitude, 90);
        $newLongitude = $this->coordinate($longitude, 180);
        if ($newLatitude === null || $newLongitude === null) {
            return __('{0}: the looked-up location is not a valid coordinate.', $gathering->name);
        }
        if (
            !self::matchesRounded((float)$gathering->latitude, $newLatitude)
            || !self::matchesRounded((float)$gathering->longitude, $newLongitude)
        ) {
            return __('{0}: the looked-up location is outside the saved area.', $gathering->name);
        }

        $gathering = $this->gatherings->patchEntity($gathering, [
            'latitude' => sprintf('%.8F', $newLatitude),
            'longitude' => sprintf('%.8F', $newLongitude),
        ], ['fields' => ['latitude', 'longitude']]);
        if (!$this->gatherings->save($gathering)) {
            return __('{0}: the location could not be saved.', $gathering->name);
        }

        return null;
    }

    /**
     * Parse a posted coordinate within +/- $limit degrees.
     */
    private function coordinate(mixed $value, int $limit): ?float
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $number = (float)$value;

        return is_finite($number) && abs($number) <= $limit ? $number : null;
    }

    /**
     * Live gatherings with an address and whole-degree coordinates.
     */
    private function candidateQuery(): SelectQuery
    {
        return $this->gatherings->find()
            ->where([
                'Gatherings.deleted IS' => null,
                'Gatherings.latitude IS NOT' => null,
                'Gatherings.longitude IS NOT' => null,
                'Gatherings.latitude = TRUNC(Gatherings.latitude)',
                'Gatherings.longitude = TRUNC(Gatherings.longitude)',
                "TRIM(COALESCE(Gatherings.location, '')) <> ''",
            ]);
    }
}
