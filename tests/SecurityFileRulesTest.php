<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\security\DeployCommit;
use ledgehq\craftledge\security\FileRules;
use ledgehq\craftledge\security\PathMap;
use PHPUnit\Framework\TestCase;

final class SecurityFileRulesTest extends TestCase
{
    public function testExecutableNames(): void
    {
        foreach (['index.php', 'SHELL.PHP', 'a.phtml', 'x.phar', 'old.php5', 'lib.inc', 'p.pht', 's.phps', 'x.php.jpg', 'X.Php.Png', '.php'] as $name) {
            $this->assertTrue(FileRules::isExecutable($name), $name);
        }

        foreach (['photo.jpg', 'readme', 'php', 'style.css', 'phpinfo.txt', 'a.phpx', 'archive.php-backup'] as $name) {
            $this->assertFalse(FileRules::isExecutable($name), $name);
        }
    }

    public function testArchiveDumpAndBackupNames(): void
    {
        foreach (['db.sql', 'SITE.SQL.GZ', 'x.sql.zip', 'x.sql.bz2', 'x.sql.xz', 'x.dump', 'x.mysql', 'x.pgsql', 'x.sqlite', 'x.sqlite3'] as $name) {
            $this->assertSame('dump', FileRules::archiveType($name), $name);
        }

        foreach (['old.bak', 'x.backup', 'index.php.old', 'general.php.orig', 'craft.db', 'Site.DB'] as $name) {
            $this->assertSame('backup', FileRules::archiveType($name), $name);
        }

        foreach (['site.zip', 'x.tar', 'x.tgz', 'Backup.TAR.GZ', 'x.gz', 'x.bz2', 'x.tar.bz2', 'x.xz', 'x.tar.xz', 'x.7z', 'x.rar', 'site-backup.gz', 'export.csv.gz'] as $name) {
            $this->assertSame('archive', FileRules::archiveType($name), $name);
        }

        foreach (['photo.jpg', 'sql', 'zipper.txt', 'x.gzip', 'notes.sql.txt', 'database', 'Thumbs.db', 'thumbs.db', '.DS_Store'] as $name) {
            $this->assertNull(FileRules::archiveType($name), $name);
        }
    }

    public function testPrecompressedStaticAssetsAreNeverArchives(): void
    {
        foreach (['app.js.gz', 'app.MJS.gz', 'site.css.br', 'site.css.bz2', 'x.map.xz', 'logo.svg.gz', 'index.html.gz', 'p.htm.br', 'data.json.gz', 'sitemap.xml.gz', 'robots.txt.gz', 'a.wasm.br', 'favicon.ico.gz', 'f.woff.gz', 'f.woff2.br', 'f.ttf.gz', 'f.eot.gz', 'f.otf.gz', 'app.js.br'] as $name) {
            $this->assertNull(FileRules::archiveType($name), $name);
        }
    }

    public function testServerConfigNames(): void
    {
        $this->assertTrue(FileRules::isServerConfig('.htaccess'));
        $this->assertTrue(FileRules::isServerConfig('.user.ini'));
        $this->assertTrue(FileRules::isServerConfig('Web.config'));
        $this->assertFalse(FileRules::isServerConfig('htaccess.txt'));
        $this->assertFalse(FileRules::isServerConfig('php.ini'));
    }

    public function testDirectivesKeepOnlyLinesThatChangeHowPhpRuns(): void
    {
        $content = implode("\n", [
            'RewriteEngine On',
            '# php_value auto_prepend_file /tmp/x.php',
            '; auto_prepend_file = /tmp/y.php',
            '   AddHandler application/x-httpd-php .jpg   ',
            'AddType application/x-httpd-php .png',
            'AddType image/webp .webp',
            '<FilesMatch "\.jpg$">',
            'SetHandler application/x-httpd-php',
            '</FilesMatch>',
            'auto_prepend_file = /var/www/evil.php',
            'php_flag engine on',
            'ForceType application/x-httpd-php',
            'Header set X-Frame-Options DENY',
        ]);

        $this->assertSame([
            'AddHandler application/x-httpd-php .jpg',
            'AddType application/x-httpd-php .png',
            'SetHandler application/x-httpd-php',
            'auto_prepend_file = /var/www/evil.php',
            'ForceType application/x-httpd-php',
            'php_flag engine on',
        ], FileRules::directives($content));
    }

    public function testApacheDirectivesOnlyCountAtTheStartOfALine(): void
    {
        $webConfig = implode("\n", [
            '<rule name="Craft" stopProcessing="true">',
            '  <action type="Rewrite" url="index.php?p={R:1}" appendQueryString="true" />',
            '</rule>',
            '<add name="X-Handler" value="SetHandler php" />',
        ]);
        $this->assertSame([], FileRules::directives($webConfig));

        $htaccess = implode("\n", [
            'Header set X-Note "AddHandler is fine here"',
            'Action application/x-httpd-php /cgi-bin/php',
            '  setHandler application/x-httpd-php',
            'php_value auto_prepend_file /tmp/a.php',
            '<IfModule mod_php.c> php_value auto_append_file /tmp/b.php </IfModule>',
            'Actionable nonsense',
        ]);
        $this->assertSame([
            'Action application/x-httpd-php /cgi-bin/php',
            'setHandler application/x-httpd-php',
            'php_value auto_prepend_file /tmp/a.php',
            '<IfModule mod_php.c> php_value auto_append_file /tmp/b.php </IfModule>',
        ], FileRules::directives($htaccess));
    }

    public function testDangerousDirectivesComeFirstAndTheCapIsReported(): void
    {
        $lines = array_fill(0, 25, 'php_value memory_limit 256M');
        $lines[] = 'php_value auto_prepend_file /tmp/evil.php';
        $lines[] = 'AddHandler application/x-httpd-php .jpg';

        [$directives, $truncated] = FileRules::scanDirectives(implode("\n", $lines));

        $this->assertCount(FileRules::MAX_DIRECTIVES, $directives);
        $this->assertSame('php_value auto_prepend_file /tmp/evil.php', $directives[0]);
        $this->assertSame('AddHandler application/x-httpd-php .jpg', $directives[1]);
        $this->assertSame('php_value memory_limit 256M', $directives[2]);
        $this->assertTrue($truncated);

        [$directives, $truncated] = FileRules::scanDirectives("php_flag engine on\nSetHandler application/x-httpd-php");
        $this->assertSame(['SetHandler application/x-httpd-php', 'php_flag engine on'], $directives);
        $this->assertFalse($truncated);
    }

    public function testDirectivesAreCappedCutAndValidUtf8(): void
    {
        $lines = array_fill(0, 30, 'php_value memory_limit 256M');
        $this->assertCount(FileRules::MAX_DIRECTIVES, FileRules::directives(implode("\r\n", $lines)));

        $long = 'php_value include_path ' . str_repeat('a', 500);
        $this->assertSame(FileRules::MAX_DIRECTIVE_LENGTH, mb_strlen(FileRules::directives($long)[0]));

        $invalid = FileRules::directives("php_value x \xff\xfe");
        $this->assertNotFalse(json_encode($invalid));
    }

    public function testCodeFiles(): void
    {
        $this->assertTrue(FileRules::isCodeFile('templates', '_layout.twig'));
        $this->assertTrue(FileRules::isCodeFile('templates', 'js/app.js'));
        $this->assertFalse(FileRules::isCodeFile('templates', 'images/logo.png'));
        $this->assertFalse(FileRules::isCodeFile('templates', 'README'));
        $this->assertFalse(FileRules::isCodeFile('templates', 'dir.d/README'));

        $this->assertTrue(FileRules::isCodeFile('config', 'general.php'));
        $this->assertTrue(FileRules::isCodeFile('config', 'redactor/x.php'));
        $this->assertFalse(FileRules::isCodeFile('config', 'redactor/Simple.json'));
        $this->assertFalse(FileRules::isCodeFile('config', 'license.key'));
        $this->assertFalse(FileRules::isCodeFile('config', 'project/project.yaml'));
        $this->assertFalse(FileRules::isCodeFile('config', 'project/x.php'));

        $this->assertTrue(FileRules::isCodeFile('modules', 'Module.php'));
        $this->assertTrue(FileRules::isCodeFile('modules', 'templates/x.twig'));
        $this->assertFalse(FileRules::isCodeFile('modules', 'assets/app.js'));
        $this->assertFalse(FileRules::isCodeFile('other', 'x.php'));
    }

    public function testCodeWalkSkipsDependenciesStorageDotFoldersAndProjectConfig(): void
    {
        $this->assertTrue(FileRules::skipsCodeDir('modules', 'vendor', 'vendor'));
        $this->assertTrue(FileRules::skipsCodeDir('templates', 'node_modules', 'node_modules'));
        $this->assertTrue(FileRules::skipsCodeDir('templates', 'x/.git', '.git'));
        $this->assertTrue(FileRules::skipsCodeDir('config', 'project', 'project'));
        $this->assertFalse(FileRules::skipsCodeDir('templates', 'project', 'project'));
        $this->assertFalse(FileRules::skipsCodeDir('modules', 'sub', 'sub'));
    }

    public function testPathMapRelativisesInsideRootAndLabelsOutsideFolders(): void
    {
        $map = new PathMap('/srv/site/', ['volume:images' => '/mnt/images', 'webroot' => '/srv/public']);

        $this->assertSame('web/index.php', $map->relative('/srv/site/web/index.php'));
        $this->assertSame('[volume:images]/a/b.php', $map->relative('/mnt/images/a/b.php'));
        $this->assertSame('[volume:images]', $map->relative('/mnt/images'));
        $this->assertSame('[webroot]/index.php', $map->relative('/srv/public/index.php'));
        $this->assertNull($map->relative('/srv/sitebackup/x.php'));
        $this->assertNull($map->relative('/etc/passwd'));
        $this->assertSame('web/x.php', $map->relative('/srv/site\\web\\x.php'));
    }

    public function testPathMapPrefersTheLongestOutsideFolder(): void
    {
        $map = new PathMap('/srv/site', ['volume:a' => '/mnt', 'volume:b' => '/mnt/b']);

        $this->assertSame('[volume:b]/x.php', $map->relative('/mnt/b/x.php'));
        $this->assertSame('[volume:a]/c/x.php', $map->relative('/mnt/c/x.php'));
    }

    public function testDeployCommitParsing(): void
    {
        $this->assertSame('abc1234', DeployCommit::parse("ABC1234\n"));
        $this->assertSame(str_repeat('a', 40), DeployCommit::parse(str_repeat('a', 40) . "\nsecond line"));
        $this->assertNull(DeployCommit::parse('abc12'));
        $this->assertNull(DeployCommit::parse(str_repeat('a', 41)));
        $this->assertNull(DeployCommit::parse('release-42'));
        $this->assertNull(DeployCommit::parse(''));
        $this->assertNull(DeployCommit::parse(null));
    }

    public function testDeployCommitPrefersEnvThenTheFirstValidFile(): void
    {
        $dir = sys_get_temp_dir() . '/ledge-deploy-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/REVISION', "not-a-sha\n");
        file_put_contents($dir . '/.revision', "DEADBEEF1\n");

        try {
            $files = [$dir . '/REVISION', $dir . '/.revision'];

            $this->assertSame(['commit' => '1234567', 'source' => 'env'], DeployCommit::resolve('1234567', $files));
            $this->assertSame(['commit' => 'deadbeef1', 'source' => 'file'], DeployCommit::resolve('nope', $files));
            $this->assertSame(['commit' => null, 'source' => null], DeployCommit::resolve(null, [$dir . '/missing']));
        } finally {
            unlink($dir . '/REVISION');
            unlink($dir . '/.revision');
            rmdir($dir);
        }
    }
}
