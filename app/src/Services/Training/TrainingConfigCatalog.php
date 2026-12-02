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
        '/(api[._ -]?key|secret|token|password|connection[._ -]?string|credential)/i';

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
        $scrubbed = [];
        foreach ($rows as $row) {
            if ($table === 'app_settings' && self::isSecretSetting((string)($row['name'] ?? ''))) {
                continue;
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
