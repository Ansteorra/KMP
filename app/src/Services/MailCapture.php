<?php
declare(strict_types=1);

namespace App\Services;

use Cake\Core\Configure;

/**
 * Deployment-wide capture mailbox (for example Mailpit).
 *
 * Tenants in email mode "capture", and every training tenant, send only here.
 * When no capture host is configured their mail is discarded, never sent
 * through the platform transport.
 */
final class MailCapture
{
    /**
     * Whether a capture SMTP host is configured.
     *
     * @return bool
     */
    public static function isConfigured(): bool
    {
        return self::host() !== '';
    }

    /**
     * Cake transport configuration for captured mail.
     *
     * @return array<string, mixed>
     */
    public static function transportConfig(): array
    {
        if (!self::isConfigured()) {
            return ['className' => 'Debug'];
        }
        $config = [
            'className' => 'Smtp',
            'host' => self::host(),
            'port' => (int)Configure::read('MailCapture.port', 1025),
            'client' => null,
            'tls' => (bool)Configure::read('MailCapture.tls', false),
        ];
        $username = trim((string)Configure::read('MailCapture.username', ''));
        if ($username !== '') {
            $config['username'] = $username;
        }

        return $config;
    }

    /**
     * @return string
     */
    private static function host(): string
    {
        return trim((string)Configure::read('MailCapture.host', ''));
    }
}
