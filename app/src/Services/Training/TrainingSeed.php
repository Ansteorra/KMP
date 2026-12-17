<?php
declare(strict_types=1);

namespace App\Services\Training;

use JsonException;
use RuntimeException;

/**
 * Committed persona and scenario seed for training tenants.
 *
 * Records refer to production roles, offices, branches, activities, and
 * gathering types by name; dates are day offsets from the rebuild date.
 * `production_names` maps seed names that production renamed to production's names.
 */
final class TrainingSeed
{
    /**
     * Largest number of practice recommendations a rebuild creates, from a seed or --recommendations.
     */
    public const MAX_RECOMMENDATIONS = 500;

    /**
     * Catalogue kinds whose seed names production_names can map to production names.
     */
    public const PRODUCTION_NAME_KINDS = ['branches', 'offices', 'roles', 'activities'];

    /**
     * @param array<string, mixed> $data Decoded seed
     */
    private function __construct(private readonly array $data)
    {
    }

    /**
     * Load and validate a seed file.
     *
     * @param string $path Seed path
     * @return self
     */
    public static function load(string $path): self
    {
        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Training seed file %s was not found.', $path));
        }

        return self::fromJson((string)file_get_contents($path));
    }

    /**
     * Parse and validate seed JSON.
     *
     * @param string $json Seed JSON
     * @return self
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Training seed is not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 1) {
            throw new RuntimeException('Training seed must be a version 1 object.');
        }
        $keys = [];
        $emails = [];
        $numbers = [];
        if (!is_array($data['members'] ?? [])) {
            throw new RuntimeException('Training seed members must be a list.');
        }
        foreach ($data['members'] ?? [] as $member) {
            foreach (['key', 'sca_name', 'email_address'] as $field) {
                if (!is_array($member) || !is_string($member[$field] ?? null) || trim($member[$field]) === '') {
                    throw new RuntimeException(sprintf('Every training member needs a non-empty %s.', $field));
                }
            }
            $email = strtolower($member['email_address']);
            if (isset($keys[$member['key']]) || isset($emails[$email])) {
                throw new RuntimeException(sprintf('Training member %s is duplicated.', $member['key']));
            }
            $number = $member['membership_number'] ?? null;
            if ($number !== null && $number !== '') {
                if (isset($numbers[(string)$number])) {
                    throw new RuntimeException(sprintf(
                        'Training members %s and %s share membership number %s.',
                        $numbers[(string)$number],
                        $member['key'],
                        $number,
                    ));
                }
                $numbers[(string)$number] = $member['key'];
            }
            self::assertMemberShape($member);
            $keys[$member['key']] = true;
            $emails[$email] = true;
        }
        if ($keys === []) {
            throw new RuntimeException('Training seed has no members.');
        }
        if (!is_array($data['settings'] ?? [])) {
            throw new RuntimeException('Training seed settings must map setting names to values.');
        }
        foreach ($data['settings'] ?? [] as $name => $value) {
            if (!is_string($name) || trim($name) === '' || !is_string($value)) {
                throw new RuntimeException('Training seed settings must map setting names to string values.');
            }
            // Same name and value checks as copied production settings.
            if (TrainingConfigCatalog::isSecretSettingRow(['name' => $name, 'value' => $value])) {
                throw new RuntimeException(sprintf('Training seed cannot set credential setting %s.', $name));
            }
        }
        if (!is_array($data['pending_hires'] ?? [])) {
            throw new RuntimeException('Training seed pending_hires must be a list.');
        }
        foreach ($data['pending_hires'] ?? [] as $hire) {
            if (!is_array($hire) || !isset($keys[$hire['member'] ?? ''])) {
                $member = is_array($hire) && is_string($hire['member'] ?? null) ? $hire['member'] : '';
                throw new RuntimeException(sprintf('Pending hire refers to unknown member %s.', $member));
            }
            self::assertString($hire, 'office', 'Pending hire');
            self::assertOptionalString($hire, 'branch', 'Pending hire');
        }
        self::assertSections($data);
        self::assertProductionNames($data);

        return new self($data);
    }

    /**
     * Check the optional production_names section: per kind, seed names mapped to production names.
     *
     * @param array<string, mixed> $data Decoded seed
     * @return void
     */
    private static function assertProductionNames(array $data): void
    {
        $names = $data['production_names'] ?? [];
        if (!is_array($names) || ($names !== [] && array_is_list($names))) {
            throw new RuntimeException('Training seed production_names must be an object.');
        }
        foreach ($names as $kind => $map) {
            if (!in_array($kind, self::PRODUCTION_NAME_KINDS, true)) {
                throw new RuntimeException(sprintf(
                    'Training seed production_names.%s is not one of %s.',
                    (string)$kind,
                    implode(', ', self::PRODUCTION_NAME_KINDS),
                ));
            }
            if (!is_array($map) || ($map !== [] && array_is_list($map))) {
                throw new RuntimeException(sprintf('Training seed production_names.%s must be an object.', $kind));
            }
            foreach ($map as $seedName => $productionName) {
                if (
                    !is_string($seedName) || trim($seedName) === ''
                    || !is_string($productionName) || trim($productionName) === ''
                ) {
                    throw new RuntimeException(sprintf(
                        'Training seed production_names.%s must map seed names to production names.',
                        $kind,
                    ));
                }
            }
        }
    }

    /**
     * Check a persona's branch and its role, office, and authorization grants, which the rebuild
     * uses only after replacing the target's data.
     *
     * @param array<string, mixed> $member Seed member
     * @return void
     */
    private static function assertMemberShape(array $member): void
    {
        $label = sprintf('Training member %s', $member['key']);
        self::assertOptionalString($member, 'branch', $label);
        foreach (['roles' => 'role', 'offices' => 'office', 'authorizations' => 'activity'] as $list => $nameField) {
            if (!is_array($member[$list] ?? [])) {
                throw new RuntimeException(sprintf('%s %s must be a list.', $label, $list));
            }
            foreach ($member[$list] ?? [] as $grant) {
                if (!is_array($grant)) {
                    throw new RuntimeException(sprintf('%s %s entries must be objects.', $label, $list));
                }
                self::assertString($grant, $nameField, $label . ' ' . $list);
                self::assertOptionalString($grant, 'branch', $label . ' ' . $list);
            }
        }
    }

    /**
     * Check the optional events, recommendations, and member_defaults sections.
     *
     * @param array<string, mixed> $data Decoded seed
     * @return void
     */
    private static function assertSections(array $data): void
    {
        $events = $data['events'] ?? [];
        $recommendations = $data['recommendations'] ?? [];
        $defaults = $data['member_defaults'] ?? [];
        if (!is_array($events) || !is_array($recommendations) || !is_array($defaults)) {
            throw new RuntimeException('Training seed events, recommendations and member_defaults must be objects.');
        }
        self::assertStringList($events, 'gathering_types', 'Training seed events');
        self::assertStringList($events, 'names', 'Training seed events');
        self::assertOptionalString($events, 'location', 'Training seed events');
        self::assertStringList($recommendations, 'outsiders', 'Training seed recommendations');
        self::assertStringList($recommendations, 'reasons', 'Training seed recommendations');
        $count = $recommendations['count'] ?? 100;
        if (!is_int($count) || $count < 0 || $count > self::MAX_RECOMMENDATIONS) {
            throw new RuntimeException(sprintf(
                'Training seed recommendations.count must be a whole number from 0 to %d.',
                self::MAX_RECOMMENDATIONS,
            ));
        }
        foreach ($defaults as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new RuntimeException('Training seed member_defaults must map names to string values.');
            }
        }
    }

    /**
     * @param array<string, mixed> $data Object to check
     * @param string $field Required string field
     * @param string $label Error label
     * @return void
     */
    private static function assertString(array $data, string $field, string $label): void
    {
        if (!is_string($data[$field] ?? null) || trim($data[$field]) === '') {
            throw new RuntimeException(sprintf('%s needs a non-empty %s.', $label, $field));
        }
    }

    /**
     * @param array<string, mixed> $data Object to check
     * @param string $field Optional string field; null means unscoped
     * @param string $label Error label
     * @return void
     */
    private static function assertOptionalString(array $data, string $field, string $label): void
    {
        if (isset($data[$field]) && !is_string($data[$field])) {
            throw new RuntimeException(sprintf('%s %s must be text or null.', $label, $field));
        }
    }

    /**
     * @param array<string, mixed> $data Object to check
     * @param string $field Optional list-of-strings field
     * @param string $label Error label
     * @return void
     */
    private static function assertStringList(array $data, string $field, string $label): void
    {
        if (!array_key_exists($field, $data)) {
            return;
        }
        if (!is_array($data[$field]) || !array_is_list($data[$field])) {
            throw new RuntimeException(sprintf('%s %s must be a list of text.', $label, $field));
        }
        foreach ($data[$field] as $value) {
            if (!is_string($value)) {
                throw new RuntimeException(sprintf('%s %s must be a list of text.', $label, $field));
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function members(): array
    {
        return array_values($this->data['members']);
    }

    /**
     * The administrator persona that owns system actions (member 1).
     *
     * @return array<string, mixed>
     */
    public function systemMember(): array
    {
        foreach ($this->data['members'] as $member) {
            if (($member['persona'] ?? null) === 'admin') {
                return $member;
            }
        }

        return array_values($this->data['members'])[0];
    }

    /**
     * Fictional contact details for personas that do not set their own.
     *
     * `{n}` becomes a house number and `{nn}` a two-digit sequence; phone numbers
     * default to the reserved fictional 555-01xx range.
     *
     * @param int $index Zero-based persona position
     * @return array{street_address: string, city: string, state: string, zip: string, phone_number: string}
     */
    public function memberDefaults(int $index): array
    {
        $defaults = array_merge([
            'street_address' => '{n} Practice Lane',
            'city' => 'Training Town',
            'state' => 'TX',
            'zip' => '75001',
            'phone_number' => '555-01{nn}',
        ], array_map('strval', (array)($this->data['member_defaults'] ?? [])));
        $tokens = ['{n}' => (string)(100 + $index * 7), '{nn}' => sprintf('%02d', $index % 100)];

        return array_map(static fn(string $value): string => strtr($value, $tokens), $defaults);
    }

    /**
     * Application settings that replace the copied production values.
     *
     * @return array<string, string>
     */
    public function settings(): array
    {
        return $this->data['settings'] ?? [];
    }

    /**
     * Apply the seed settings to copied app_settings rows, adding any that are missing.
     *
     * @param list<array<string, mixed>> $rows Copied app_settings rows
     * @param string $now Timestamp for added rows
     * @return list<array<string, mixed>>
     */
    public function applySettings(array $rows, string $now): array
    {
        $overrides = $this->settings();
        foreach ($rows as $index => $row) {
            $name = (string)($row['name'] ?? '');
            if (array_key_exists($name, $overrides)) {
                $rows[$index]['value'] = $overrides[$name];
                unset($overrides[$name]);
            }
        }
        $nextId = max([0, ...array_map('intval', array_column($rows, 'id'))]) + 1;
        foreach ($overrides as $name => $value) {
            $rows[] = [
                'id' => $nextId++,
                'name' => $name,
                'value' => $value,
                'type' => 'string',
                'required' => false,
                'created' => $now,
                'modified' => $now,
            ];
        }

        return $rows;
    }

    /**
     * Let seed names that production renamed resolve to production's names.
     *
     * For each kind in production_names, a seed name the catalogue does not have is pointed at the
     * catalogue entry for the mapped production name. A name the catalogue already has is left as
     * it is, so the same seed works against databases that still use the seed's names.
     *
     * @param array<string, mixed> $catalog Catalogue with name-indexed kinds
     * @param callable(string): string $key Name normaliser used by the catalogue
     * @return array<string, mixed>
     */
    public function applyProductionNames(array $catalog, callable $key): array
    {
        $resolved = $catalog;
        foreach ($this->data['production_names'] ?? [] as $kind => $map) {
            foreach ($map as $seedName => $productionName) {
                $seedKey = $key((string)$seedName);
                $productionKey = $key($productionName);
                if (!isset($catalog[$kind][$seedKey]) && isset($catalog[$kind][$productionKey])) {
                    $resolved[$kind][$seedKey] = $catalog[$kind][$productionKey];
                }
            }
        }

        return $resolved;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pendingHires(): array
    {
        return array_values($this->data['pending_hires'] ?? []);
    }

    /**
     * @return array{gathering_types: list<string>, names: list<string>, location: string}
     */
    public function events(): array
    {
        $events = $this->data['events'] ?? [];

        return [
            'gathering_types' => array_values($events['gathering_types'] ?? ['Kingdom Event']),
            'names' => array_values($events['names'] ?? []),
            'location' => (string)($events['location'] ?? ''),
        ];
    }

    /**
     * @return array{count: int, outsiders: list<string>, reasons: list<string>}
     */
    public function recommendations(): array
    {
        $recommendations = $this->data['recommendations'] ?? [];
        $reasons = array_values($recommendations['reasons'] ?? []);

        return [
            'count' => (int)($recommendations['count'] ?? 100),
            'outsiders' => array_values($recommendations['outsiders'] ?? []),
            'reasons' => $reasons !== [] ? $reasons : ['Recommended for consistent service to the kingdom.'],
        ];
    }
}
