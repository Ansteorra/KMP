<?php
declare(strict_types=1);

namespace App\Mailer\Transport;

use Cake\Mailer\Message;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

/** Capture test mail via the deployment's Mailpit Send API, without SMTP fallback. */
final class MailpitApiTransport extends ApiTransport
{
    /**
     * @inheritDoc
     */
    public function send(Message $message): array
    {
        $this->checkRecipient($message);
        $endpoint = (string)$this->getConfig('endpoint', env('MAILPIT_API_URL', ''));
        $username = (string)$this->getConfig('username', env('MAILPIT_API_USERNAME', 'capture'));
        $password = (string)$this->getConfig('password');
        if (
            !filter_var($endpoint, FILTER_VALIDATE_URL)
            || !preg_match('#\Ahttps://[a-z0-9.-]+(?::[0-9]+)?/api/v1/send\z#i', $endpoint)
        ) {
            throw new RuntimeException('Mailpit requires an HTTPS endpoint ending in /api/v1/send.');
        }
        if (trim($username) === '' || str_contains($username, ':') || trim($password) === '') {
            throw new RuntimeException('Mailpit send credentials are missing or invalid.');
        }

        $sender = $this->getSender($message);
        $payload = [
            'From' => ['Email' => $sender['email'], 'Name' => $sender['name']],
            'To' => $this->addresses($message->getTo()),
            'Cc' => $this->addresses($message->getCc()),
            'Bcc' => array_keys($message->getBcc()),
            'ReplyTo' => $this->addresses($message->getReplyTo()),
            'Subject' => $message->getOriginalSubject(),
            'Attachments' => $this->attachments($message),
        ];
        if ($message->getEmailFormat() !== 'html') {
            $payload['Text'] = $message->getBodyText();
        }
        if ($message->getEmailFormat() !== 'text') {
            $payload['HTML'] = $message->getBodyHtml();
        }

        $response = $this->getHttpClient()->post(
            $endpoint,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            [
                'redirect' => false,
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($username . ':' . $password),
                    'Content-Type' => 'application/json',
                ],
            ],
        );

        // A proxy login page can also return 200. Never include the response body in queue errors.
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Mailpit rejected the message (HTTP ' . $response->getStatusCode() . ').');
        }
        $result = json_decode($response->getStringBody(), true);
        if (!is_string($result['ID'] ?? null) || trim($result['ID']) === '') {
            throw new RuntimeException('Mailpit did not return a message ID.');
        }

        return $this->buildResult($message);
    }

    /**
     * @param array<string, string> $addresses CakePHP address map.
     * @return list<array{Email: string, Name: string}>
     */
    private function addresses(array $addresses): array
    {
        $result = [];
        foreach ($addresses as $email => $name) {
            $result[] = ['Email' => $email, 'Name' => $email === $name ? '' : $name];
        }

        return $result;
    }

    /**
     * @return list<array<string, string>>
     */
    private function attachments(Message $message): array
    {
        $result = [];
        foreach ($message->getAttachments() as $filename => $attachment) {
            if (isset($attachment['data'])) {
                // Message::setAttachments() already base64-encodes in-memory attachment data.
                $content = str_replace(["\r", "\n"], '', $attachment['data']);
            } else {
                $file = $attachment['file'];
                $bytes = $file instanceof UploadedFileInterface
                    ? (string)$file->getStream()
                    : file_get_contents($file);
                if ($bytes === false) {
                    throw new RuntimeException('Mailpit attachment could not be read.');
                }
                $content = base64_encode($bytes);
            }

            $part = [
                'Filename' => (string)$filename,
                'ContentType' => $attachment['mimetype'] ?? 'application/octet-stream',
                'Content' => $content,
            ];
            if (!empty($attachment['contentId'])) {
                $part['ContentID'] = $attachment['contentId'];
            }
            $result[] = $part;
        }

        return $result;
    }
}
