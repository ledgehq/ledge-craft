<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use Closure;
use Craft;
use craft\mail\Mailer as CraftMailer;
use ledgehq\craftledge\Ledge;
use ledgehq\craftledge\models\Settings;
use Symfony\Component\Mime\Email;
use Throwable;
use WeakMap;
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

    /** @var WeakMap<SymfonyBridgeMailer, Closure>|null guards waiting to cancel a send whose swap failed */
    private static ?WeakMap $guards = null;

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
     * If the swap fails, a guard prepended to the mailer's own `beforeSend`
     * handlers cancels this send before any of them runs: Craft ignores
     * `isValid` on this event, and an instance handler that sets `handled`
     * would otherwise keep the class-level handlers below from cancelling it.
     */
    public static function beforePrep(Event $event): void
    {
        self::keepSendLinesOutOfLogs();

        $mailer = $event->sender;
        $message = $event instanceof MailEvent ? $event->message : null;

        if (!$mailer instanceof SymfonyBridgeMailer) {
            return;
        }

        self::expect($message);

        if (self::swapTransport($mailer)) {
            self::removeGuard($mailer);
            return;
        }

        self::countCancelled();
        self::cancelOnSend($mailer, $message);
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

        if (!self::swapTransport($mailer)) {
            self::cancel($event);
        }
    }

    /**
     * Runs after the `beforeSend` handlers registered before Ledge, undoing
     * any transport change they made.
     */
    public static function reassertBeforeSend(MailEvent $event): void
    {
        if (!$event->sender instanceof SymfonyBridgeMailer) {
            return;
        }

        self::expect($event->message);

        if (!self::swapTransport($event->sender)) {
            self::cancel($event);
        }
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
     * Returns false when the swap failed, so the send can be cancelled
     * rather than go out through the site's own transport.
     */
    private static function swapTransport(SymfonyBridgeMailer $mailer): bool
    {
        if (self::$transport === null) {
            return true;
        }

        try {
            $mailer->useFileTransport = false;
            $mailer->setTransport(self::$transport);

            return true;
        } catch (Throwable $e) {
            Craft::warning('Ledge could not capture a sandbox email (' . get_class($e) . '); the email was not sent.', __METHOD__);

            return false;
        }
    }

    /**
     * Hands the message's Symfony email to the transport before a signer or
     * encrypter can replace it. Best effort: without it, signed and
     * encrypted mail is captured as headers and recipients only.
     */
    private static function expect(mixed $message): void
    {
        if (self::$transport === null || !is_object($message) || !method_exists($message, 'getSymfonyEmail')) {
            return;
        }

        try {
            $email = $message->getSymfonyEmail();
            if ($email instanceof Email) {
                self::$transport->expect($email);
            }
        } catch (Throwable) {
        }
    }

    private static function cancel(MailEvent $event): void
    {
        $event->isValid = false;
        $event->handled = true;
        self::countCancelled();
    }

    /**
     * The guard runs once, on the mailer's next `beforeSend`, and cancels it
     * if it is this message's.
     */
    private static function cancelOnSend(SymfonyBridgeMailer $mailer, mixed $message): void
    {
        try {
            self::removeGuard($mailer);

            $guard = static function(MailEvent $event) use ($message): void {
                if ($event->sender instanceof SymfonyBridgeMailer) {
                    self::removeGuard($event->sender);
                }

                if ($event->message === $message) {
                    $event->isValid = false;
                    $event->handled = true;
                }
            };

            $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $guard, null, false);
            self::$guards ??= new WeakMap();
            self::$guards[$mailer] = $guard;
        } catch (Throwable) {
        }
    }

    private static function removeGuard(SymfonyBridgeMailer $mailer): void
    {
        if (self::$guards === null || !isset(self::$guards[$mailer])) {
            return;
        }

        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, self::$guards[$mailer]);
        unset(self::$guards[$mailer]);
    }

    /**
     * Counts a send cancelled because the transport couldn't be swapped.
     * Each cancellation stops the handlers after it, so a send is counted
     * once.
     */
    private static function countCancelled(): void
    {
        self::$transport?->getSpool()->recordEvent(MailSpool::EVENT_WRITE_FAILED, ['reason' => 'swap_failed']);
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
        self::$guards = null;
    }
}
