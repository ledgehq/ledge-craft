<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use Craft;
use craft\helpers\App;
use craft\mail\Mailer as CraftMailer;
use craft\mail\transportadapters\Smtp;
use craft\models\MailSettings;
use ledgehq\craftledge\mail\MailSpool;
use ledgehq\craftledge\mail\SandboxCaptureException;
use ledgehq\craftledge\mail\SandboxCaptureTransport;
use ledgehq\craftledge\mail\SandboxMailCapture;
use ledgehq\craftledge\models\Settings;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Crypto\SMimeEncrypter;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Yii;
use yii\base\Event;
use yii\log\Dispatcher;
use yii\log\Logger;
use yii\log\Target;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\symfonymailer\DkimMessageSigner;
use yii\symfonymailer\Mailer as SymfonyBridgeMailer;
use yii\symfonymailer\SMimeMessageEncrypter;

/**
 * Runs against whichever Craft the branch installs: Craft 5 (yii2-symfonymailer
 * 4.x, private getTransport(), signer and encrypter as public properties) on
 * 5.x, Craft 4 (yii2-symfonymailer 2.x, withSigner()/withEncryptor()) on 4.x.
 */
final class SandboxMailCaptureTest extends TestCase
{
    private mixed $previousApp;
    private string $spoolDir;
    private RecordingLogTarget $logTarget;

    /** @var array<int, array{string, string, callable}> */
    private array $extraHandlers = [];

    /** @var array<string, string>|string|null */
    private static array|string|null $testToEmailAddress = null;

    protected function setUp(): void
    {
        $this->previousApp = Craft::$app;
        $this->spoolDir = sys_get_temp_dir() . '/ledge-mail-' . bin2hex(random_bytes(6));
        mkdir($this->spoolDir, 0700);
        self::$testToEmailAddress = null;

        $this->logTarget = new RecordingLogTarget();
        Yii::setLogger(new Logger());
        $dispatcher = new Dispatcher(['targets' => ['test' => $this->logTarget]]);

        $config = new class() {
            private object $general;

            public function __construct()
            {
                $this->general = new class() {
                    public bool $generateTransformsBeforePageLoad = false;

                    public function getTestToEmailAddress(): array|string|null
                    {
                        return SandboxMailCaptureTest::configuredTestToEmailAddress();
                    }
                };
            }

            public function getGeneral(): object
            {
                return $this->general;
            }
        };

        $request = new class() {
            public function getIsConsoleRequest(): bool
            {
                return true;
            }

            public function getIsSiteRequest(): bool
            {
                return false;
            }
        };

        $sites = new class() {
            public function getCurrentSite(): object
            {
                return new class() {
                    public int $id = 1;
                    public string $uid = 'site-uid';
                    public string $language = 'en-US';
                };
            }
        };

        $view = new class() {
            private string $templateMode = 'site';

            public function getTemplateMode(): string
            {
                return $this->templateMode;
            }

            public function setTemplateMode(string $templateMode): void
            {
                $this->templateMode = $templateMode;
            }
        };

        $plugins = new class() {
            public function getPluginHandleByClass(string $class): ?string
            {
                return null;
            }
        };

        Craft::$app = new class($config, $request, $dispatcher, $sites, $view, $plugins) {
            public string $language = 'en-US';

            public function __construct(
                private object $config,
                private object $request,
                private Dispatcher $log,
                private object $sites,
                private object $view,
                private object $plugins,
            ) {
            }

            public function getPlugins(): object
            {
                return $this->plugins;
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

            public function getSites(): object
            {
                return $this->sites;
            }

            public function getView(): object
            {
                return $this->view;
            }
        };
    }

    protected function tearDown(): void
    {
        foreach ($this->extraHandlers as [$class, $name, $handler]) {
            Event::off($class, $name, $handler);
        }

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
     * @return array<string, string>|string|null
     */
    public static function configuredTestToEmailAddress(): array|string|null
    {
        return self::$testToEmailAddress;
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

    public function testTheAppMailerAndAFreshMailerFromAppMailerConfigAreBothCaptured(): void
    {
        $this->registerCapture();

        $appTransport = new RecordingTransport();
        $appMailer = new CraftMailer(['transport' => $appTransport, 'from' => ['site@example.test' => 'Site']]);

        $freshMailer = Craft::createObject(App::mailerConfig(new MailSettings([
            'fromEmail' => 'site@example.test',
            'fromName' => 'Site',
            'transportType' => Smtp::class,
            'transportSettings' => ['host' => '127.0.0.1', 'port' => '9'],
        ])));
        self::assertInstanceOf(CraftMailer::class, $freshMailer);
        self::assertNotInstanceOf(SandboxCaptureTransport::class, $this->transportOf($freshMailer));

        self::assertTrue($appMailer->compose()->setTo('a@example.test')->setSubject('From the app mailer')->setTextBody('a')->send());
        self::assertTrue($freshMailer->compose()->setTo('b@example.test')->setSubject('From a fresh mailer')->setTextBody('b')->send());

        self::assertSame([], $appTransport->sent);
        self::assertInstanceOf(SandboxCaptureTransport::class, $this->transportOf($appMailer));
        self::assertInstanceOf(SandboxCaptureTransport::class, $this->transportOf($freshMailer), 'the SMTP transport from the mail settings is never used');

        $subjects = array_map(static fn(array $record): string => $record['subject'], $this->capturedRecords());
        sort($subjects);
        self::assertSame(['From a fresh mailer', 'From the app mailer'], $subjects);
    }

    public function testSendMultipleIsCaptured(): void
    {
        $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = new CraftMailer(['transport' => $site, 'from' => 'site@example.test']);

        $count = $mailer->sendMultiple([
            $mailer->compose()->setTo('a@example.test')->setSubject('First')->setTextBody('a'),
            $mailer->compose()->setTo('b@example.test')->setSubject('Second')->setTextBody('b'),
        ]);

        self::assertSame(2, $count);
        self::assertSame([], $site->sent);
        self::assertCount(2, $this->capturedFiles());
    }

    public function testTestToEmailAddressIsWhatTheCaptureShows(): void
    {
        $this->registerCapture();
        self::$testToEmailAddress = ['qa@example.test' => 'QA'];

        $mailer = new CraftMailer(['transport' => new RecordingTransport(), 'from' => 'site@example.test']);
        $mailer->compose()->setTo('customer@example.test')->setCc('copy@example.test')->setBcc('hidden@example.test')
            ->setSubject('Rewritten')->setTextBody('a')->send();

        $record = $this->capturedRecords()[0];
        self::assertSame([['address' => 'qa@example.test', 'name' => 'QA']], $record['to']);
        self::assertSame([], $record['cc']);
        self::assertSame([], $record['bcc']);
        self::assertSame(['qa@example.test'], $record['envelope']['recipients']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function captureOnAndOff(): array
    {
        return [
            'capture on' => [true],
            'capture off' => [false],
        ];
    }

    /**
     * @dataProvider captureOnAndOff
     */
    public function testSiteHandlersCanStillSetTheirOwnMessageId(bool $capture): void
    {
        putenv('LEDGE_SANDBOX=true');
        self::assertSame($capture, SandboxMailCapture::register($this->settings(['sandboxEmailCapture' => $capture]), new MailSpool($this->spoolDir)));

        $setId = static function(MailEvent $event): void {
            $subject = $event->message->getSubject();
            if (($subject === 'Prep' && $event->name === CraftMailer::EVENT_BEFORE_PREP) || ($subject === 'Send' && $event->name === BaseMailer::EVENT_BEFORE_SEND)) {
                $event->message->getSymfonyEmail()->getHeaders()->addIdHeader('Message-ID', strtolower($subject) . '-handler@example.test');
            }
        };
        $this->listen(CraftMailer::class, CraftMailer::EVENT_BEFORE_PREP, $setId);
        $this->listen(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $setId);
        SandboxMailCapture::reassertLast();

        $site = new RecordingTransport();
        $mailer = new CraftMailer(['transport' => $site]);

        foreach (['Prep', 'Send'] as $subject) {
            self::assertTrue($mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject($subject)->setTextBody('a')->send());
        }

        if ($capture) {
            $ids = array_column($this->capturedRecords(), 'message_id', 'subject');
            ksort($ids);
            self::assertSame(['Prep' => 'prep-handler@example.test', 'Send' => 'send-handler@example.test'], $ids);
            self::assertSame([], $site->sent);
        } else {
            self::assertCount(2, $site->sent);
            self::assertSame([], $this->capturedFiles());
        }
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

    /**
     * @return array<string, array{string}>
     */
    public static function instanceHandlerNames(): array
    {
        return [
            'named handler' => [BaseMailer::EVENT_BEFORE_SEND],
            'wildcard handler' => ['beforeS*'],
        ];
    }

    /**
     * @dataProvider instanceHandlerNames
     */
    public function testAFailedSwapAtPrepAbortsTheSendWhateverInstanceHandlersDo(string $handlerName): void
    {
        $spool = $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = new SwapFailingCraftMailer(['transport' => $site, 'from' => 'site@example.test']);
        $mailer->failSwap = true;
        $mailer->on($handlerName, static function(MailEvent $event): void {
            $event->handled = true;
        });

        try {
            $mailer->compose()->setTo('a@example.test')->setSubject('Not swapped')->setTextBody('a')->send();
            self::fail('the send must abort');
        } catch (SandboxCaptureException) {
        }

        self::assertSame([], $site->sent, 'never sent through the site transport');
        self::assertSame([], $this->capturedFiles());
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 1], $spool->getCounts());
        self::assertSame('swap_failed', $this->events()[0]['reason']);

        $mailer->failSwap = false;
        self::assertTrue($mailer->compose()->setTo('a@example.test')->setSubject('Swapped')->setTextBody('a')->send());
        self::assertSame([], $site->sent);
        self::assertCount(1, $this->capturedFiles());
    }

    public function testANestedSendFromAPrepHandlerCannotOutliveAFailedOuterSwap(): void
    {
        $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = new SwapFailingCraftMailer(['transport' => $site, 'from' => 'site@example.test']);
        $mailer->failSwap = true;
        $nestedAborted = 0;
        $mailer->on(CraftMailer::EVENT_BEFORE_PREP, static function(MailEvent $event) use ($mailer, &$nestedAborted): void {
            if ($event->message->getSubject() === 'Outer') {
                try {
                    $mailer->compose()->setTo('b@example.test')->setSubject('Nested')->setTextBody('b')->send();
                } catch (SandboxCaptureException) {
                    $nestedAborted++;
                }
            }
        });
        $mailer->on(BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event): void {
            $event->handled = true;
        });

        try {
            $mailer->compose()->setTo('a@example.test')->setSubject('Outer')->setTextBody('a')->send();
            self::fail('the send must abort');
        } catch (SandboxCaptureException) {
        }

        self::assertSame(1, $nestedAborted, 'the nested send aborts on its own');
        self::assertSame([], $site->sent, 'and the outer one still aborts, whatever a handler swallowed');
    }

    public function testAFailedSwapAtSendAbortsTheSend(): void
    {
        $spool = $this->registerCapture();
        $this->listen(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event): void {
            $event->isValid = true;
        });

        $site = new RecordingTransport();
        $mailer = new SwapFailingBridgeMailer(['transport' => $site]);
        $mailer->failSwap = true;

        try {
            $mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Not swapped')->setTextBody('a')->send();
            self::fail('the send must abort');
        } catch (SandboxCaptureException) {
        }

        self::assertSame([], $site->sent);
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 1], $spool->getCounts());
    }

    public function testAFailedSwapAbortsSendMultipleWithoutSendingAnything(): void
    {
        $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = new SwapFailingCraftMailer(['transport' => $site, 'from' => 'site@example.test']);
        $messages = [
            $mailer->compose()->setTo('a@example.test')->setSubject('First')->setTextBody('a'),
            $mailer->compose()->setTo('b@example.test')->setSubject('Second')->setTextBody('b'),
        ];
        $mailer->failSwap = true;

        try {
            $mailer->sendMultiple($messages);
            self::fail('the send must abort');
        } catch (SandboxCaptureException) {
        }

        self::assertSame([], $site->sent);
        self::assertSame([], $this->capturedFiles());
    }

    public function testTheReassertionUndoesAnEarlierHandlersTransportChange(): void
    {
        $site = new RecordingTransport();
        $this->listen(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event) use ($site): void {
            $event->sender->setTransport($site);
        });
        $this->registerCapture();

        $mailer = new CraftMailer(['transport' => $site, 'from' => 'site@example.test']);
        self::assertTrue($mailer->compose()->setTo('a@example.test')->setSubject('Swapped back')->setTextBody('a')->send());

        self::assertSame([], $site->sent);
        self::assertCount(1, $this->capturedFiles());
    }

    public function testReassertLastMovesTheReassertionBehindHandlersRegisteredAfterLedge(): void
    {
        $this->registerCapture();
        $site = new RecordingTransport();
        $this->listen(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event) use ($site): void {
            $event->sender->setTransport($site);
        });

        $mailer = new CraftMailer(['transport' => $site, 'from' => 'site@example.test']);
        $mailer->compose()->setTo('a@example.test')->setSubject('Before')->setTextBody('a')->send();
        self::assertCount(1, $site->sent, 'a handler registered after Ledge wins until reassertLast() runs');

        SandboxMailCapture::reassertLast();
        $mailer->compose()->setTo('a@example.test')->setSubject('After')->setTextBody('a')->send();

        self::assertCount(1, $site->sent);
        self::assertCount(1, $this->capturedFiles());
    }

    public function testDkimSignedMailKeepsItsBodyAndBcc(): void
    {
        $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = $this->withDkim(new CraftMailer(['transport' => $site, 'from' => 'site@example.test']));

        self::assertTrue($mailer->compose()->setTo('a@example.test')->setBcc('hidden@example.test')
            ->setSubject('Signed — café')->setTextBody('SIGNED-TEXT')->setHtmlBody('<p>SIGNED-HTML</p>')->send());
        self::assertTrue($mailer->compose()->setBcc('only-hidden@example.test')
            ->setSubject('Bcc only')->setTextBody('BCC-ONLY-TEXT')->send());

        self::assertSame([], $site->sent);
        $records = $this->recordsBySubject();

        $signed = $records['Signed — café'];
        self::assertNull($signed['body_unavailable']);
        self::assertSame('SIGNED-TEXT', $signed['text']);
        self::assertSame('<p>SIGNED-HTML</p>', $signed['html']);
        self::assertSame([['address' => 'hidden@example.test', 'name' => '']], $signed['bcc']);
        self::assertSame(['a@example.test', 'hidden@example.test'], $signed['envelope']['recipients']);

        $bccOnly = $records['Bcc only'];
        self::assertSame('BCC-ONLY-TEXT', $bccOnly['text']);
        self::assertSame(['only-hidden@example.test'], $bccOnly['envelope']['recipients']);
    }

    public function testEncryptedMailIsCapturedFromBeforeEncryption(): void
    {
        $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = $this->withEncryption(new CraftMailer(['transport' => $site, 'from' => 'site@example.test']));

        self::assertTrue($mailer->compose()->setTo('a@example.test')->setBcc('hidden@example.test')
            ->setSubject('Encrypted')->setTextBody('PLAIN-TEXT')->send());

        $record = $this->capturedRecords()[0];
        self::assertSame([], $site->sent);
        self::assertNull($record['body_unavailable']);
        self::assertSame('PLAIN-TEXT', $record['text']);
        self::assertSame([['address' => 'hidden@example.test', 'name' => '']], $record['bcc']);
    }

    public function testNestedSignedSendsEachKeepTheirOwnMessage(): void
    {
        $this->registerCapture();

        $mailer = $this->withDkim(new CraftMailer(['transport' => new RecordingTransport(), 'from' => 'site@example.test']));
        $kept = new \ArrayObject();
        $this->listen(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event) use ($mailer, $kept): void {
            $subject = $event->message->getSubject();

            if ($subject === 'Cancelled') {
                $event->isValid = false;
            } elseif ($subject === 'Outer') {
                $mailer->compose()->setTo('inner@example.test')->setSubject('Inner')->setTextBody('INNER-BODY')->send();
                $cancelled = $mailer->compose()->setTo('outer@example.test')->setSubject('Cancelled')->setTextBody('CANCELLED-BODY');
                $kept->append($cancelled);
                self::assertFalse($cancelled->send());
            }
        });
        SandboxMailCapture::reassertLast();

        self::assertTrue($mailer->compose()->setTo('outer@example.test')->setSubject('Outer')->setTextBody('OUTER-BODY')->send());

        $records = $this->recordsBySubject();
        self::assertSame(['Inner', 'Outer'], array_keys($records));
        self::assertSame('OUTER-BODY', $records['Outer']['text']);
        self::assertSame('INNER-BODY', $records['Inner']['text']);
    }

    public function testACancelledNestedMessageWithTheSameHeadersNeverLendsItsBodyOrBcc(): void
    {
        $this->registerCapture();

        $mailer = $this->withDkim(new CraftMailer(['transport' => new RecordingTransport(), 'from' => 'site@example.test']));
        $kept = new \ArrayObject();
        $this->listen(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event) use ($mailer, $kept): void {
            $text = $event->message->getSymfonyEmail()->getTextBody();

            if ($text === 'CANCELLED-BODY') {
                $event->isValid = false;
            } elseif ($text === 'OUTER-BODY') {
                $cancelled = $mailer->compose()->setTo('same@example.test')->setBcc('cancelled-hidden@example.test')
                    ->setSubject('Same subject')->setTextBody('CANCELLED-BODY');
                $kept->append($cancelled);
                self::assertFalse($cancelled->send());
            }
        });
        SandboxMailCapture::reassertLast();

        self::assertTrue($mailer->compose()->setTo('same@example.test')->setBcc('outer-hidden@example.test')
            ->setSubject('Same subject')->setTextBody('OUTER-BODY')->send());

        $records = $this->capturedRecords();
        self::assertCount(1, $records);
        self::assertSame('OUTER-BODY', $records[0]['text']);
        self::assertSame([['address' => 'outer-hidden@example.test', 'name' => '']], $records[0]['bcc']);
        self::assertStringNotContainsString('cancelled', json_encode($records[0]));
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
        self::assertInstanceOf(SandboxCaptureTransport::class, $this->transportOf($mailer));
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 2], $spool->getCounts());
        self::assertSame([], $this->capturedFiles());
    }

    public function testAFailureWhileBuildingTheRecordReturnsNormallyFromACraftMailer(): void
    {
        $spool = $this->registerCapture();

        $site = new RecordingTransport();
        $mailer = new CraftMailer(['transport' => $site, 'from' => 'site@example.test', 'messageClass' => ExplodingMessage::class]);

        self::assertTrue($mailer->compose()->setTo('a@example.test')->setSubject('Explodes')->setTextBody('a')->send());
        self::assertSame([], $site->sent);
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 1], $spool->getCounts());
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
        self::assertSame(0600, fileperms($this->spoolDir . '/' . MailSpool::LOCK_FILE) & 0777);
        self::assertSame([], glob($this->spoolDir . '/.tmp-*'));
        self::assertMatchesRegularExpression('/^[0-7][0-9A-HJKMNP-TV-Z]{25}\.json$/', basename($files[0]));
    }

    public function testAFileThatCannotBeMadePrivateIsNotWritten(): void
    {
        $spool = new UnchmoddableSpool($this->spoolDir);
        $this->registerCapture($spool);

        $mailer = new SymfonyBridgeMailer(['transport' => new RecordingTransport()]);
        self::assertTrue($mailer->compose()->setFrom('site@example.test')->setTo('a@example.test')->setSubject('Public')->setTextBody('a')->send());

        self::assertSame([], $this->capturedFiles());
        self::assertSame([], glob($this->spoolDir . '/.tmp-*'));
        self::assertSame([MailSpool::EVENT_WRITE_FAILED => 1], $spool->getCounts());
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

    private function listen(string $class, string $name, callable $handler): void
    {
        Event::on($class, $name, $handler);
        $this->extraHandlers[] = [$class, $name, $handler];
    }

    /**
     * The transport a mailer holds; `getTransport()` is private on the
     * Craft 5 bridge.
     */
    private function transportOf(SymfonyBridgeMailer $mailer): mixed
    {
        $property = new ReflectionProperty(SymfonyBridgeMailer::class, '_transport');
        $property->setAccessible(true);

        return $property->getValue($mailer);
    }

    /**
     * @template T of SymfonyBridgeMailer
     * @param T $mailer
     * @return T
     */
    private function withDkim(SymfonyBridgeMailer $mailer): SymfonyBridgeMailer
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            self::markTestSkipped('openssl could not create a key.');
        }

        $signer = new DkimSigner($pem, 'example.test', 'ledge');

        if (property_exists(SymfonyBridgeMailer::class, 'signer') && (new ReflectionProperty(SymfonyBridgeMailer::class, 'signer'))->isPublic()) {
            $mailer->signer = new DkimMessageSigner($signer);

            return $mailer;
        }

        return $mailer->withSigner($signer);
    }

    /**
     * @template T of SymfonyBridgeMailer
     * @param T $mailer
     * @return T
     */
    private function withEncryption(SymfonyBridgeMailer $mailer): SymfonyBridgeMailer
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = $key === false ? false : openssl_csr_new(['commonName' => 'ledge-test'], $key);
        $certificate = $csr === false ? false : openssl_csr_sign($csr, null, $key, 1);
        if ($certificate === false || !openssl_x509_export($certificate, $pem)) {
            self::markTestSkipped('openssl could not create a certificate.');
        }

        $path = $this->spoolDir . '/cert.pem';
        file_put_contents($path, $pem);
        $encrypter = new SMimeEncrypter($path);

        if (property_exists(SymfonyBridgeMailer::class, 'encrypter')) {
            $mailer->encrypter = new SMimeMessageEncrypter($encrypter);

            return $mailer;
        }

        return $mailer->withEncryptor($encrypter);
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
     * @return array<string, array<string, mixed>>
     */
    private function recordsBySubject(): array
    {
        $records = [];
        foreach ($this->capturedRecords() as $record) {
            $records[$record['subject']] = $record;
        }
        ksort($records);

        return $records;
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

final class UnchmoddableSpool extends MailSpool
{
    protected function makePrivate(string $path): bool
    {
        return false;
    }
}

final class SwapFailingCraftMailer extends CraftMailer
{
    public bool $failSwap = false;

    public function setTransport($transport): void
    {
        if ($this->failSwap) {
            throw new RuntimeException('No swapping.');
        }

        parent::setTransport($transport);
    }
}

final class SwapFailingBridgeMailer extends SymfonyBridgeMailer
{
    public bool $failSwap = false;

    public function setTransport($transport): void
    {
        if ($this->failSwap) {
            throw new RuntimeException('No swapping.');
        }

        parent::setTransport($transport);
    }
}

final class ExplodingEmail extends Email
{
    public function getHtmlBody(): mixed
    {
        throw new \LogicException('Body unavailable.');
    }
}

final class ExplodingMessage extends \craft\mail\Message
{
    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $email = new ExplodingEmail();
        $property = new ReflectionProperty(\yii\symfonymailer\Message::class, 'email');
        $property->setAccessible(true);
        $property->setValue($this, $email);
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
