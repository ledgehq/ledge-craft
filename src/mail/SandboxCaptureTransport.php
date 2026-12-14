<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use Craft;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Throwable;

/**
 * The transport a sandbox's mailers send through while email capture is on.
 * Each message becomes one JSON file in the spool and nothing leaves the
 * machine. It never throws: a message that can't be captured is counted and
 * discarded, and the mailer reports a successful send, so a failed capture
 * is a lost capture, never a real send and never an error page on the
 * site's form.
 */
class SandboxCaptureTransport extends AbstractTransport
{
    public function __construct(
        private MailSpool $spool,
    ) {
        parent::__construct();
    }

    public function getSpool(): MailSpool
    {
        return $this->spool;
    }

    public function __toString(): string
    {
        return 'ledge+sandbox-capture://default';
    }

    protected function doSend(SentMessage $message): void
    {
        try {
            if (!$this->spool->isWritable()) {
                $this->spool->recordEvent(MailSpool::EVENT_DROPPED, ['reason' => 'spool_unavailable']);
                Craft::warning('Ledge discarded a sandbox email: ' . MailSpool::ENV_DIR . ' is missing or not writable.', __METHOD__);
                return;
            }

            if ($this->spool->pendingCount() >= MailSpool::MAX_PENDING) {
                $this->spool->recordEvent(MailSpool::EVENT_DROPPED, ['reason' => 'pending_limit']);
                Craft::warning('Ledge discarded a sandbox email: ' . MailSpool::MAX_PENDING . ' captured emails are already waiting to upload.', __METHOD__);
                return;
            }

            $capturedAt = microtime(true);
            $id = Ulid::generate($capturedAt);
            $record = CaptureRecord::build(
                $message->getOriginalMessage(),
                $message->getEnvelope(),
                $id,
                $capturedAt,
                self::context(),
                self::messageId($message),
            );

            $this->spool->write($id, CaptureRecord::encode($record));
        } catch (Throwable $e) {
            $this->spool->recordEvent(MailSpool::EVENT_WRITE_FAILED);
            Craft::warning('Ledge could not capture a sandbox email (' . get_class($e) . ').', __METHOD__);
        }
    }

    private static function messageId(SentMessage $message): ?string
    {
        try {
            return $message->getMessageId();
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
