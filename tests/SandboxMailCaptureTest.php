<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use Craft;
use craft\mail\Mailer as CraftMailer;
use ledgehq\craftledge\mail\MailSpool;
use ledgehq\craftledge\mail\SandboxCaptureTransport;
use ledgehq\craftledge\mail\SandboxMailCapture;
use ledgehq\craftledge\models\Settings;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Yii;
use yii\log\Dispatcher;
use yii\log\Logger;
use yii\log\Target;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\symfonymailer\Mailer as SymfonyBridgeMailer;

final class SandboxMailCaptureTest extends TestCase
{
    private mixed $previousApp;
    private string $spoolDir;
    private RecordingLogTarget $logTarget;

    protected function setUp(): void
    {
        $this->previousApp = Craft::$app;
        $this->spoolDir = sys_get_temp_dir() . '/ledge-mail-' . bin2hex(random_bytes(6));
        mkdir($this->spoolDir, 0700);

        $this->logTarget = new RecordingLogTarget();
        Yii::setLogger(new Logger());
        $dispatcher = new Dispatcher(['targets' => ['test' => $this->logTarget]]);

        $config = new class() {
            public function getGeneral(): object
            {
                return new class() {
                    public bool $generateTransformsBeforePageLoad = false;

                    public function getTestToEmailAddress(): array
                    {
                        return [];
                    }
                };
            }
        };

        $request = new class() {
            public function getIsConsoleRequest(): bool
            {
                return true;
            }
        };

        Craft::$app = new class($config, $request, $dispatcher) {
            public function __construct(
                private object $config,
                private object $request,
                private Dispatcher $log,
            ) {
            }

            public function getConfig(): object
            {
                return $this->config;
            }

            public function getRequest(): object
            {
                return $this->request;
            }

            public function getLog(): Dispatcher
            {
                return $this->log;
            }
        };
    }

    protected function tearDown(): void
    {
        SandboxMailCapture::reset();
        Craft::$app = $this->previousApp;
        Yii::setLogger(null);

        foreach (['LEDGE_SANDBOX', MailSpool::ENV_DIR] as $name) {
            putenv($name);
            unset($_SERVER[$name], $_ENV[$name]);
        }

        foreach (glob($this->spoolDir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->spoolDir);
    }

    /**
     * @return array<string, array{string|null, bool, bool}>
     */
    public static function registrationCases(): array
    {
        return [
            'sandbox, capture on' => ['true', true, true],
            'sandbox, capture off' => ['true', false, false],
            'not a sandbox' => [null, true, false],
            'sandbox flag false' => ['false', true, false],
        ];
    }

    /**
     * @dataProvider registrationCases
     */
    public function testCaptureIsRegisteredOnlyInASandboxWithTheSettingOn(?string $sandbox, bool $setting, bool $expected): void
    {
        if ($sandbox !== null) {
            putenv("LEDGE_SANDBOX={$sandbox}");
        }

        $registered = SandboxMailCapture::register(
            $this->settings(['sandboxEmailCapture' => $setting]),
            new MailSpool($this->spoolDir),
        );

        $site = new RecordingTransport();
        $mailer = new SymfonyBridgeMailer(['transport' => $site]);
        $sent = $mailer->compose()->setFrom('site@example.test')->setTo('person@example.test')->setSubject('Hello')->setTextBody('Hi')->send();

        self::assertSame($expected, $registered);
        self::assertSame($expected, SandboxMailCapture::isActive());
        self::assertTrue($sent);
        self::assertCount($expected ? 0 : 1, $site->sent, $expected ? 'captured mail must not reach the site transport' : 'mail behaves as the site configures it');
        self::assertCount($expected ? 1 : 0, $this->capturedFiles());
    }

    public function testTheSettingReadsItsEnvVar(): void
    {
        putenv('LEDGE_SANDBOX=true');
        putenv('LEDGE_SANDBOX_EMAIL_CAPTURE=false');

        try {
            self::assertFalse(SandboxMailCapture::register($this->settings([]), new MailSpool($this->spoolDir)));
        } finally {
            putenv('LEDGE_SANDBOX_EMAIL_CAPTURE');
        }
    }

    public function testTheAppMailerAndAFreshMailerAreBothCaptured(): void
    {
        $this->registerCapture();

        $appTransport = new RecordingTransport();
        $freshTransport = new RecordingTransport();
        $appMailer = new CraftMailer(['transport' => $appTransport, 'from' => ['site@example.test' => 'Site']]);
        $freshMailer = new CraftMailer(['transport' => $freshTransport, 'from' => ['site@example.test' => 'Site']]);

        self::assertTrue($appMailer->compose()->setTo('a@example.test')->setSubject('From the app mailer')->setTextBody('a')->send());
        self::assertTrue($freshMailer->compose()->setTo('b@example.test')->setSubject('From a fresh mailer')->setTextBody('b')->send());

        self::assertSame([], $appTransport->sent);
        self::assertSame([], $freshTransport->sent);
        self::assertInstanceOf(SandboxCaptureTransport::class, $appMailer->getTransport());
        self::assertInstanceOf(SandboxCaptureTransport::class, $freshMailer->getTransport());

        $subjects = array_map(static fn(array $record): string => $record['subject'], $this->capturedRecords());
        sort($subjects);
        self::assertSame(['From a fresh mailer', 'From the app mailer'], $subjects);
    }

    public function testACraftMailerIsCapturedEvenWhenAnInstanceHandlerStopsBeforeSend(): void
    {
        $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = new CraftMailer(['transport' => $site, 'from' => 'site@example.test']);
        $mailer->on(BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event): void {
            $event->handled = true;
        });

        self::assertTrue($mailer->compose()->setTo('a@example.test')->setSubject('Stopped')->setTextBody('a')->send());
        self::assertSame([], $site->sent);
        self::assertCount(1, $this->capturedFiles());
    }

    public function testFileTransportIsTurnedOff(): void
    {
        $this->registerCapture();

        $mailer = new SymfonyBridgeMailer(['transport' => new RecordingTransport(), 'useFileTransport' => true]);
        $mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Files')->setTextBody('a')->send();

        self::assertFalse($mailer->useFileTransport);
        self::assertCount(1, $this->capturedFiles());
    }

    public function testAMailerOffTheSymfonyBridgeIsLeftAloneAndCounted(): void
    {
        $spool = $this->registerCapture();

        $mailer = new OtherMailer();
        self::assertTrue($mailer->send(new OtherMessage()));

        self::assertSame(1, $mailer->sentCount);
        self::assertSame([MailSpool::EVENT_UNCAPTURED => 1], $spool->getCounts());
        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame(MailSpool::EVENT_UNCAPTURED, $events[0]['event']);
        self::assertSame(OtherMailer::class, $events[0]['mailer']);
    }

    public function testAMissingSpoolDiscardsAndCountsInsteadOfSending(): void
    {
        $spool = new MailSpool($this->spoolDir . '/missing');
        $this->registerCapture($spool);

        $site = new RecordingTransport();
        $mailer = new SymfonyBridgeMailer(['transport' => $site]);
        $sent = $mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Lost')->setTextBody('a')->send();

        self::assertTrue($sent);
        self::assertSame([], $site->sent);
        self::assertSame([MailSpool::EVENT_DROPPED => 1], $spool->getCounts());
        self::assertFalse(SandboxMailCapture::status()['spoolWritable']);
    }

    public function testNoSpoolDirectoryAtAllStillDiscards(): void
    {
        $spool = new MailSpool(null);
        $this->registerCapture($spool);

        $site = new RecordingTransport();
        $mailer = new SymfonyBridgeMailer(['transport' => $site]);

        self::assertTrue($mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Lost')->setTextBody('a')->send());
        self::assertSame([], $site->sent);
        self::assertSame([MailSpool::EVENT_DROPPED => 1], $spool->getCounts());
    }

    public function testAWriteFailureReturnsNormallyAndKeepsTheCaptureTransport(): void
    {
        $spool = new FailingSpool($this->spoolDir);
        $this->registerCapture($spool);

        $site = new RecordingTransport();
        $mailer = new SymfonyBridgeMailer(['transport' => $site]);

        foreach (['First', 'Second'] as $subject) {
            self::assertTrue($mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject($subject)->setTextBody('a')->send());
        }

        self::assertSame([], $site->sent, 'a failed capture is a lost capture, never a real send');
        self::assertInstanceOf(SandboxCaptureTransport::class, $mailer->getTransport());
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 2], $spool->getCounts());
        self::assertSame([], $this->capturedFiles());
    }

    public function testMailPastThePendingLimitIsDroppedAndCounted(): void
    {
        $spool = $this->registerCapture();

        for ($i = 0; $i < MailSpool::MAX_PENDING; $i++) {
            file_put_contents(sprintf('%s/01J0000000000000000000%04d.json', $this->spoolDir, $i), '{}');
        }

        $mailer = new SymfonyBridgeMailer(['transport' => new RecordingTransport()]);
        self::assertTrue($mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Too many')->setTextBody('a')->send());

        self::assertCount(MailSpool::MAX_PENDING, $this->capturedFiles());
        self::assertSame([MailSpool::EVENT_DROPPED => 1], $spool->getCounts());
        self::assertSame('pending_limit', $this->events()[0]['reason']);
    }

    public function testCapturedFilesArePrivateAndNoTempFileIsLeft(): void
    {
        $this->registerCapture();

        $mailer = new SymfonyBridgeMailer(['transport' => new RecordingTransport()]);
        $mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Private')->setTextBody('a')->send();

        $files = $this->capturedFiles();
        self::assertCount(1, $files);
        self::assertSame(0600, fileperms($files[0]) & 0777);
        self::assertSame([], glob($this->spoolDir . '/.tmp-*'));
        self::assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}\.json$/', basename($files[0]));
    }

    public function testTheSendingEmailLogLineIsKeptOutOfTheLogs(): void
    {
        $this->registerCapture();

        $mailer = new SymfonyBridgeMailer(['transport' => new RecordingTransport()]);
        $mailer->compose()->setFrom('site@example.test')->setTo('secret-person@example.test')->setSubject('Secret subject')->setTextBody('a')->send();
        Yii::info('An unrelated line', 'app');
        Yii::getLogger()->flush(true);

        $categories = array_map(static fn(array $message): string => $message[2], $this->logTarget->collected);
        self::assertContains('app', $categories);
        self::assertNotContains(SandboxMailCapture::SEND_LOG_CATEGORY, $categories);
        self::assertStringNotContainsString('secret-person', serialize($this->logTarget->collected));
        self::assertStringNotContainsString('Secret subject', serialize($this->logTarget->collected));
    }

    public function testStatusDescribesTheCapture(): void
    {
        self::assertSame([
            'supported' => true,
            'sandbox' => false,
            'enabled' => true,
            'active' => false,
            'spoolWritable' => false,
        ], SandboxMailCapture::status());

        putenv(MailSpool::ENV_DIR . '=' . $this->spoolDir);
        $this->registerCapture(MailSpool::fromEnv());

        self::assertSame([
            'supported' => true,
            'sandbox' => true,
            'enabled' => true,
            'active' => true,
            'spoolWritable' => true,
        ], SandboxMailCapture::status());
    }

    private function registerCapture(?MailSpool $spool = null): MailSpool
    {
        putenv('LEDGE_SANDBOX=true');
        $spool ??= new MailSpool($this->spoolDir);

        self::assertTrue(SandboxMailCapture::register($this->settings([]), $spool));

        return $spool;
    }

    /**
     * Built without the stand-in app: validation translates its messages
     * through the real one.
     *
     * @param array<string, mixed> $config
     */
    private function settings(array $config): Settings
    {
        $app = Craft::$app;
        Craft::$app = $this->previousApp;

        try {
            return Settings::fromConfig($config);
        } finally {
            Craft::$app = $app;
        }
    }

    /**
     * @return string[]
     */
    private function capturedFiles(): array
    {
        return glob($this->spoolDir . '/*.json') ?: [];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function capturedRecords(): array
    {
        return array_map(
            static fn(string $file): array => json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR),
            $this->capturedFiles(),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function events(): array
    {
        $path = $this->spoolDir . '/' . MailSpool::EVENTS_FILE;
        if (!is_file($path)) {
            return [];
        }

        return array_map(
            static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(explode("\n", (string)file_get_contents($path)))),
        );
    }
}

final class RecordingTransport implements TransportInterface
{
    /** @var RawMessage[] */
    public array $sent = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $this->sent[] = $message;

        return null;
    }

    public function __toString(): string
    {
        return 'recording://';
    }
}

final class RecordingLogTarget extends Target
{
    /** @var array<int, array<int, mixed>> */
    public array $collected = [];

    public function collect($messages, $final): void
    {
        $this->collected = array_merge($this->collected, static::filterMessages($messages, $this->getLevels(), $this->categories, $this->except));
    }

    public function export(): void
    {
    }
}

final class FailingSpool extends MailSpool
{
    public function write(string $id, string $json): void
    {
        throw new RuntimeException('Disk full.');
    }
}

final class OtherMailer extends BaseMailer
{
    public int $sentCount = 0;

    protected function sendMessage($message): bool
    {
        $this->sentCount++;

        return true;
    }
}

final class OtherMessage extends \yii\mail\BaseMessage
{
    public function getCharset(): string
    {
        return 'utf-8';
    }

    public function setCharset($charset): self
    {
        return $this;
    }

    public function getFrom(): string
    {
        return 'site@example.test';
    }

    public function setFrom($from): self
    {
        return $this;
    }

    public function getTo(): string
    {
        return 'a@example.test';
    }

    public function setTo($to): self
    {
        return $this;
    }

    public function getReplyTo(): ?string
    {
        return null;
    }

    public function setReplyTo($replyTo): self
    {
        return $this;
    }

    public function getCc(): ?string
    {
        return null;
    }

    public function setCc($cc): self
    {
        return $this;
    }

    public function getBcc(): ?string
    {
        return null;
    }

    public function setBcc($bcc): self
    {
        return $this;
    }

    public function getSubject(): string
    {
        return 'Other';
    }

    public function setSubject($subject): self
    {
        return $this;
    }

    public function setTextBody($text): self
    {
        return $this;
    }

    public function setHtmlBody($html): self
    {
        return $this;
    }

    public function attach($fileName, array $options = []): self
    {
        return $this;
    }

    public function attachContent($content, array $options = []): self
    {
        return $this;
    }

    public function embed($fileName, array $options = []): string
    {
        return '';
    }

    public function embedContent($content, array $options = []): string
    {
        return '';
    }

    public function toString(): string
    {
        return '';
    }
}
