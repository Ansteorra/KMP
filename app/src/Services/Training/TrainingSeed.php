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
 */
final class TrainingSeed
{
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
            if (TrainingConfigCatalog::isSecretSetting($name)) {
                throw new RuntimeException(sprintf('Training seed cannot set credential setting %s.', $name));
            }
        }
        foreach ($data['pending_hires'] ?? [] as $hire) {
            if (!isset($keys[$hire['member'] ?? ''])) {
                throw new RuntimeException(sprintf('Pending hire refers to unknown member %s.', $hire['member'] ?? ''));
            }
        }

        return new self($data);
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
