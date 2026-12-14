<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use Craft;
use craft\mail\Mailer as CraftMailer;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\models\Settings;
use Symfony\Component\Mime\Email;
use Throwable;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\symfonymailer\Mailer as SymfonyBridgeMailer;

/**
 * Catches the email a Ledge sandbox sends. With `sandboxEmailCapture` on
 * (the default) and `LEDGE_SANDBOX` set, every Craft and Yii mailer built on
 * the Symfony bridge, the app mailer and any fresh one alike, has its
 * transport swapped for SandboxCaptureTransport just before it sends, so the
 * message lands in the runner's spool and Ledge shows it on the run page.
 * Outside a sandbox, or with the setting off, nothing is registered and mail
 * behaves as the site configures it.
 */
final class SandboxMailCapture
{
    /** The category of Yii's "Sending email" log line, which names the subject and recipients. */
    public const SEND_LOG_CATEGORY = 'yii\mail\BaseMailer::send';

    private static ?SandboxCaptureTransport $transport = null;

    /**
     * Registers the capture handlers when this process runs in a sandbox and
     * the setting is on. They are registered whether or not the runner gave
     * a spool directory: without one, mail is discarded and counted, never
     * sent. Returns whether capture is active.
     */
    public static function register(Settings $settings, ?MailSpool $spool = null): bool
    {
        if (self::$transport !== null) {
            return true;
        }

        if (!Ledge::isSandbox() || !$settings->isSandboxEmailCaptureEnabled()) {
            return false;
        }

        $spool ??= MailSpool::fromEnv();
        self::$transport = new SandboxCaptureTransport($spool);

        Event::on(CraftMailer::class, CraftMailer::EVENT_BEFORE_PREP, [self::class, 'beforePrep'], null, false);
        Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, [self::class, 'beforeSend'], null, false);
        Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, [self::class, 'reassertBeforeSend']);

        self::keepSendLinesOutOfLogs();

        if (!$spool->isWritable()) {
            Craft::warning('Ledge sandbox email capture is on but ' . MailSpool::ENV_DIR . ' is missing or not writable, so sandbox email will be discarded.', __METHOD__);
        }

        return true;
    }

    public static function isActive(): bool
    {
        return self::$transport !== null;
    }

    public static function getTransport(): ?SandboxCaptureTransport
    {
        return self::$transport;
    }

    /**
     * What the Ledge runner's probe reads from the booted sandbox.
     *
     * @return array{supported: bool, sandbox: bool, enabled: bool, active: bool, spoolWritable: bool}
     */
    public static function status(): array
    {
        $spool = self::$transport !== null ? self::$transport->getSpool() : MailSpool::fromEnv();

        return [
            'supported' => true,
            'sandbox' => Ledge::isSandbox(),
            'enabled' => Ledge::currentSettings()->isSandboxEmailCaptureEnabled(),
            'active' => self::isActive(),
            'spoolWritable' => $spool->isWritable(),
        ];
    }

    /**
     * Runs from `craft\mail\Mailer::send()` before Yii's `beforeSend`, so the
     * swap has happened before any `beforeSend` handler can stop the event.
     *
     * @throws SandboxCaptureException when the transport can't be swapped
     */
    public static function beforePrep(Event $event): void
    {
        self::keepSendLinesOutOfLogs();

        $mailer = $event->sender;

        if (!$mailer instanceof SymfonyBridgeMailer) {
            return;
        }

        self::expect($event instanceof MailEvent ? $event->message : null);
        self::swapTransport($mailer);
    }

    /**
     * Swaps the transport for mailers that aren't Craft's; a mailer that
     * isn't on the Symfony bridge can't be captured and is counted.
     */
    public static function beforeSend(MailEvent $event): void
    {
        $mailer = $event->sender;

        if (!$mailer instanceof SymfonyBridgeMailer) {
            if ($mailer instanceof BaseMailer && self::$transport !== null) {
                self::$transport->getSpool()->recordEvent(MailSpool::EVENT_UNCAPTURED, ['mailer' => get_class($mailer)]);
                Craft::warning('Ledge could not capture a sandbox email sent by ' . get_class($mailer) . '.', __METHOD__);
            }
            return;
        }

        self::keepSendLinesOutOfLogs();
        self::expect($event->message);
        self::swapTransport($mailer);
    }

    /**
     * Runs after the `beforeSend` handlers registered before Ledge, undoing
     * any transport change they made. Only here, once those handlers have
     * run, is a missing Message-ID assigned, so a site handler that sets its
     * own (Symfony allows one) still can.
     */
    public static function reassertBeforeSend(MailEvent $event): void
    {
        if (!$event->sender instanceof SymfonyBridgeMailer) {
            return;
        }

        self::expect($event->message, true);
        self::swapTransport($event->sender);
    }

    /**
     * Moves the re-assertion back to the end of the class-level `beforeSend`
     * handlers, behind any that plugins loading after Ledge registered.
     * Called once every plugin has initialised.
     */
    public static function reassertLast(): void
    {
        if (self::$transport === null) {
            return;
        }

        Event::off(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, [self::class, 'reassertBeforeSend']);
        Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, [self::class, 'reassertBeforeSend']);
        self::keepSendLinesOutOfLogs();
    }

    /**
     * Fails closed: when the transport can't be swapped, the failure is
     * counted and an exception aborts the send, so it can't go out through
     * the site's own transport whatever other handlers do. Craft catches
     * only transport exceptions around a send, so this surfaces as an error.
     *
     * @throws SandboxCaptureException
     */
    private static function swapTransport(SymfonyBridgeMailer $mailer): void
    {
        if (self::$transport === null) {
            return;
        }

        try {
            $mailer->useFileTransport = false;
            $mailer->setTransport(self::$transport);
        } catch (Throwable $e) {
            self::$transport->getSpool()->recordEvent(MailSpool::EVENT_WRITE_FAILED, ['reason' => 'swap_failed']);
            Craft::warning('Ledge could not capture a sandbox email (' . get_class($e) . '); the send was aborted.', __METHOD__);

            throw new SandboxCaptureException('Ledge could not put its sandbox email capture in place, so the email was not sent.', 0, $e);
        }
    }

    /**
     * Hands the message's Symfony email to the transport before a signer or
     * encrypter can replace it. Best effort: without it, signed and
     * encrypted mail is captured as headers and recipients only.
     */
    private static function expect(mixed $message, bool $assignMessageId = false): void
    {
        if (self::$transport === null || !is_object($message) || !method_exists($message, 'getSymfonyEmail')) {
            return;
        }

        try {
            $email = $message->getSymfonyEmail();
            if ($email instanceof Email) {
                self::$transport->expect($email, $assignMessageId);
            }
        } catch (Throwable) {
        }
    }

    private static function keepSendLinesOutOfLogs(): void
    {
        try {
            foreach (Craft::$app->getLog()->targets as $target) {
                if (!in_array(self::SEND_LOG_CATEGORY, $target->except, true)) {
                    $target->except[] = self::SEND_LOG_CATEGORY;
                }
            }
        } catch (Throwable) {
        }
    }

    /**
     * @internal for tests
     */
    public static function reset(): void
    {
        Event::off(CraftMailer::class, CraftMailer::EVENT_BEFORE_PREP, [self::class, 'beforePrep']);
        Event::off(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, [self::class, 'beforeSend']);
        Event::off(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, [self::class, 'reassertBeforeSend']);
        self::$transport = null;
    }
}
