<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\mail\CaptureRecord;
use ledgehq\craftledge\mail\MailSpool;
use ledgehq\craftledge\mail\SandboxCaptureTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Crypto\SMimeEncrypter;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;

final class CaptureRecordTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ledge-record-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        CountingStream::$reads = 0;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->dir);

        if (in_array('ledgetest', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('ledgetest');
        }
    }

    public function testAddressesBccAndEnvelopeRecipientsAreCaptured(): void
    {
        $email = (new Email())
            ->from(new Address('site@example.test', 'The Site'))
            ->to('person@example.test')
            ->cc('copy@example.test')
            ->bcc('hidden@example.test')
            ->replyTo('reply@example.test')
            ->subject('Your order')
            ->html('<p>Thanks</p>')
            ->text('Thanks');
        $email->getHeaders()->addTextHeader('X-Formie-Submission', '42');
        $email->getHeaders()->addTextHeader('X-Secret-Token-Not-Selected', 'kept, X- headers are selected');
        $email->getHeaders()->addTextHeader('Authorization-Ish', 'dropped');

        $record = $this->capture($email, new Envelope(new Address('bounce@example.test'), [
            new Address('person@example.test'),
            new Address('hidden@example.test'),
            new Address('extra@example.test'),
        ]));

        self::assertSame(CaptureRecord::VERSION, $record['version']);
        self::assertSame('console', $record['context']);
        self::assertNull($record['request_uri']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $record['captured_at']);
        self::assertNotEmpty($record['message_id']);
        self::assertSame('Your order', $record['subject']);
        self::assertSame([['address' => 'site@example.test', 'name' => 'The Site']], $record['from']);
        self::assertSame([['address' => 'person@example.test', 'name' => '']], $record['to']);
        self::assertSame([['address' => 'copy@example.test', 'name' => '']], $record['cc']);
        self::assertSame([['address' => 'hidden@example.test', 'name' => '']], $record['bcc']);
        self::assertSame([['address' => 'reply@example.test', 'name' => '']], $record['reply_to']);
        self::assertSame([
            'sender' => 'bounce@example.test',
            'recipients' => ['person@example.test', 'hidden@example.test', 'extra@example.test'],
        ], $record['envelope']);
        self::assertSame('<p>Thanks</p>', $record['html']);
        self::assertSame('Thanks', $record['text']);
        self::assertFalse($record['truncated']);
        self::assertNull($record['body_unavailable']);
        self::assertSame([], $record['omitted']);

        $headerNames = array_column($record['headers'], 'name');
        self::assertContains('X-Formie-Submission', $headerNames);
        self::assertNotContains('Authorization-Ish', $headerNames);
        self::assertNotContains('Subject', $headerNames);
    }

    public function testTheEnvelopeDefaultsToTheMessageRecipients(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->bcc('b@example.test')->subject('Hi')->text('x');

        $record = $this->capture($email);

        self::assertSame('site@example.test', $record['envelope']['sender']);
        self::assertSame(['a@example.test', 'b@example.test'], $record['envelope']['recipients']);
    }

    public function testAttachmentsAreListedWithoutTheirBytes(): void
    {
        $path = $this->dir . '/invoice.pdf';
        file_put_contents($path, str_repeat('PDFBYTES-', 100));

        stream_wrapper_register('ledgetest', CountingStream::class);
        $stream = fopen('ledgetest://report', 'r');

        $email = (new Email())
            ->from('site@example.test')
            ->to('a@example.test')
            ->subject('Files')
            ->text('See attached')
            ->attachFromPath($path, 'invoice.pdf', 'application/pdf')
            ->attach('INLINE-CONTENT-MARKER', 'notes.txt', 'text/plain')
            ->attach($stream, 'report.csv', 'text/csv')
            ->embed('LOGO-BYTES-MARKER', 'logo.png', 'image/png');

        $json = $this->captureJson($email);
        $record = json_decode($json, true);

        self::assertSame([
            ['filename' => 'invoice.pdf', 'content_type' => 'application/pdf', 'size_bytes' => 900, 'inline' => false],
            ['filename' => 'notes.txt', 'content_type' => 'text/plain', 'size_bytes' => 21, 'inline' => false],
            ['filename' => 'report.csv', 'content_type' => 'text/csv', 'size_bytes' => null, 'inline' => false],
            ['filename' => 'logo.png', 'content_type' => 'image/png', 'size_bytes' => 17, 'inline' => true],
        ], $record['attachments']);
        self::assertSame(0, CountingStream::$reads, 'a stream attachment is never read');
        self::assertStringNotContainsString('PDFBYTES', $json);
        self::assertStringNotContainsString('INLINE-CONTENT-MARKER', $json);
        self::assertStringNotContainsString('LOGO-BYTES-MARKER', $json);
    }

    public function testAttachmentEntriesAreCapped(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Many')->text('x');
        for ($i = 0; $i < CaptureRecord::MAX_ATTACHMENTS + 5; $i++) {
            $email->attach('x', "file{$i}.txt", 'text/plain');
        }

        $record = $this->capture($email);

        self::assertCount(CaptureRecord::MAX_ATTACHMENTS, $record['attachments']);
        self::assertSame(5, $record['omitted']['attachments']);
    }

    public function testAddressHeaderAndSubjectBounds(): void
    {
        $email = (new Email())->from('site@example.test')->subject(str_repeat('é', 1000))->text('x');
        for ($i = 0; $i < CaptureRecord::MAX_ADDRESSES + 50; $i++) {
            $email->addTo("person{$i}@example.test");
        }
        for ($i = 0; $i < CaptureRecord::MAX_HEADERS + 5; $i++) {
            $email->getHeaders()->addTextHeader("X-Custom-{$i}", str_repeat('v', 2000));
        }

        $record = $this->capture($email);

        self::assertCount(CaptureRecord::MAX_ADDRESSES, $record['to']);
        self::assertSame(50, $record['omitted']['to']);
        self::assertCount(CaptureRecord::MAX_ADDRESSES, $record['envelope']['recipients']);
        self::assertSame(50, $record['omitted']['envelope_recipients']);
        self::assertCount(CaptureRecord::MAX_HEADERS, $record['headers']);
        self::assertSame(5, $record['omitted']['headers']);
        self::assertSame(CaptureRecord::MAX_HEADER_BYTES, strlen($record['headers'][0]['value']));
        self::assertLessThanOrEqual(CaptureRecord::MAX_SUBJECT_BYTES, strlen($record['subject']));
        self::assertTrue(mb_check_encoding($record['subject'], 'UTF-8'), 'cut on a character boundary');
    }

    public function testBodiesAreCutToTheirLimits(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Big')
            ->html(str_repeat('h', CaptureRecord::MAX_HTML_BYTES + 100))
            ->text(str_repeat('t', CaptureRecord::MAX_TEXT_BYTES + 100));

        $record = $this->capture($email);

        self::assertSame(CaptureRecord::MAX_HTML_BYTES, strlen($record['html']));
        self::assertSame(CaptureRecord::MAX_TEXT_BYTES, strlen($record['text']));
        self::assertTrue($record['truncated']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function escapeHeavyBodies(): array
    {
        return [
            'quotes double when escaped' => [str_repeat('"', CaptureRecord::MAX_HTML_BYTES), str_repeat('\\', CaptureRecord::MAX_TEXT_BYTES)],
            'control characters grow sixfold' => [str_repeat("\x01", CaptureRecord::MAX_HTML_BYTES), str_repeat("\x02", CaptureRecord::MAX_TEXT_BYTES)],
            'invalid UTF-8 is substituted' => [str_repeat("\xff", CaptureRecord::MAX_HTML_BYTES), str_repeat("\xfe", CaptureRecord::MAX_TEXT_BYTES)],
        ];
    }

    /**
     * @dataProvider escapeHeavyBodies
     */
    public function testTheEncodedRecordFitsTheLimit(string $html, string $text): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Escapes')->html($html)->text($text);

        $json = $this->captureJson($email);
        $record = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertLessThanOrEqual(CaptureRecord::MAX_ENCODED_BYTES, strlen($json));
        self::assertTrue($record['truncated']);
        self::assertSame('a@example.test', $record['to'][0]['address']);
    }

    public function testAnEscapeHeavyBodyKeepsThePrefixThatFits(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Escapes')
            ->html(str_repeat("\x01", CaptureRecord::MAX_HTML_BYTES));

        $json = $this->captureJson($email);
        $record = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertLessThanOrEqual(CaptureRecord::MAX_ENCODED_BYTES, strlen($json));
        self::assertTrue($record['truncated']);
        self::assertGreaterThan(CaptureRecord::MAX_HTML_BYTES / 6, strlen($record['html']), 'cut in proportion, not emptied');
    }

    public function testNonAsciiSubjectsAndHeadersAreStoredAsUtf8(): void
    {
        $subject = 'Café — Résumé 🎉 ' . str_repeat('ünïcödé ', 20);
        $email = (new Email())
            ->from(new Address('site@example.test', 'Café Owner'))
            ->sender(new Address('sender@example.test', 'Señor Sender'))
            ->to('a@example.test')
            ->subject($subject)
            ->text('x');
        $email->getHeaders()->addTextHeader('X-Campaign', 'Été — été');

        $record = $this->capture($email);
        $headers = array_column($record['headers'], 'value', 'name');

        self::assertSame($subject, $record['subject']);
        self::assertSame('Été — été', $headers['X-Campaign']);
        self::assertSame('Señor Sender <sender@example.test>', $headers['Sender']);
        self::assertSame('Café Owner', $record['from'][0]['name']);
        self::assertStringNotContainsString('=?', json_encode($record, JSON_UNESCAPED_UNICODE));
    }

    public function testASubjectCutStaysReadable(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject(str_repeat('é', 1000))->text('x');

        $record = $this->capture($email);

        self::assertStringStartsWith('éé', $record['subject']);
        self::assertSame(CaptureRecord::MAX_SUBJECT_BYTES, strlen($record['subject']));
    }

    public function testABodyStreamThatCannotBeRewoundIsNotReadAndCountsAsCut(): void
    {
        $pipe = popen('exit 0', 'r');
        self::assertIsResource($pipe);

        try {
            $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Piped')->text($pipe);
            $record = $this->capture($email);
        } finally {
            pclose($pipe);
        }

        self::assertNull($record['text']);
        self::assertTrue($record['truncated']);
    }

    public function testAnAttachmentStreamThatIsNotARegularFileHasNoSize(): void
    {
        $pipe = popen('exit 0', 'r');
        self::assertIsResource($pipe);

        try {
            $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Piped')->text('x')
                ->attach($pipe, 'piped.txt', 'text/plain');
            $record = $this->capture($email);
        } finally {
            pclose($pipe);
        }

        self::assertNull($record['attachments'][0]['size_bytes']);
    }

    public function testASignedBccOnlyMessageWithNothingExpectedIsCapturedNotThrown(): void
    {
        $email = (new Email())->from('site@example.test')->bcc('hidden@example.test')->subject('Signed')->text('SIGNED-BODY');
        $signed = $this->dkim()->sign($email);

        $json = $this->captureJson($signed);
        $record = json_decode($json, true);

        self::assertSame(CaptureRecord::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED, $record['body_unavailable']);
        self::assertSame('Signed', $record['subject']);
        self::assertSame([], $record['bcc'], 'signing removed the Bcc header');
        self::assertStringNotContainsString('SIGNED-BODY', $json);
    }

    public function testAnExpectedEmailIsCapturedInsteadOfItsSignedCopy(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->bcc('hidden@example.test')->subject('Signed')->text('SIGNED-BODY');
        $other = (new Email())->from('site@example.test')->to('a@example.test')->subject('Another')->text('OTHER-BODY');

        $transport = new SandboxCaptureTransport(new MailSpool($this->dir));
        $transport->expect($email, true);
        $transport->expect($other, true);
        $transport->send($this->dkim()->sign($email));

        $record = $this->onlyRecord();
        self::assertNull($record['body_unavailable']);
        self::assertSame('SIGNED-BODY', $record['text']);
        self::assertSame([['address' => 'hidden@example.test', 'name' => '']], $record['bcc']);
        self::assertSame(['a@example.test', 'hidden@example.test'], $record['envelope']['recipients']);
    }

    public function testAnUnmatchedSignedMessageFallsBackToMetadata(): void
    {
        $expected = (new Email())->from('site@example.test')->to('a@example.test')->subject('Expected')->text('EXPECTED-BODY');
        $sent = (new Email())->from('site@example.test')->to('a@example.test')->subject('Different')->text('SENT-BODY');

        $transport = new SandboxCaptureTransport(new MailSpool($this->dir));
        $transport->expect($expected);
        $transport->send($this->dkim()->sign($sent));

        $record = $this->onlyRecord();
        self::assertSame('Different', $record['subject']);
        self::assertSame(CaptureRecord::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED, $record['body_unavailable']);
        self::assertNull($record['text']);
    }

    public function testSeveralMatchingExpectedEmailsFallBackToMetadata(): void
    {
        $first = (new Email())->from('site@example.test')->to('a@example.test')->bcc('first@example.test')->subject('Same')->text('FIRST-BODY');
        $second = (new Email())->from('site@example.test')->to('a@example.test')->bcc('second@example.test')->subject('Same')->text('SECOND-BODY');
        $first->getHeaders()->addIdHeader('Message-ID', 'same-id@example.test');
        $second->getHeaders()->addIdHeader('Message-ID', 'same-id@example.test');

        $transport = new SandboxCaptureTransport(new MailSpool($this->dir));
        $transport->expect($first);
        $transport->expect($second);
        $transport->send($this->dkim()->sign($second));

        $record = $this->onlyRecord();
        $json = json_encode($record);
        self::assertSame(CaptureRecord::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED, $record['body_unavailable']);
        self::assertSame([], $record['bcc']);
        self::assertStringNotContainsString('BODY', (string)$json);
    }

    public function testAnExpectedEmailGetsAMessageIdItsSignedCopyKeeps(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Same')->text('REAL-BODY');
        $twin = (new Email())->from('site@example.test')->to('a@example.test')->subject('Same')->text('TWIN-BODY');

        $transport = new SandboxCaptureTransport(new MailSpool($this->dir));
        $transport->expect($twin, true);
        $transport->expect($email, true);
        self::assertTrue($email->getHeaders()->has('Message-ID'));
        $transport->send($this->dkim()->sign($email));

        self::assertSame('REAL-BODY', $this->onlyRecord()['text']);
    }

    public function testExpectAssignsNoMessageIdUnlessAsked(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Plain')->text('x');

        (new SandboxCaptureTransport(new MailSpool($this->dir)))->expect($email);

        self::assertFalse($email->getHeaders()->has('Message-ID'));
    }

    public function testACopyWithoutAMessageIdIsNeverMatched(): void
    {
        if (!function_exists('openssl_pkcs7_encrypt')) {
            self::markTestSkipped('openssl is not available.');
        }

        $cancelled = (new Email())->from('site@example.test')->to('a@example.test')->bcc('leaked-bcc@example.test')
            ->subject('Same')->text('WRONG-CANCELLED-BODY');
        $real = (new Email())->from('site@example.test')->to('a@example.test')->subject('Same')->text('REAL-OUTER');

        $transport = new SandboxCaptureTransport(new MailSpool($this->dir));
        $transport->expect($cancelled);
        $encrypted = (new SMimeEncrypter($this->certificate()))->encrypt($real);
        self::assertFalse($encrypted->getHeaders()->has('Message-ID'));
        $transport->send($encrypted);

        $record = $this->onlyRecord();
        $json = (string)json_encode($record);
        self::assertSame(CaptureRecord::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED, $record['body_unavailable']);
        self::assertSame([], $record['bcc']);
        self::assertStringNotContainsString('WRONG-CANCELLED-BODY', $json);
        self::assertStringNotContainsString('leaked-bcc', $json);
    }

    public function testTheTransportNeverThrows(): void
    {
        $spool = new MailSpool($this->dir);
        $transport = new SandboxCaptureTransport($spool);

        self::assertNull($transport->send(new ThrowingEmail()));
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 1], $spool->getCounts());
        self::assertSame([], glob($this->dir . '/*.json'));
    }

    public function testEncodeShedsHeadersAndLongListsWhenTheBodiesAreNotEnough(): void
    {
        $email = (new Email())->from('site@example.test')->subject('Crowded')->text('x');
        for ($i = 0; $i < 60; $i++) {
            $email->addBcc("person{$i}@example.test");
        }
        $email->getHeaders()->addTextHeader('X-Big', str_repeat('v', 1000));

        $record = CaptureRecord::build($email, Envelope::create($email), '01J00000000000000000000000', 1.5, ['context' => 'console', 'request_uri' => null]);
        $json = CaptureRecord::encode($record, 3000);
        $decoded = json_decode($json, true);

        self::assertLessThanOrEqual(3000, strlen($json));
        self::assertSame([], $decoded['headers']);
        self::assertCount(10, $decoded['bcc']);
        self::assertSame(50, $decoded['omitted']['bcc']);
        self::assertTrue($decoded['truncated']);

        $this->expectException(RuntimeException::class);
        CaptureRecord::encode($record, 200);
    }

    public function testAnEncryptedMessageIsCapturedAsMetadataOnly(): void
    {
        if (!function_exists('openssl_pkcs7_encrypt')) {
            self::markTestSkipped('openssl is not available.');
        }

        $certificate = $this->certificate();
        $email = (new Email())->from('site@example.test')->to('a@example.test')->bcc('hidden@example.test')
            ->subject('Encrypted')->text('SECRET-BODY-MARKER');

        $encrypted = (new SMimeEncrypter($certificate))->encrypt($email);
        self::assertNotInstanceOf(Email::class, $encrypted);

        $json = $this->captureJson($encrypted);
        $record = json_decode($json, true);

        self::assertSame(CaptureRecord::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED, $record['body_unavailable']);
        self::assertSame('Encrypted', $record['subject']);
        self::assertSame('a@example.test', $record['to'][0]['address']);
        self::assertSame('hidden@example.test', $record['bcc'][0]['address']);
        self::assertSame(['a@example.test', 'hidden@example.test'], $record['envelope']['recipients']);
        self::assertNull($record['html']);
        self::assertNull($record['text']);
        self::assertSame([], $record['attachments']);
        self::assertStringNotContainsString('SECRET-BODY-MARKER', $json);
    }

    public function testAMessageThatIsNotAnEmailFallsBackToMetadata(): void
    {
        $headers = (new Headers())
            ->addMailboxListHeader('From', ['site@example.test'])
            ->addMailboxListHeader('To', ['a@example.test'])
            ->addTextHeader('Subject', 'Signed');
        $message = new Message($headers, new TextPart('BODY-MARKER'));

        $json = $this->captureJson($message);
        $record = json_decode($json, true);

        self::assertSame(CaptureRecord::BODY_UNAVAILABLE_SIGNED_OR_ENCRYPTED, $record['body_unavailable']);
        self::assertSame('Signed', $record['subject']);
        self::assertSame('site@example.test', $record['from'][0]['address']);
        self::assertStringNotContainsString('BODY-MARKER', $json);
    }

    public function testANonUtf8BodyIsConverted(): void
    {
        $email = (new Email())->from('site@example.test')->to('a@example.test')->subject('Latin')
            ->text(mb_convert_encoding('café', 'ISO-8859-1', 'UTF-8'), 'iso-8859-1');

        self::assertSame('café', $this->capture($email)['text']);
    }

    /**
     * @return array<string, mixed>
     */
    private function capture(RawMessage $message, ?Envelope $envelope = null): array
    {
        return json_decode($this->captureJson($message, $envelope), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function onlyRecord(): array
    {
        $files = glob($this->dir . '/*.json') ?: [];
        self::assertCount(1, $files);

        return json_decode((string)file_get_contents($files[0]), true, 512, JSON_THROW_ON_ERROR);
    }

    private function dkim(): DkimSigner
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            self::markTestSkipped('openssl could not create a key.');
        }

        return new DkimSigner($pem, 'example.test', 'ledge');
    }

    private function captureJson(RawMessage $message, ?Envelope $envelope = null): string
    {
        $spool = new MailSpool($this->dir);
        (new SandboxCaptureTransport($spool))->send($message, $envelope);

        $files = glob($this->dir . '/*.json') ?: [];
        self::assertCount(1, $files, 'one capture file: ' . json_encode($spool->getCounts()));

        return (string)file_get_contents($files[0]);
    }

    private function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            self::markTestSkipped('openssl could not create a key.');
        }

        $csr = openssl_csr_new(['commonName' => 'ledge-test'], $key);
        $certificate = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1);
        if ($certificate === false || !openssl_x509_export($certificate, $pem)) {
            self::markTestSkipped('openssl could not create a certificate.');
        }

        $path = $this->dir . '/cert.pem';
        file_put_contents($path, $pem);

        return $path;
    }
}

final class ThrowingEmail extends Email
{
    public function getHeaders(): Headers
    {
        throw new \LogicException('Broken headers.');
    }
}

final class CountingStream
{
    public static int $reads = 0;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        self::$reads++;

        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return false;
    }
}
