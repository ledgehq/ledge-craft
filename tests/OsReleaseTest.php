<?php

declare(strict_types=1);

namespace ledgehq\craftledge\tests;

use ledgehq\craftledge\checks\OsRelease;
use PHPUnit\Framework\TestCase;

final class OsReleaseTest extends TestCase
{
    private const UBUNTU = <<<'OS'
    PRETTY_NAME="Ubuntu 24.04.2 LTS"
    NAME="Ubuntu"
    VERSION_ID="24.04"
    VERSION="24.04.2 LTS (Noble Numbat)"
    VERSION_CODENAME=noble
    ID=ubuntu
    ID_LIKE=debian
    HOME_URL="https://www.ubuntu.com/"
    OS;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ledge-os-release-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/*/*') ?: [], glob($this->dir . '/*') ?: []) as $file) {
            @chmod($file, 0600);
            is_dir($file) ? @rmdir($file) : @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testThePrettyNameIsTheName(): void
    {
        $this->assertSame('Ubuntu 24.04.2 LTS', OsRelease::parse(self::UBUNTU));
        $this->assertSame(
            'Debian GNU/Linux 12 (bookworm)',
            OsRelease::parse("NAME=\"Debian GNU/Linux\"\nPRETTY_NAME=\"Debian GNU/Linux 12 (bookworm)\"\nVERSION=\"12 (bookworm)\"\n")
        );
    }

    public function testWithoutAPrettyNameItIsTheNameAndVersion(): void
    {
        $this->assertSame('Rocky Linux 9.4 (Blue Onyx)', OsRelease::parse("NAME=\"Rocky Linux\"\nVERSION=\"9.4 (Blue Onyx)\"\n"));
        $this->assertSame('Rocky Linux 9.4', OsRelease::parse("PRETTY_NAME=\"\"\nNAME=\"Rocky Linux\"\nVERSION=9.4\n"));
    }

    public function testARollingDistributionWithNoVersionIsItsNameAlone(): void
    {
        $this->assertSame('Arch Linux', OsRelease::parse("NAME=\"Arch Linux\"\nID=arch\nBUILD_ID=rolling\n"));
    }

    public function testQuotingDecidesHowAValueIsRead(): void
    {
        $this->assertSame('Acme "Pro" $5 `x` \\ Linux', OsRelease::parse('PRETTY_NAME="Acme \"Pro\" \$5 \`x\` \\\\ Linux"'));
        $this->assertSame('Acme \$ Linux', OsRelease::parse("PRETTY_NAME='Acme \\$ Linux'"));
        $this->assertSame('Alpine', OsRelease::parse('PRETTY_NAME=Alpine'));
        $this->assertSame('Tab\tStays', OsRelease::parse('PRETTY_NAME="Tab\tStays"'));
    }

    public function testAMalformedQuotedValueReadsAsUnset(): void
    {
        $this->assertNull(OsRelease::parse('PRETTY_NAME="'));
        $this->assertNull(OsRelease::parse('PRETTY_NAME="Ubuntu'));
        $this->assertNull(OsRelease::parse("PRETTY_NAME='Ubuntu"));
        $this->assertNull(OsRelease::parse('PRETTY_NAME="Acme""Linux"'));
        $this->assertSame('Ubuntu', OsRelease::parse("PRETTY_NAME=\"Ubuntu\" # comment\nNAME=Ubuntu\n"));
    }

    public function testNamesWithMultibyteCharactersSurviveTheLineSplit(): void
    {
        $this->assertSame('Ångström Linux 1.0', OsRelease::parse("NAME=Angstrom\nPRETTY_NAME=\"Ångström Linux 1.0\"\n"));
        $this->assertSame('Альт Рабочая станция 10', OsRelease::parse("PRETTY_NAME=\"Альт Рабочая станция 10\"\n"));
        $this->assertSame('麒麟 V10', OsRelease::parse("PRETTY_NAME=\"麒麟 V10\"\r\n"));
    }

    public function testANameWithControlCharactersIsLeftOut(): void
    {
        $this->assertNull(OsRelease::parse("PRETTY_NAME=\"Foo\x0BBar\"\n"));
        $this->assertNull(OsRelease::parse("PRETTY_NAME=\"Foo\0Bar\"\n"));
    }

    public function testCommentsBlankLinesAndStrayLinesAreSkipped(): void
    {
        $contents = "# PRETTY_NAME=\"Commented Out\"\r\n\r\nnot an assignment\r\n  PRETTY_NAME = \"Fedora Linux 41\"  \r\n";

        $this->assertSame('Fedora Linux 41', OsRelease::parse($contents));
    }

    public function testALaterAssignmentWins(): void
    {
        $this->assertSame('Second', OsRelease::parse("PRETTY_NAME=First\nPRETTY_NAME=Second\n"));
    }

    public function testAFileThatNamesNothingHasNoName(): void
    {
        $this->assertNull(OsRelease::parse(''));
        $this->assertNull(OsRelease::parse("ID=linux\nVERSION=\"1.0\"\n"));
        $this->assertNull(OsRelease::parse("PRETTY_NAME=\"  \"\nNAME=''\n"));
    }

    public function testANameThatIsNotValidUtf8IsLeftOut(): void
    {
        $this->assertNull(OsRelease::parse("PRETTY_NAME=\"Caf\xE9 Linux\"\n"));
        $this->assertNull(OsRelease::parse("PRETTY_NAME=\"\"\nNAME=\"Caf\xE9\"\nVERSION=1\n"));
        $this->assertSame('Café Linux', OsRelease::parse("PRETTY_NAME=\"Café Linux\"\n"));
    }

    public function testEveryNameItReturnsEncodesAsStrictJson(): void
    {
        $files = [
            self::UBUNTU,
            "PRETTY_NAME=\"Caf\xE9 Linux\"\n",
            "PRETTY_NAME=\"Ångström Linux\"\n",
            "NAME=\"\xC3\"\nVERSION=\"\x85\"\n",
            "PRETTY_NAME=\"\xF0\x9F\x90\"\nNAME=Fallback\n",
            random_bytes(512),
        ];

        foreach ($files as $contents) {
            $name = OsRelease::parse($contents);

            if ($name !== null) {
                $this->assertJson(json_encode(['osName' => $name], JSON_THROW_ON_ERROR));
            }
        }

        $this->addToAssertionCount(1);
    }

    public function testTheFirstFileThatExistsIsTheOneRead(): void
    {
        $etc = $this->file('etc-os-release', "PRETTY_NAME=\"From etc\"\n");
        $usrLib = $this->file('usr-lib-os-release', "PRETTY_NAME=\"From usr lib\"\n");

        $this->assertSame('From etc', OsRelease::name([$etc, $usrLib]));
        $this->assertSame('From usr lib', OsRelease::name([$this->dir . '/missing', $usrLib]));
    }

    public function testNoFileMeansNoName(): void
    {
        $this->assertNull(OsRelease::name([$this->dir . '/missing', $this->dir . '/also-missing']));
        $this->assertNull(OsRelease::name([$this->dir]));
        $this->assertNull(OsRelease::name([]));
    }

    public function testAFileThatExistsButCannotBeReadDoesNotFallBack(): void
    {
        $etc = $this->file('etc-os-release', "PRETTY_NAME=\"From etc\"\n");
        $usrLib = $this->file('usr-lib-os-release', "PRETTY_NAME=\"From usr lib\"\n");
        chmod($etc, 0000);

        if (is_readable($etc)) {
            $this->markTestSkipped('This user can read a file with no permissions.');
        }

        $this->assertNull(OsRelease::name([$etc, $usrLib]));
    }

    public function testAFilePhpIsRefusedDoesNotFallBack(): void
    {
        $allowed = $this->dir . '/allowed';
        $refused = $this->dir . '/refused';
        mkdir($allowed);
        mkdir($refused);
        file_put_contents($refused . '/os-release', "PRETTY_NAME=\"From etc\"\n");
        file_put_contents($allowed . '/os-release', "PRETTY_NAME=\"From usr lib\"\n");

        $source = dirname(__DIR__) . '/src/checks/OsRelease.php';
        $script = sprintf(
            'set_error_handler(function () { echo "handler called"; throw new RuntimeException("site handler"); });'
            . 'require %s;'
            . 'echo json_encode(['
            . '\\%s::name([%s, %s]),'
            . '\\%s::name([%s, %s]),'
            . ']);',
            var_export($source, true),
            OsRelease::class,
            var_export($refused . '/os-release', true),
            var_export($allowed . '/os-release', true),
            OsRelease::class,
            var_export($allowed . '/missing', true),
            var_export($allowed . '/os-release', true)
        );
        $command = sprintf(
            '%s -d display_errors=1 -d open_basedir=%s -r %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname($source) . PATH_SEPARATOR . $allowed),
            escapeshellarg($script)
        );

        exec($command, $output, $exitCode);

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame('[null,"From usr lib"]', implode("\n", $output));
    }

    public function testAFileTooLargeToBeAnOsReleaseIsNotParsedFromItsStart(): void
    {
        $padding = '# ' . str_repeat('x', 70000) . "\n";

        $this->assertNull(OsRelease::name([$this->file('big', "NAME=Alpine\n" . $padding . "PRETTY_NAME=\"Alpine Edge\"\n")]));
        $this->assertSame('Alpine Edge', OsRelease::name([$this->file('small', "NAME=Alpine\n# note\nPRETTY_NAME=\"Alpine Edge\"\n")]));
    }

    public function testReadingRestoresTheErrorHandlerItFound(): void
    {
        $handler = static fn(): bool => true;
        set_error_handler($handler);

        try {
            OsRelease::name([$this->dir . '/missing']);
            OsRelease::name([$this->file('os-release', self::UBUNTU)]);

            $current = set_error_handler(null);
            restore_error_handler();

            $this->assertSame($handler, $current);
        } finally {
            restore_error_handler();
        }
    }

    public function testTheHostsOwnFileNeverThrows(): void
    {
        $name = OsRelease::name();

        $this->assertTrue($name === null || ($name !== '' && mb_check_encoding($name, 'UTF-8')));
    }

    private function file(string $name, string $contents): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }
}
