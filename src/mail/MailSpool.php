<?php

declare(strict_types=1);

namespace ledgehq\craftledge\mail;

use craft\helpers\App;
use RuntimeException;
use Throwable;

/**
 * The directory the Ledge runner gives the sandbox for captured email
 * (`LEDGE_SANDBOX_MAIL_DIR`). Each captured message is one `<ulid>.json`
 * file, written atomically; the runner uploads and deletes them. Messages
 * that are not kept are appended as one JSON line each to `.events`
 * (`dropped`, `write_failed`, `uncaptured`), so the runner can report them.
 * Nothing here ever names an address or a subject.
 */
class MailSpool
{
    public const ENV_DIR = 'LEDGE_SANDBOX_MAIL_DIR';

    /** Files waiting to be uploaded; past this, new mail is dropped. */
    public const MAX_PENDING = 20;

    public const EVENTS_FILE = '.events';

    public const EVENT_DROPPED = 'dropped';
    public const EVENT_WRITE_FAILED = 'write_failed';
    public const EVENT_UNCAPTURED = 'uncaptured';

    /** @var array<string, int> */
    private array $counts = [];

    public function __construct(
        private ?string $dir,
    ) {
        $this->dir = is_string($dir) && trim($dir) !== '' ? rtrim($dir, '/') : null;
    }

    public static function fromEnv(): self
    {
        $dir = App::env(self::ENV_DIR);

        return new self(is_string($dir) ? $dir : null);
    }

    public function getDir(): ?string
    {
        return $this->dir;
    }

    public function isWritable(): bool
    {
        return $this->dir !== null && is_dir($this->dir) && is_writable($this->dir);
    }

    public function pendingCount(): int
    {
        if ($this->dir === null) {
            return 0;
        }

        $files = glob($this->dir . '/*.json');

        return is_array($files) ? count($files) : 0;
    }

    /**
     * Writes one captured message as `<id>.json` through a temp file and a
     * rename, so the runner never reads a half-written file.
     *
     * @throws RuntimeException when the file cannot be written
     */
    public function write(string $id, string $json): void
    {
        if (!$this->isWritable() || !Ulid::isValid($id)) {
            throw new RuntimeException('The capture directory is not writable.');
        }

        $temp = "{$this->dir}/.tmp-{$id}";
        $handle = @fopen($temp, 'x');

        if ($handle === false) {
            throw new RuntimeException('Could not create a temp file in the capture directory.');
        }

        try {
            @chmod($temp, 0600);
            $written = fwrite($handle, $json);
            $closed = fclose($handle);

            if ($written !== strlen($json) || !$closed || !@rename($temp, "{$this->dir}/{$id}.json")) {
                throw new RuntimeException('Could not write the captured message.');
            }
        } catch (Throwable $e) {
            @unlink($temp);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('Could not write the captured message.', 0, $e);
        }
    }

    /**
     * Counts a message that was not kept. Best effort: it never throws, and
     * when the spool is unusable the count lives only in this process.
     *
     * @param array<string, scalar|null> $detail
     */
    public function recordEvent(string $event, array $detail = []): void
    {
        $this->counts[$event] = ($this->counts[$event] ?? 0) + 1;

        if (!$this->isWritable()) {
            return;
        }

        try {
            $line = json_encode(
                ['event' => $event] + $detail + ['at' => gmdate('Y-m-d\TH:i:s\Z')],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
            );

            if (!is_string($line)) {
                return;
            }

            $path = "{$this->dir}/" . self::EVENTS_FILE;
            $existed = file_exists($path);
            @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);

            if (!$existed) {
                @chmod($path, 0600);
            }
        } catch (Throwable) {
        }
    }

    /**
     * Events counted by this process, by event name.
     *
     * @return array<string, int>
     */
    public function getCounts(): array
    {
        return $this->counts;
    }
}
