<?php
// test/Utility/FileTest.php
// Tests that File::write and File::uploadFile stay in the folder their caller names. write() took any path, so a
// `..` segment or a NUL byte in the part a caller appends (api2's PhinxService writes migrations/<target>.sql) wrote
// elsewhere. uploadFile() joined the client's file name to target_dir as it came ('../x', 'shell.php', '.htaccess'),
// and with is_uploaded it moved any server file named as tmp_name in the body (a config file) into target_dir. Under a
// web SAPI the source must be PHP's own upload or a file api-tools' MultipartContentParser wrote for a PUT/PATCH
// (tempnam prefix `laminasc`), not any other file in the temp folder (a PHP session, another app's temp file).
// RELEVANT FILES: src/Utility/File.php

namespace SolcreFrameworkTest\Utility;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Solcre\SolcreFramework2\Utility\File;
use Throwable;

class FileTest extends TestCase
{
    /** @var string */
    private $base;

    /** @var string[] */
    private $created = [];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/filetest-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/target/sub', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_merge($this->created, [$this->base]) as $path) {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }

    private function upload(string $name, ?string $source = null): ?string
    {
        if ($source === null) {
            $source = tempnam(sys_get_temp_dir(), 'php');
            file_put_contents($source, '<?php echo 1;');
        }

        try {
            $file = File::uploadFile(
                ['template' => ['name' => $name, 'tmp_name' => $source, 'error' => UPLOAD_ERR_OK]],
                ['is_uploaded' => true, 'target_dir' => $this->base . '/target/', 'key' => 'template', 'hash' => false]
            );

            return $file['tmp_name'];
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @return array<string, array{0: string}> */
    public function escapingPaths(): array
    {
        return [
            'parent'   => ['/target/sub/../../escaped.sql'],
            'NUL'      => ["/target/escaped.sql\0.txt"],
        ];
    }

    /** @dataProvider escapingPaths */
    public function testWriteRefusesAPathThatLeavesItsFolder(string $suffix): void
    {
        try {
            File::write($this->base . $suffix, 'x');
        } catch (Throwable $e) {
        }

        self::assertFileDoesNotExist($this->base . '/escaped.sql');
        self::assertFileDoesNotExist($this->base . '/target/escaped.sql');
        self::assertSame([], glob($this->base . '/target/columnis*'));
    }

    public function testWriteStillWritesInItsFolder(): void
    {
        self::assertTrue(File::write($this->base . '/target/20200101000000.sql', 'SELECT 1;'));
        self::assertSame('SELECT 1;', file_get_contents($this->base . '/target/20200101000000.sql'));
    }

    /** @return array<string, array{0: string}> */
    public function badNames(): array
    {
        return [
            'parent'     => ['../escaped.tpl'],
            'subfolder'  => ['sub/../../escaped.tpl'],
            'absolute'   => ['/tmp/escaped.tpl'],
            'NUL'        => ["escaped.php\0.tpl"],
            'php'        => ['shell.php'],
            'php middle' => ['shell.php.tpl'],
            'phtml'      => ['shell.PHTML'],
            'phtm'       => ['shell.phtm'],
            'shtml'      => ['page.shtml'],
            'phar'       => ['archive.phar'],
            'htaccess'   => ['.htaccess'],
            'user.ini'   => ['.user.ini'],
        ];
    }

    /** @dataProvider badNames */
    public function testUploadRefusesANameThatLeavesTheFolderOrRuns(string $name): void
    {
        self::assertNull($this->upload($name));
        self::assertFileDoesNotExist($this->base . '/escaped.tpl');
        self::assertFileDoesNotExist('/tmp/escaped.tpl');
    }

    public function testUploadRefusesASourceOutsideTheUploadFolder(): void
    {
        $outside = getcwd() . '/.filetest-' . bin2hex(random_bytes(4));
        $this->created[] = $outside;
        mkdir($outside);
        file_put_contents($outside . '/local.php', 'secret');

        self::assertNull($this->upload('template.tpl', $outside . '/local.php'));
        self::assertFileExists($outside . '/local.php');
    }

    private static function isUploadSource(string $path, string $sapi): bool
    {
        $method = new ReflectionMethod(File::class, 'isUploadSource');
        $method->setAccessible(true);

        return $method->invoke(null, $path, $sapi);
    }

    public function testUnderAWebServerOnlyAnUploadIsASource(): void
    {
        $session = sys_get_temp_dir() . '/sess_' . bin2hex(random_bytes(4));
        file_put_contents($session, 'user|s:5:"admin";');
        $parsed = tempnam(sys_get_temp_dir(), 'laminasc');
        $this->created[] = $session;
        $this->created[] = $parsed;

        self::assertFalse(self::isUploadSource($session, 'fpm-fcgi'));
        self::assertTrue(self::isUploadSource($parsed, 'fpm-fcgi'));
        self::assertTrue(self::isUploadSource($session, 'cli'));
    }

    public function testUploadStillMovesATemplate(): void
    {
        $moved = $this->upload('newsletter.html');

        self::assertSame($this->base . '/target/newsletter.html', $moved);
        self::assertFileExists($moved);
    }
}
