<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\security\FileScanner;
use ledgehq\craftledge\security\PathMap;
use ledgehq\craftledge\security\ScanBudget;
use ledgehq\craftledge\services\SecurityService;
use PHPUnit\Framework\TestCase;

final class SecurityFileScannerTest extends TestCase
{
    private string $root;

    private string $outside;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/ledge-security-' . bin2hex(random_bytes(4));
        $this->root = $base . '/site';
        $this->outside = $base . '/elsewhere';

        $this->write('web/index.php', '<?php require "../bootstrap.php";');
        $this->write('web/.htaccess', "RewriteEngine On\nAddHandler application/x-httpd-php .jpg\n");
        $this->write('web/uploads/cat.jpg', 'jpeg');
        $this->write('web/uploads/shell.php.jpg', '<?php eval($_POST[1]);');
        $this->write('web/uploads/.user.ini', "auto_prepend_file = /tmp/x.php\n");
        $this->write('web/cpresources/abc/app.js', 'js');
        $this->write('templates/_layout.twig', '{{ x }}');
        $this->write('templates/index.html', '<p>');
        $this->write('templates/img/logo.png', 'png');
        $this->write('templates/node_modules/pkg/x.js', 'js');
        $this->write('templates/.cache/x.twig', 'x');
        $this->write('config/general.php', '<?php return [];');
        $this->write('config/project/project.yaml', 'x: 1');
        $this->write('config/license.key', 'key');
        $this->write('modules/Module.php', '<?php');
        $this->write('modules/vendor/lib/x.php', '<?php');
        $this->write('craft', '#!/usr/bin/env php');

        @mkdir($this->outside, 0777, true);
        file_put_contents($this->outside . '/evil.php', '<?php');
        symlink($this->outside, $this->root . '/web/linked');
        symlink($this->outside . '/evil.php', $this->root . '/web/alias.php');
    }

    protected function tearDown(): void
    {
        $this->remove(dirname($this->root));
    }

    public function testRiskScanFindsPhpAndServerConfigWithoutFollowingSymlinkedFolders(): void
    {
        $scan = $this->scanner()->scanRisks($this->root . '/web', new PathMap($this->root));

        $this->assertSame(
            ['web/alias.php', 'web/index.php', 'web/uploads/shell.php.jpg'],
            array_column($scan['executableFiles'], 'path'),
        );

        $byPath = array_column($scan['executableFiles'], null, 'path');
        $this->assertNull($byPath['web/alias.php']['sha256'], 'symlinked files are listed but never read');
        $this->assertSame(hash('sha256', '<?php eval($_POST[1]);'), $byPath['web/uploads/shell.php.jpg']['sha256']);
        $this->assertIsInt($byPath['web/index.php']['size']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $byPath['web/index.php']['mtime']);

        $config = array_column($scan['serverConfigFiles'], null, 'path');
        $this->assertSame(['web/.htaccess', 'web/uploads/.user.ini'], array_keys($config));
        $this->assertSame(['AddHandler application/x-httpd-php .jpg'], $config['web/.htaccess']['directives']);
        $this->assertSame(['auto_prepend_file = /tmp/x.php'], $config['web/uploads/.user.ini']['directives']);

        $this->assertFalse($scan['truncated']);
        $this->assertFalse($scan['timedOut']);
        $this->assertSame(7, $scan['filesScanned']);
    }

    public function testEntryLimitTruncates(): void
    {
        $scan = (new FileScanner(new ScanBudget(60), 3))->scanRisks($this->root . '/web', new PathMap($this->root));

        $this->assertTrue($scan['truncated']);
        $this->assertFalse($scan['timedOut']);
    }

    public function testExpiredBudgetStopsTheWalk(): void
    {
        $now = 0.0;
        $budget = new ScanBudget(1, function() use (&$now): float {
            return $now;
        });
        $now = 5.0;

        $scan = (new FileScanner($budget, 100000))->scanRisks($this->root . '/web', new PathMap($this->root));

        $this->assertTrue($scan['truncated']);
        $this->assertTrue($scan['timedOut']);
        $this->assertSame([], $scan['executableFiles']);
    }

    public function testExecutableListIsCapped(): void
    {
        for ($i = 0; $i <= FileScanner::MAX_EXECUTABLE_FILES; $i++) {
            $this->write(sprintf('web/many/f%04d.php', $i), '');
        }

        $scan = $this->scanner()->scanRisks($this->root . '/web', new PathMap($this->root));

        $this->assertCount(FileScanner::MAX_EXECUTABLE_FILES, $scan['executableFiles']);
        $this->assertTrue($scan['truncated']);
    }

    public function testFilesOutsideEveryKnownFolderAreNeverReported(): void
    {
        $scan = $this->scanner()->scanRisks($this->outside, new PathMap($this->root));
        $this->assertSame([], $scan['executableFiles']);

        $scan = $this->scanner()->scanRisks($this->outside, new PathMap($this->root, ['volume:files' => $this->outside]));
        $this->assertSame(['[volume:files]/evil.php'], array_column($scan['executableFiles'], 'path'));
    }

    public function testCodeScanHashesOnlyCodeInTheRootsAndSkipsDependencies(): void
    {
        $scan = $this->scanner()->scanCode([
            ['kind' => 'templates', 'folder' => $this->root . '/templates'],
            ['kind' => 'config', 'folder' => $this->root . '/config'],
            ['kind' => 'modules', 'folder' => $this->root . '/modules'],
        ], new PathMap($this->root));

        $this->assertSame([
            'config/general.php',
            'modules/Module.php',
            'templates/_layout.twig',
            'templates/index.html',
        ], array_column($scan['files'], 'path'));
        $this->assertSame(
            ['path' => 'templates/_layout.twig', 'sha256' => hash('sha256', '{{ x }}'), 'symlink' => false, 'tooLarge' => false],
            $scan['files'][2],
        );
        $this->assertFalse($scan['truncated']);
    }

    public function testCodeRulesFollowTheRootKindNotTheFolderName(): void
    {
        $this->write('site/settings/general.php', '<?php return [];');
        $this->write('site/settings/project/project.yaml', 'x: 1');
        $this->write('site/settings/project/stray.php', '<?php');
        $this->write('site/settings/license.key', 'key');
        $this->write('site/settings/notes.twig', 'x');
        $this->write('site/views/page.twig', 'x');
        $this->write('site/views/config/x.php', '<?php');
        symlink($this->outside . '/evil.php', $this->root . '/site/views/linked.twig');

        $scan = $this->scanner()->scanCode([
            ['kind' => 'templates', 'folder' => $this->root . '/site/views'],
            ['kind' => 'config', 'folder' => $this->root . '/site/settings'],
        ], new PathMap($this->root));

        $this->assertSame([
            'site/settings/general.php',
            'site/views/config/x.php',
            'site/views/linked.twig',
            'site/views/page.twig',
        ], array_column($scan['files'], 'path'));

        $linked = array_column($scan['files'], null, 'path')['site/views/linked.twig'];
        $this->assertNull($linked['sha256']);
        $this->assertTrue($linked['symlink']);
        $this->assertFalse($linked['tooLarge']);
    }

    public function testSymlinkedAndOversizedFilesSayWhyTheyHaveNoHash(): void
    {
        $this->write('web/uploads/real.user.ini.txt', "auto_prepend_file = /tmp/x.php\n");
        symlink($this->root . '/web/uploads/real.user.ini.txt', $this->root . '/web/uploads/sub.user.ini');
        @mkdir($this->root . '/web/linkcfg');
        symlink($this->root . '/web/uploads/real.user.ini.txt', $this->root . '/web/linkcfg/.htaccess');

        $big = $this->root . '/web/uploads/big.php';
        $handle = fopen($big, 'wb');
        ftruncate($handle, FileScanner::MAX_HASH_BYTES + 1);
        fclose($handle);

        $scan = $this->scanner()->scanRisks($this->root . '/web', new PathMap($this->root));
        $executable = array_column($scan['executableFiles'], null, 'path');
        $config = array_column($scan['serverConfigFiles'], null, 'path');

        $this->assertSame(['sha256' => null, 'symlink' => false, 'tooLarge' => true], array_intersect_key($executable['web/uploads/big.php'], ['sha256' => 1, 'symlink' => 1, 'tooLarge' => 1]));
        $this->assertSame(FileScanner::MAX_HASH_BYTES + 1, $executable['web/uploads/big.php']['size']);
        $this->assertTrue($executable['web/alias.php']['symlink']);
        $this->assertFalse($executable['web/index.php']['symlink']);
        $this->assertFalse($executable['web/index.php']['tooLarge']);

        $this->assertSame(
            ['sha256' => null, 'symlink' => true, 'tooLarge' => false, 'directives' => []],
            array_intersect_key($config['web/linkcfg/.htaccess'], ['sha256' => 1, 'symlink' => 1, 'tooLarge' => 1, 'directives' => 1]),
        );
        $this->assertFalse($config['web/.htaccess']['symlink']);
    }

    public function testSymlinkedEntryPointIsReportedButNotRead(): void
    {
        $this->remove($this->root . '/web/index.php');
        symlink($this->outside . '/evil.php', $this->root . '/web/index.php');

        $entries = SecurityService::entryPoints($this->root, $this->root . '/web', new PathMap($this->root));
        $index = array_column($entries, null, 'path')['web/index.php'];

        $this->assertNull($index['sha256']);
        $this->assertTrue($index['symlink']);
    }

    public function testHugeFlatFolderStopsAtTheEntryLimit(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->write(sprintf('web/flat/f%03d.jpg', $i), '');
        }

        $scan = (new FileScanner(new ScanBudget(60), 25))->scanRisks($this->root . '/web/flat', new PathMap($this->root));

        $this->assertTrue($scan['truncated']);
        $this->assertLessThanOrEqual(25, $scan['filesScanned']);
    }

    public function testSymlinkedOrMissingStartFolderIsUnreadableNotClean(): void
    {
        symlink($this->root . '/web', dirname($this->root) . '/web-link');

        $linked = $this->scanner()->scanRisks(dirname($this->root) . '/web-link', new PathMap($this->root));
        $this->assertSame(1, $linked['unreadable']);
        $this->assertSame(0, $linked['filesScanned']);
        $this->assertSame([], $linked['executableFiles']);

        $missing = $this->scanner()->scanRisks($this->root . '/nope', new PathMap($this->root));
        $this->assertSame(1, $missing['unreadable']);
    }

    public function testLargeServerConfigFilesSayOnlyTheirStartWasRead(): void
    {
        $this->write('web/big/.htaccess', str_repeat("# padding line\n", 20000) . "AddHandler application/x-httpd-php .jpg\n");

        $scan = $this->scanner()->scanRisks($this->root . '/web', new PathMap($this->root));
        $config = array_column($scan['serverConfigFiles'], null, 'path');

        $this->assertTrue($config['web/big/.htaccess']['readLimited']);
        $this->assertFalse($config['web/big/.htaccess']['directivesTruncated']);
        $this->assertFalse($config['web/.htaccess']['directivesTruncated']);
        $this->assertSame([], $config['web/big/.htaccess']['directives']);
        $this->assertFalse($config['web/.htaccess']['readLimited']);
    }

    public function testVolumesPastTheCapAreReportedAsOverflow(): void
    {
        [$kept, $overflow] = SecurityService::limitVolumes(range(1, SecurityService::MAX_VOLUMES + 1));
        $this->assertCount(SecurityService::MAX_VOLUMES, $kept);
        $this->assertTrue($overflow);

        [$kept, $overflow] = SecurityService::limitVolumes(range(1, SecurityService::MAX_VOLUMES));
        $this->assertCount(SecurityService::MAX_VOLUMES, $kept);
        $this->assertFalse($overflow);
    }

    public function testCodeRootsAreAlwaysReportedWithWhetherTheyExist(): void
    {
        $entries = SecurityService::codeRootEntries([
            'templates' => $this->root . '/templates',
            'config' => $this->root . '/config',
            'modules' => $this->root . '/modules-gone',
            'other' => '/somewhere/else',
        ], (string)realpath($this->root));

        $this->assertSame(
            [
                ['kind' => 'templates', 'path' => 'templates', 'exists' => true],
                ['kind' => 'config', 'path' => 'config', 'exists' => true],
                ['kind' => 'modules', 'path' => 'modules-gone', 'exists' => false],
            ],
            array_map(static fn(array $entry): array => array_intersect_key($entry, ['kind' => 1, 'path' => 1, 'exists' => 1]), $entries),
        );
        $this->assertSame([false, false, false], array_column($entries, 'symlink'));
    }

    public function testSymlinkedCodeRootIsReportedNotFollowedOrDropped(): void
    {
        symlink($this->outside, $this->root . '/linked-modules');

        $entries = SecurityService::codeRootEntries(['modules' => $this->root . '/linked-modules'], (string)realpath($this->root));

        $this->assertCount(1, $entries);
        $this->assertSame('modules', $entries[0]['kind']);
        $this->assertSame('linked-modules', $entries[0]['path']);
        $this->assertTrue($entries[0]['exists']);
        $this->assertTrue($entries[0]['symlink']);
    }

    public function testArchivesAndDumpsAreListedWithoutBeingRead(): void
    {
        $this->write('web/backup.sql.gz', 'x');
        $this->write('web/uploads/site.zip', 'zip');
        $this->write('web/uploads/Old.BAK', 'bak');
        $this->write('web/dist/app.js.gz', 'gz');
        $this->write('web/uploads/Thumbs.db', 'x');
        symlink($this->outside . '/evil.php', $this->root . '/web/dump.sql');

        $scan = $this->scanner()->scanRisks($this->root . '/web', new PathMap($this->root));
        $archives = array_column($scan['archiveFiles'], null, 'path');

        $this->assertSame(['web/backup.sql.gz', 'web/dump.sql', 'web/uploads/Old.BAK', 'web/uploads/site.zip'], array_keys($archives));
        $this->assertSame(['path', 'size', 'mtime', 'type', 'symlink'], array_keys($archives['web/uploads/site.zip']));
        $this->assertSame('dump', $archives['web/backup.sql.gz']['type']);
        $this->assertSame('archive', $archives['web/uploads/site.zip']['type']);
        $this->assertSame(3, $archives['web/uploads/site.zip']['size']);
        $this->assertTrue($archives['web/dump.sql']['symlink']);
        $this->assertFalse($archives['web/uploads/Old.BAK']['symlink']);
        $this->assertSame('backup', $archives['web/uploads/Old.BAK']['type']);
        $this->assertFalse($scan['truncated']);
    }

    public function testArchiveListIsCapped(): void
    {
        for ($i = 0; $i <= FileScanner::MAX_ARCHIVE_FILES; $i++) {
            $this->write(sprintf('web/zips/f%04d.zip', $i), '');
        }

        $scan = $this->scanner()->scanRisks($this->root . '/web', new PathMap($this->root));

        $this->assertCount(FileScanner::MAX_ARCHIVE_FILES, $scan['archiveFiles']);
        $this->assertTrue($scan['truncated']);
    }

    public function testSectionStatusKeepsTheWorst(): void
    {
        $sections = array_fill_keys(SecurityService::SECTIONS, SecurityService::STATUS_OK);

        SecurityService::mark($sections, 'webroot', SecurityService::STATUS_PARTIAL);
        SecurityService::mark($sections, 'webroot', SecurityService::STATUS_OK);
        SecurityService::mark($sections, 'code', SecurityService::STATUS_FAILED);
        SecurityService::mark($sections, 'code', SecurityService::STATUS_PARTIAL);

        $this->assertSame('partial', $sections['webroot']);
        $this->assertSame('failed', $sections['code']);
        $this->assertSame('ok', $sections['published']);
        $this->assertSame(['php', 'deploy', 'admins', 'entryPoints', 'webroot', 'volumes', 'published', 'code'], array_keys($sections));
    }

    public function testPublishedBundleFilesAreMatchedToIdenticalVendorFiles(): void
    {
        $this->write('web/cpresources/f9dc1600/Bundles/BetaBundle.php', '<?php // beta');
        $this->write('web/cpresources/f9dc1600/Bundles/Changed.php', '<?php // tampered');
        $this->write('web/cpresources/loose.php', '<?php');
        $this->write('vendor/solspace/craft-freeform/packages/plugin/src/Bundles/BetaBundle.php', '<?php // beta');
        $this->write('vendor/solspace/craft-freeform/packages/plugin/src/Bundles/Changed.php', '<?php // original');
        $this->write('vendor/other/pkg/BetaBundle.php', '<?php // beta');

        $map = new PathMap($this->root);
        $scanner = $this->scanner();
        $risks = $scanner->scanRisks($this->root . '/web', $map);
        $match = $scanner->matchPublished($risks['executableFiles'], 'web/cpresources', $this->root . '/vendor', $map);

        $byPath = array_column($match['files'], null, 'path');
        $this->assertSame(
            'vendor/solspace/craft-freeform/packages/plugin/src/Bundles/BetaBundle.php',
            $byPath['web/cpresources/f9dc1600/Bundles/BetaBundle.php']['publishedFrom'],
        );
        $this->assertNull($byPath['web/cpresources/f9dc1600/Bundles/Changed.php']['publishedFrom']);
        $this->assertNull($byPath['web/cpresources/loose.php']['publishedFrom']);
        $this->assertArrayNotHasKey('publishedFrom', $byPath['web/index.php']);
        $this->assertTrue($match['walkedVendor']);
        $this->assertTrue($match['finished']);
        $this->assertFalse($match['truncated']);
    }

    public function testSymlinkedPackageFoldersAreFollowedOnceButDeeperLinksNever(): void
    {
        $package = dirname($this->root) . '/local-plugin';
        @mkdir($package . '/src/Bundles', 0777, true);
        file_put_contents($package . '/src/Bundles/LocalBundle.php', '<?php // local');
        @mkdir($package . '/deep', 0777, true);
        @mkdir($this->outside . '/Bundles', 0777, true);
        file_put_contents($this->outside . '/Bundles/DeepBundle.php', '<?php // deep');
        symlink($this->outside, $package . '/deep/linked');

        $this->write('web/cpresources/aa11/Bundles/LocalBundle.php', '<?php // local');
        $this->write('web/cpresources/aa11/Bundles/DeepBundle.php', '<?php // deep');
        @mkdir($this->root . '/vendor/acme', 0777, true);
        symlink($package, $this->root . '/vendor/acme/local-plugin');
        symlink($package, $this->root . '/vendor/acme/again');
        symlink($this->root . '/vendor', $this->root . '/vendor/acme/loop');

        $map = new PathMap($this->root);
        $risks = $this->scanner()->scanRisks($this->root . '/web', $map);
        $match = $this->scanner()->matchPublished($risks['executableFiles'], 'web/cpresources', $this->root . '/vendor', $map);
        $byPath = array_column($match['files'], null, 'path');

        $this->assertContains($byPath['web/cpresources/aa11/Bundles/LocalBundle.php']['publishedFrom'], [
            'vendor/acme/local-plugin/src/Bundles/LocalBundle.php',
            'vendor/acme/again/src/Bundles/LocalBundle.php',
        ]);
        $this->assertNull($byPath['web/cpresources/aa11/Bundles/DeepBundle.php']['publishedFrom']);
        $this->assertTrue($match['finished']);
    }

    public function testVendorIsNotWalkedWithoutPhpInTheResourcesFolder(): void
    {
        $map = new PathMap($this->root);
        $risks = $this->scanner()->scanRisks($this->root . '/web', $map);
        $match = $this->scanner()->matchPublished($risks['executableFiles'], 'web/cpresources', $this->root . '/vendor', $map);

        $this->assertFalse($match['walkedVendor']);
        $this->assertSame($risks['executableFiles'], $match['files']);
    }

    public function testPublishedMatchingStopsAtTheTimeLimit(): void
    {
        $this->write('web/cpresources/abc/Bundle.php', '<?php');
        $this->write('vendor/a/b/src/Bundle.php', '<?php');
        $map = new PathMap($this->root);
        $risks = $this->scanner()->scanRisks($this->root . '/web', $map);

        $now = 0.0;
        $budget = new ScanBudget(1, function() use (&$now): float {
            return $now;
        });
        $now = 5.0;

        $match = (new FileScanner($budget, 100000))->matchPublished($risks['executableFiles'], 'web/cpresources', $this->root . '/vendor', $map);
        $byPath = array_column($match['files'], null, 'path');

        $this->assertNull($byPath['web/cpresources/abc/Bundle.php']['publishedFrom']);
        $this->assertTrue($match['timedOut']);
        $this->assertTrue($match['truncated']);
        $this->assertFalse($match['finished']);
    }

    public function testEntryPointsAndVolumePlacement(): void
    {
        $map = new PathMap($this->root);
        $entries = SecurityService::entryPoints($this->root, $this->root . '/web', $map);

        $this->assertSame(['web/index.php', 'craft', 'web/.htaccess'], array_column($entries, 'path'));
        $this->assertSame(hash('sha256', '#!/usr/bin/env php'), $entries[1]['sha256']);

        $this->assertSame(
            ['path' => 'web/uploads', 'inWebroot' => true],
            SecurityService::volumePlacement('uploads', $this->root . '/web/uploads', $this->root . '/web', $this->root),
        );
        $this->assertSame(
            ['path' => 'storage/files', 'inWebroot' => false],
            SecurityService::volumePlacement('files', $this->root . '/storage/files/', $this->root . '/web', $this->root),
        );
        $this->assertSame(
            ['path' => '[volume:remote]', 'inWebroot' => false],
            SecurityService::volumePlacement('remote', '/mnt/remote', $this->root . '/web', $this->root),
        );
        $this->assertSame(
            ['path' => null, 'inWebroot' => false],
            SecurityService::volumePlacement('s3', null, $this->root . '/web', $this->root),
        );
    }

    public function testAdminRowsAreNormalised(): void
    {
        $this->assertSame([
            'id' => 7,
            'username' => 'admin',
            'email' => 'a@example.com',
            'dateCreated' => '2026-12-01T10:00:00+00:00',
            'lastLoginDate' => null,
            'suspended' => false,
            'locked' => true,
        ], SecurityService::admin([
            'id' => '7',
            'username' => 'admin',
            'email' => 'a@example.com',
            'dateCreated' => '2026-12-01 10:00:00',
            'lastLoginDate' => null,
            'suspended' => 0,
            'locked' => '1',
        ]));
    }

    private function scanner(): FileScanner
    {
        return new FileScanner(new ScanBudget(60), 100000);
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $this->remove($path . '/' . $name);
            }
        }

        rmdir($path);
    }
}
