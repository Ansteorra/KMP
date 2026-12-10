#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Export the training tenant persona roster from the local development database.
 *
 * PHP version 8.4
 *
 * @category Seed
 * @package  KMP
 * @author   KMP Contributors <noreply@kmp.invalid>
 * @license  https://opensource.org/licenses/MIT MIT License
 * @link     https://github.com/Ansteorra/KMP
 */

use App\Services\Training\TrainingSeed;
use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, Generic.Files.LineLength.TooLong

/**
 * Rewrites the `members` section of app/resources/training/training-seed.json.
 *
 * Personas are the demo, staff, and administrator accounts plus a deterministic
 * sample of regular fictional members. Roles, offices, branches, and activities
 * are written by name so `bin/cake training rebuild` can bind them to the
 * production catalogue. Dates are stored as day offsets from `exported_on`, which
 * --check reuses so the comparison does not change from day to day.
 * Hand-tuned sections (`production_names`, `pending_hires`, `events`, `recommendations`) are kept.
 * Usage and options: app/docs/training-tenant.md, "Tuning the seed".
 */

$options = getopt('', ['regular::', 'check', 'as-of::']);
$regularCount = max(0, (int)($options['regular'] ?? 25));
$check = array_key_exists('check', $options);
$applicationRoot = dirname(__DIR__, 2);
$seedPath = $applicationRoot . '/resources/training/training-seed.json';

require $applicationRoot . '/vendor/autoload.php';
require $applicationRoot . '/config/bootstrap.php';

$connection = ConnectionManager::get('default');
if (!$connection instanceof Connection) {
    fwrite(STDERR, "The default datasource is not a relational connection.\n");
    exit(1);
}
assertLocalDatabase($connection);
assertDevelopmentFixture($connection);

$existing = is_file($seedPath) ? json_decode((string)file_get_contents($seedPath), true, 512, JSON_THROW_ON_ERROR) : [];
$existing = is_array($existing) ? $existing : [];
// One reference date for offsets, the age cutoff, and active-record filters.
$asOf = $options['as-of'] ?? ($check ? ($existing['exported_on'] ?? null) : null) ?? 'today';
$today = new DateTimeImmutable((string)$asOf, new DateTimeZone('UTC'));
$today = $today->setTime(0, 0);
$personaIds = array_map('intval', array_column($connection->execute(
    "SELECT id FROM members
     WHERE deleted IS NULL
       AND (email_address ILIKE '%@ampdemo.com' OR id = 1)
     ORDER BY id",
)->fetchAll('assoc'), 'id'));
$regularIds = array_map('intval', array_column($connection->execute(
    "SELECT m.id FROM members m
     WHERE m.deleted IS NULL
       AND m.email_address LIKE 'scale.member+%@example.test'
       AND m.status IN ('verified', 'active')
       AND m.birth_year IS NOT NULL AND m.birth_year <= ?
       AND NOT EXISTS (
           SELECT 1 FROM officers_officers o
           WHERE o.member_id = m.id AND o.status IN ('Current', 'Upcoming')
       )
     ORDER BY m.id",
    [(int)$today->format('Y') - 21],
)->fetchAll('assoc'), 'id'));
$regularIds = sampleEvenly($regularIds, $regularCount);

$members = [];
foreach (array_merge($personaIds, $regularIds) as $memberId) {
    $members[] = exportMember($connection, $memberId, in_array($memberId, $regularIds, true), $today);
}

$seed = array_merge(['version' => 1], $existing, ['exported_on' => $today->format('Y-m-d'), 'members' => $members]);
$json = json_encode($seed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
// Validate before writing, e.g. a pending hire whose member was left out by --regular, so a bad
// export never replaces the committed seed.
try {
    TrainingSeed::fromJson($json);
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'The exported seed is invalid, so nothing was written: ' . $exception->getMessage() . "\n");
    exit(1);
}

if ($check) {
    $current = is_file($seedPath) ? (string)file_get_contents($seedPath) : '';
    $normalize = static function (string $value): string {
        $decoded = json_decode($value, true);

        return json_encode(is_array($decoded) ? $decoded['members'] ?? [] : []) ?: '';
    };
    if ($normalize($current) !== $normalize($json)) {
        fwrite(STDERR, "Training personas differ from the local database. Re-run without --check.\n");
        exit(1);
    }
    fwrite(STDOUT, "Training personas match the local database.\n");
    exit(0);
}

if (!is_dir(dirname($seedPath)) && !mkdir(dirname($seedPath), 0775, true)) {
    fwrite(STDERR, "Unable to create the training seed directory.\n");
    exit(1);
}
if (file_put_contents($seedPath, $json) === false) {
    fwrite(STDERR, "Unable to write {$seedPath}.\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Wrote %d training personas to %s\n", count($members), $seedPath));

/**
 * Refuse to read anything but a local Docker development database.
 *
 * @param \Cake\Database\Connection $connection Database connection
 * @return void
 */
function assertLocalDatabase(Connection $connection): void
{
    $config = $connection->config();
    $host = (string)($config['host'] ?? '');
    if (isset($config['url']) && is_string($config['url']) && $config['url'] !== '') {
        $host = (string)(parse_url($config['url'], PHP_URL_HOST) ?: $host);
    }
    if (!in_array(strtolower($host), ['127.0.0.1', 'db', 'localhost', 'postgres'], true)) {
        throw new RuntimeException("Refusing to export personas from database host '{$host}'.");
    }
}

/**
 * Refuse a database that is not the development fixture, even behind a local port forward. Member 1
 * is exported by id, so it must be the fixture administrator, and the fixture's demo personas must exist.
 *
 * @param \Cake\Database\Connection $connection Database connection
 * @return void
 */
function assertDevelopmentFixture(Connection $connection): void
{
    $admin = $connection->execute(
        'SELECT email_address, membership_number FROM members WHERE id = 1',
    )->fetch('assoc');
    $demoPersonas = (int)$connection->execute(
        "SELECT COUNT(*) FROM members WHERE email_address ILIKE '%@ampdemo.com'",
    )->fetchColumn(0);
    $isFixtureAdmin = is_array($admin)
        && strtolower((string)$admin['email_address']) === 'admin@amp.ansteorra.org'
        && (string)$admin['membership_number'] === 'AdminAccount';
    if (!$isFixtureAdmin || $demoPersonas < 10) {
        throw new RuntimeException(
            'Refusing to export personas: this database does not look like the development fixture.',
        );
    }
}

/**
 * Pick an evenly spaced deterministic sample.
 *
 * @param list<int> $ids Candidate ids
 * @param int $count Sample size
 * @return list<int>
 */
function sampleEvenly(array $ids, int $count): array
{
    if ($count <= 0 || $ids === []) {
        return [];
    }
    if (count($ids) <= $count) {
        return $ids;
    }
    $step = count($ids) / $count;
    $sample = [];
    for ($i = 0; $i < $count; $i++) {
        $sample[] = $ids[(int)floor($i * $step)];
    }

    return $sample;
}

/**
 * Convert a timestamp into a day offset from the export date.
 *
 * @param mixed $value Database date value
 * @param \DateTimeImmutable $today Export date
 * @return int|null
 */
function dayOffset(mixed $value, DateTimeImmutable $today): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    $date = new DateTimeImmutable(substr((string)$value, 0, 10), new DateTimeZone('UTC'));

    return (int)$today->diff($date)->format('%r%a');
}

/**
 * Build one persona record.
 *
 * @param \Cake\Database\Connection $connection Database connection
 * @param int $memberId Member id
 * @param bool $regular Whether the member is a regular sample member
 * @param \DateTimeImmutable $today Export date
 * @return array<string, mixed>
 */
function exportMember(Connection $connection, int $memberId, bool $regular, DateTimeImmutable $today): array
{
    $member = $connection->execute(
        'SELECT m.*, b.name AS branch_name FROM members m LEFT JOIN branches b ON b.id = m.branch_id WHERE m.id = ?',
        [$memberId],
    )->fetch('assoc');
    $email = strtolower((string)$member['email_address']);
    $persona = match (true) {
        $regular => 'regular',
        $memberId === 1 => 'admin',
        str_contains((string)$member['sca_name'], 'Demoer') || str_contains((string)$member['sca_name'], 'Stargate') => 'demo',
        default => 'staff',
    };

    $roles = [];
    foreach (
        $connection->execute(
            "SELECT r.name AS role, b.name AS branch FROM member_roles mr
             JOIN roles r ON r.id = mr.role_id LEFT JOIN branches b ON b.id = mr.branch_id
             WHERE mr.member_id = ? AND mr.entity_type = 'Direct Grant'
               AND (mr.expires_on IS NULL OR mr.expires_on > ?) AND mr.revoker_id IS NULL
             ORDER BY r.name",
            [$memberId, $today->format('Y-m-d')],
        )->fetchAll('assoc') as $row
    ) {
        $roles[] = ['role' => $row['role'], 'branch' => $row['branch']];
    }

    $offices = [];
    foreach (
        $connection->execute(
            "SELECT o.name AS office, b.name AS branch, oo.start_on, oo.expires_on, oo.deputy_description
             FROM officers_officers oo
             JOIN officers_offices o ON o.id = oo.office_id JOIN branches b ON b.id = oo.branch_id
             WHERE oo.member_id = ? AND oo.status IN ('Current', 'Upcoming')
             ORDER BY o.name, b.name",
            [$memberId],
        )->fetchAll('assoc') as $row
    ) {
        $offices[] = array_filter([
            'office' => $row['office'],
            'branch' => $row['branch'],
            'start_offset_days' => dayOffset($row['start_on'], $today),
            'expires_offset_days' => dayOffset($row['expires_on'], $today),
            'deputy_description' => trim((string)$row['deputy_description']) ?: null,
        ], static fn($value) => $value !== null);
    }

    $authorizations = [];
    foreach (
        $connection->execute(
            "SELECT a.name AS activity, au.start_on, au.expires_on
             FROM activities_authorizations au JOIN activities_activities a ON a.id = au.activity_id
             WHERE au.member_id = ? AND au.status = 'Approved' AND au.expires_on > ?
             ORDER BY a.name",
            [$memberId, $today->format('Y-m-d')],
        )->fetchAll('assoc') as $row
    ) {
        $authorizations[] = [
            'activity' => $row['activity'],
            'start_offset_days' => dayOffset($row['start_on'], $today),
            'expires_offset_days' => dayOffset($row['expires_on'], $today),
        ];
    }

    return array_filter([
        'key' => preg_replace('/[^a-z0-9]+/', '-', strtolower(strtok($email, '@') ?: (string)$memberId)),
        'persona' => $persona,
        'sca_name' => $member['sca_name'],
        'first_name' => $member['first_name'],
        'last_name' => $member['last_name'],
        'email_address' => $email,
        'status' => $member['status'],
        'branch' => $member['branch_name'],
        'title' => $member['title'] ?: null,
        'pronouns' => $member['pronouns'] ?: null,
        'membership_number' => $member['membership_number'] ?: null,
        'membership_expires_offset_days' => dayOffset($member['membership_expires_on'], $today),
        'background_check_expires_offset_days' => dayOffset($member['background_check_expires_on'], $today),
        'birth_month' => $member['birth_month'] !== null ? (int)$member['birth_month'] : null,
        'birth_year' => $member['birth_year'] !== null ? (int)$member['birth_year'] : null,
        'roles' => $roles,
        'offices' => $offices,
        'authorizations' => $authorizations,
    ], static fn($value) => $value !== null && $value !== []);
}
