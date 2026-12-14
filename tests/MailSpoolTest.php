<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\mail\MailSpool;
use ledgehq\craftledge\mail\Ulid;
use PHPUnit\Framework\TestCase;

final class MailSpoolTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ledge-spool-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        @rmdir($this->dir);
    }

    public function testStoreKeepsAtMostThePendingLimit(): void
    {
        $spool = new MailSpool($this->dir);
        $kept = 0;

        for ($i = 0; $i < MailSpool::MAX_PENDING + 3; $i++) {
            $kept += $spool->store(Ulid::generate(), '{}') ? 1 : 0;
        }

        self::assertSame(MailSpool::MAX_PENDING, $kept);
        self::assertCount(MailSpool::MAX_PENDING, glob($this->dir . '/*.json') ?: []);
    }

    public function testParallelWritersCannotOvershootThePendingLimit(): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open is not available.');
        }

        $script = $this->dir . '/.writer.php';
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($script, <<<PHP
            <?php
            require {$autoload};
            \$spool = new ledgehq\\craftledge\\mail\\MailSpool(\$argv[1]);
            while (microtime(true) < (float)\$argv[2]) {
                usleep(200);
            }
            \$kept = 0;
            for (\$i = 0; \$i < 8; \$i++) {
                \$kept += \$spool->store(ledgehq\\craftledge\\mail\\Ulid::generate(), str_repeat('x', 20000)) ? 1 : 0;
            }
            echo \$kept;
            PHP);

        $start = sprintf('%.6F', microtime(true) + 0.5);
        $processes = [];

        for ($i = 0; $i < 6; $i++) {
            $process = proc_open([PHP_BINARY, $script, $this->dir, $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $kept = 0;
        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), (string)$errors);
            $kept += (int)$output;
        }

        self::assertSame(MailSpool::MAX_PENDING, $kept);
        self::assertCount(MailSpool::MAX_PENDING, glob($this->dir . '/*.json') ?: []);
    }

    public function testTheLockFileIsPrivate(): void
    {
        (new MailSpool($this->dir))->store(Ulid::generate(), '{}');

        self::assertSame(0600, fileperms($this->dir . '/' . MailSpool::LOCK_FILE) & 0777);
    }
}
