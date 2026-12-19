<?php
declare(strict_types=1);

namespace App\Test\TestCase\Mailer;

use App\Mailer\Transport\MailpitApiTransport;
use Cake\Http\Client;
use Cake\Http\Client\Response;
use Cake\Mailer\Message;
use Cake\TestSuite\TestCase;
use RuntimeException;

class MailpitApiTransportTest extends TestCase
{
    private const URL = 'https://mailpit.example.test/api/v1/send';

    private function transport(Client $client): MailpitApiTransport
    {
        return (new MailpitApiTransport([
            'endpoint' => self::URL,
            'username' => 'capture',
            'password' => 'test-only',
        ]))->setHttpClient($client);
    }

    private function message(): Message
    {
        return (new Message())
            ->setFrom(['from@example.test' => 'Sender'])
            ->setTo(['to@example.test' => 'Recipient'])
            ->setSubject('Capture — test')
            ->setBodyText('Plain message');
    }

    public function testMultipartCapturePreservesRecipientsAndBinaryData(): void
    {
        $bytes = str_repeat("\0\xFF", 50);
        $message = $this->message()
            ->setEmailFormat('both')
            ->setBodyHtml('<b>HTML</b>')
            ->setCc('cc@example.test')
            ->setBcc('bcc@example.test')
            ->setReplyTo('reply@example.test')
            ->setAttachments([
                'inline.bin' => ['data' => $bytes, 'contentId' => 'cid-test'],
                'sample.txt' => ['file' => __FILE__, 'mimetype' => 'text/plain'],
            ]);

        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('post')->willReturnCallback(
            function (string $url, string $body, array $options) use ($bytes): Response {
                $this->assertSame(self::URL, $url);
                $this->assertFalse($options['redirect']);
                $this->assertSame('Basic ' . base64_encode('capture:test-only'), $options['headers']['Authorization']);
                $this->assertSame('application/json', $options['headers']['Content-Type']);
                $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(['Email' => 'from@example.test', 'Name' => 'Sender'], $data['From']);
                $this->assertSame([['Email' => 'to@example.test', 'Name' => 'Recipient']], $data['To']);
                $this->assertSame('cc@example.test', $data['Cc'][0]['Email']);
                $this->assertSame(['bcc@example.test'], $data['Bcc']);
                $this->assertSame('reply@example.test', $data['ReplyTo'][0]['Email']);
                $this->assertSame('Capture — test', $data['Subject']);
                $this->assertSame('Plain message', $data['Text']);
                $this->assertSame('<b>HTML</b>', $data['HTML']);
                $this->assertSame(base64_encode($bytes), $data['Attachments'][0]['Content']);
                $this->assertSame('cid-test', $data['Attachments'][0]['ContentID']);
                $this->assertSame('sample.txt', $data['Attachments'][1]['Filename']);
                $this->assertSame('text/plain', $data['Attachments'][1]['ContentType']);
                $this->assertSame(file_get_contents(__FILE__), base64_decode($data['Attachments'][1]['Content']));

                return new Response(['HTTP/1.1 200 OK'], '{"ID":"captured"}');
            },
        );
        $result = $this->transport($client)->send($message);
        $this->assertArrayHasKey('message', $result);
        $this->assertStringNotContainsString('bcc@example.test', $result['headers']);
    }

    public function testBadConfigurationFailsBeforeMakingRequests(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->never())->method('post');
        $invalid = [
            ['endpoint' => 'http://mailpit.example.test/api/v1/send'],
            ['endpoint' => 'https://user@example.test/api/v1/send'],
            ['endpoint' => self::URL . '?redirect=true'],
            ['endpoint' => 'https://mailpit.example.test/api/v1/messages'],
            ['password' => ''],
            ['username' => ''],
        ];
        foreach ($invalid as $config) {
            try {
                $this->transport($client)->setConfig($config)->send($this->message());
                $this->fail('Expected an invalid Mailpit configuration to block delivery.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Mailpit', $error->getMessage());
            }
        }
    }

    public function testRedirectsErrorsAndMissingIdsFailWithoutLoggingResponseContents(): void
    {
        foreach (['302 Found', '401 Unauthorized', '500 Error', '200 OK'] as $status) {
            $client = $this->createMock(Client::class);
            $client->expects($this->once())->method('post')->willReturn(
                new Response(['HTTP/1.1 ' . $status], 'sensitive response'),
            );
            try {
                $this->transport($client)->send($this->message());
                $this->fail('The queue must see an error on unsuccessful delivery.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Mailpit', $error->getMessage());
                $this->assertStringNotContainsString('sensitive', $error->getMessage());
            }
        }
    }
}
