<?php
declare(strict_types=1);

namespace App\Services\Training;

/**
 * Production configuration copied verbatim into a training tenant.
 *
 * These tables define what people can do (security, offices, activities,
 * gathering types, award catalogue, workflows, settings). Their rows keep
 * production ids so every cross-reference stays exact. Every other table is
 * emptied and refilled with generated training data.
 */
final class TrainingConfigCatalog
{
    /**
     * Tables copied from the production tenant.
     *
     * @var list<string>
     */
    public const TABLES = [
        // Security model.
        'roles',
        'permissions',
        'roles_permissions',
        'permission_policies',
        // Organization and warrants.
        'branches',
        'warrant_periods',
        'officers_departments',
        'officers_offices',
        // Authorization types.
        'activities_activity_groups',
        'activities_activities',
        // Gathering types and activity types.
        'gathering_types',
        'gathering_activities',
        'gathering_type_gathering_activities',
        'gathering_activity_assignment_permissions',
        // Award catalogue and processes.
        'awards_domains',
        'awards_levels',
        'awards_awards',
        'award_gathering_activities',
        'awards_approval_processes',
        'awards_approval_process_steps',
        'awards_bestowal_todo_templates',
        'awards_bestowal_todo_template_items',
        // Waiver catalogue.
        'waivers_waiver_types',
        'waivers_gathering_activity_waivers',
        // Workflows, messages, settings.
        'workflow_definitions',
        'workflow_versions',
        'workflow_schedules',
        'email_templates',
        'app_settings',
        'cake_seeds',
    ];

    /**
     * Copied tables a production tenant may not have. A tenant restored from a legacy backup never
     * ran seeds, so it has no `cake_seeds`; training then has none either.
     *
     * @var list<string>
     */
    public const OPTIONAL_TABLES = [
        'cake_seeds',
    ];

    /**
     * Training's system administrator persona, the first member every rebuild creates.
     */
    public const SYSTEM_MEMBER_ID = 1;

    /**
     * Copied tables whose rows can name one production member: [type column, member id column].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const MEMBER_TARGET_COLUMNS = [
        'awards_approval_process_steps' => ['approver_type', 'approver_source_id'],
        'awards_bestowal_todo_template_items' => ['assignee_type', 'assignee_source_id'],
    ];

    /**
     * Columns cleared because they point at production people or tenant files.
     *
     * @var list<string>
     */
    public const CLEARED_COLUMNS = [
        'created_by',
        'modified_by',
        'published_by',
        'contact_id',
        'icon_document_id',
        'document_id',
    ];

    /**
     * Setting names that may hold credentials and are never copied.
     */
    private const SECRET_SETTING_PATTERN =
        '/(api[._ -]?(key|access)|secret(?!ary)|token|passw|connection[._ -]?string|credential|encrypt|private'
        . '|signing|webhook|oauth|client[._ -]?id|\\bkey$|[._ -]key$|^backup\\.|github$|[._]gate$)/i';

    /**
     * Keys inside structured (YAML/JSON) values that hold credentials, including prefixed ones such
     * as `access_token` or `smtp-password`. A bare `key` counts only on its own, not in `sort_key`.
     */
    private const SECRET_VALUE_KEY_PATTERN =
        '/(^|[\\s{,"\'])((?:[\\w.-]*[_.-])?(api[_-]?key|apikey|token|secret|passw\\w*|private[_-]?key'
        . '|client[_-]?secret)|key)["\']?\\s*[:=]/im';

    /**
     * A long unbroken run of key-like characters: a random token or key.
     */
    private const OPAQUE_TOKEN_PATTERN = '/^[A-Za-z0-9+\\/=_.-]{32,}$/';

    /**
     * Required configuration tables the source tenant does not have.
     *
     * @param list<string> $sourceTables Tables in the source tenant
     * @return list<string>
     */
    public static function missingTables(array $sourceTables): array
    {
        return array_values(array_diff(self::TABLES, self::OPTIONAL_TABLES, $sourceTables));
    }

    /**
     * Whether a table is copied from production.
     *
     * @param string $table Table name
     * @return bool
     */
    public static function isCopied(string $table): bool
    {
        return in_array($table, self::TABLES, true) || self::isMigrationHistory($table);
    }

    /**
     * Migration history tables are copied so the training schema matches production.
     *
     * @param string $table Table name
     * @return bool
     */
    public static function isMigrationHistory(string $table): bool
    {
        return (bool)preg_match('/(?:^|_)phinxlog$/i', $table);
    }

    /**
     * Whether an application setting must stay out of the training tenant.
     *
     * @param string $name Setting name
     * @return bool
     */
    public static function isSecretSetting(string $name): bool
    {
        return (bool)preg_match(self::SECRET_SETTING_PATTERN, $name);
    }

    /**
     * Whether a copied app_settings row may hold a credential, judged by name, type and value.
     *
     * @param array<string, mixed> $row app_settings row
     * @return bool
     */
    public static function isSecretSettingRow(array $row): bool
    {
        if (self::isSecretSetting((string)($row['name'] ?? ''))) {
            return true;
        }
        if (strtolower(trim((string)($row['type'] ?? ''))) === 'password') {
            return true;
        }
        $value = trim((string)($row['value'] ?? ''));

        return preg_match(self::SECRET_VALUE_KEY_PATTERN, $value) === 1
            || preg_match(self::OPAQUE_TOKEN_PATTERN, $value) === 1;
    }

    /**
     * Remove production-person and credential references from copied rows.
     *
     * @param string $table Table name
     * @param list<array<string, mixed>> $rows Source rows
     * @param array<string, bool> $nullable Column nullability for the table
     * @return list<array<string, mixed>>
     */
    public static function scrub(string $table, array $rows, array $nullable): array
    {
        if (self::isMigrationHistory($table)) {
            return $rows;
        }
        $memberTarget = self::MEMBER_TARGET_COLUMNS[$table] ?? null;
        $scrubbed = [];
        foreach ($rows as $row) {
            if ($table === 'app_settings' && self::isSecretSettingRow($row)) {
                continue;
            }
            if ($memberTarget !== null && ($row[$memberTarget[0]] ?? null) === 'member') {
                // Production member IDs mean nothing in training; point the target at the system persona.
                $row[$memberTarget[1]] = self::SYSTEM_MEMBER_ID;
            }
            foreach (self::CLEARED_COLUMNS as $column) {
                if (array_key_exists($column, $row) && ($nullable[$column] ?? false)) {
                    $row[$column] = null;
                }
            }
            $scrubbed[] = $row;
        }

        return $scrubbed;
    }
}
