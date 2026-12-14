<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use Craft;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Throwable;
use WeakReference;

/**
 * The transport a sandbox's mailers send through while email capture is on.
 * Each message becomes one JSON file in the spool and nothing leaves the
 * machine. `send()` never throws, Symfony's own message checks included: a
 * message that can't be captured is counted and discarded, and the mailer
 * reports a successful send, so a failed capture is a lost capture, never a
 * real send and never an error page on the site's form.
 *
 * Mailers sign and encrypt before calling the transport, which then gets a
 * new message without the Bcc header or a readable body. The mailer event
 * handlers hand over each `Email` before that happens (expect()); the final
 * check gives it a Message-ID if it has none, which the signed or encrypted
 * copy keeps.
 * The transport captures the copy from its `Email` only when exactly one
 * handed-over `Email` matches it; otherwise it keeps the copy's headers and
 * envelope only, so a body or Bcc is never taken from another message.
 */
class SandboxCaptureTransport implements TransportInterface
{
    /** Emails handed over and not yet sent; nested sends can stack them. */
    public const MAX_EXPECTED = 20;

    /** @var array<int, WeakReference<Email>> */
    private array $expected = [];

    public function __construct(
        private MailSpool $spool,
    ) {
    }

    public function getSpool(): MailSpool
    {
        return $this->spool;
    }

    public function __toString(): string
    {
        return 'ledge+sandbox-capture://default';
    }

    /**
     * Notes an `Email` that is about to be sent, so it can be captured as
     * it is now even if a signer or encrypter replaces it before it gets
     * here. Held weakly: a send that never arrives costs nothing. With
     * `$assignMessageId` (only from the final `beforeSend` check, after the
     * site's own handlers had their chance to set one), an `Email` without a
     * Message-ID gets one, so its signed or encrypted copy can be told apart
     * from other mail.
     */
    public function expect(Email $email, bool $assignMessageId = false): void
    {
        if ($assignMessageId) {
            try {
                $headers = $email->getHeaders();
                if (!$headers->has('Message-ID') && ($headers->has('From') || $headers->has('Sender'))) {
                    $headers->addIdHeader('Message-ID', $email->generateMessageId());
                }
            } catch (Throwable) {
            }
        }

        try {
            $this->prune();

            foreach ($this->expected as $reference) {
                if ($reference->get() === $email) {
                    return;
                }
            }

            $this->expected[] = WeakReference::create($email);

            if (count($this->expected) > self::MAX_EXPECTED) {
                array_shift($this->expected);
            }
        } catch (Throwable) {
        }
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $this->capture($message, $envelope);
        } catch (Throwable $e) {
            $this->spool->recordEvent(MailSpool::EVENT_WRITE_FAILED);
            Craft::warning('Ledge could not capture a sandbox email (' . get_class($e) . ').', __METHOD__);
        }

        return null;
    }

    private function capture(RawMessage $message, ?Envelope $envelope): void
    {
        $source = $this->claim($message) ?? $message;

        if (!$this->spool->isWritable()) {
            $this->spool->recordEvent(MailSpool::EVENT_DROPPED, ['reason' => 'spool_unavailable']);
            Craft::warning('Ledge discarded a sandbox email: ' . MailSpool::ENV_DIR . ' is missing or not writable.', __METHOD__);
            return;
        }

        if ($this->spool->pendingCount() >= MailSpool::MAX_PENDING) {
            $this->dropPastTheLimit();
            return;
        }

        $capturedAt = microtime(true);
        $id = Ulid::generate($capturedAt);
        $record = CaptureRecord::build(
            $source,
            $envelope ?? self::envelope($source),
            $id,
            $capturedAt,
            self::context(),
            self::messageId($source),
        );

        if (!$this->spool->store($id, CaptureRecord::encode($record))) {
            $this->dropPastTheLimit();
        }
    }

    private function dropPastTheLimit(): void
    {
        $this->spool->recordEvent(MailSpool::EVENT_DROPPED, ['reason' => 'pending_limit']);
        Craft::warning('Ledge discarded a sandbox email: ' . MailSpool::MAX_PENDING . ' captured emails are already waiting to upload.', __METHOD__);
    }

    /**
     * The expected `Email` this message was made from: the same object when
     * nothing replaced it; for a signed or encrypted copy that has a
     * Message-ID, the one expected `Email` with the same Message-ID,
     * addresses and subject. Null when the copy has no Message-ID, or none
     * or more than one match.
     */
    private function claim(RawMessage $message): ?Email
    {
        try {
            $this->prune();

            if ($message instanceof Email) {
                foreach ($this->expected as $i => $reference) {
                    if ($reference->get() === $message) {
                        array_splice($this->expected, $i, 1);
                        break;
                    }
                }

                return null;
            }

            if (!$message instanceof Message) {
                return null;
            }

            $headers = $message->getHeaders();
            $messageId = $headers->get('Message-ID');

            if ($messageId === null || trim($messageId->getBodyAsString()) === '') {
                return null;
            }

            $withBcc = $headers->has('Bcc');
            $fingerprint = self::fingerprint($headers, $withBcc);
            $matches = [];

            foreach ($this->expected as $i => $reference) {
                $email = $reference->get();
                if ($email !== null && self::fingerprint($email->getHeaders(), $withBcc) === $fingerprint) {
                    $matches[$i] = $email;
                }
            }

            if (count($matches) !== 1) {
                return null;
            }

            $i = array_key_first($matches);
            array_splice($this->expected, $i, 1);

            return $matches[$i];
        } catch (Throwable) {
            return null;
        }
    }

    private function prune(): void
    {
        $this->expected = array_values(array_filter(
            $this->expected,
            static fn(WeakReference $reference): bool => $reference->get() !== null,
        ));
    }

    private static function fingerprint(Headers $headers, bool $withBcc): string
    {
        $parts = [];
        $names = ['Message-ID', 'From', 'To', 'Cc', 'Reply-To', 'Subject'];

        if ($withBcc) {
            $names[] = 'Bcc';
        }

        foreach ($names as $name) {
            $header = $headers->get($name);
            $parts[] = $header === null ? '' : $header->getBodyAsString();
        }

        return implode("\n", $parts);
    }

    /**
     * Built without Symfony's validity check: a Bcc-only message is still
     * captured, and a message with no usable sender or recipients is
     * captured without an envelope.
     */
    private static function envelope(RawMessage $message): ?Envelope
    {
        try {
            $envelope = Envelope::create($message);
            $envelope->getSender();
            $envelope->getRecipients();

            return $envelope;
        } catch (Throwable) {
            return null;
        }
    }

    private static function messageId(RawMessage $message): ?string
    {
        if (!$message instanceof Message) {
            return null;
        }

        try {
            $header = $message->getHeaders()->get('Message-ID');
            if ($header !== null && method_exists($header, 'getId')) {
                return $header->getId();
            }

            return $message->generateMessageId();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{context: string, request_uri: string|null}
     */
    private static function context(): array
    {
        $console = ['context' => 'console', 'request_uri' => null];

        try {
            $request = Craft::$app->getRequest();
            if ($request->getIsConsoleRequest()) {
                return $console;
            }

            $path = parse_url((string)$request->getUrl(), PHP_URL_PATH);

            return ['context' => 'web', 'request_uri' => is_string($path) ? $path : null];
        } catch (Throwable) {
            return $console;
        }
    }
}
