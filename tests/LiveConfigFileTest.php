<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * fossbilling-enom-03: the live check writes its empty PHP config to a new private place,
 * never to a shared fixed path that another local user could prepare.
 */
final class LiveConfigFileTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'enom-live-tmp-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        $this->remove($this->tmp);
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . DIRECTORY_SEPARATOR . $entry);
                }
            }
            rmdir($path);
        }
    }

    /**
     * Loads the tool in a fresh PHP process whose temp folder is $tmp, and reports what it did.
     *
     * @return array{exit: int, out: string, config: ?string, body: ?string, mode: ?string, dirmode: ?string}
     */
    private function load(string $tmp): array
    {
        $script = 'require ' . var_export(dirname(__DIR__) . '/tools/live_readonly_check.php', true) . ';'
            . '$p = defined("PATH_CONFIG") ? PATH_CONFIG : null;'
            . 'echo json_encode(["config" => $p, "body" => $p !== null ? file_get_contents($p) : null,'
            . ' "mode" => $p !== null ? substr(sprintf("%o", fileperms($p)), -4) : null,'
            . ' "dirmode" => $p !== null ? substr(sprintf("%o", fileperms(dirname($p))), -4) : null]);';
        $env = array_merge(getenv(), ['TMPDIR' => $tmp, 'TMP' => $tmp, 'TEMP' => $tmp]);
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);
        $json = json_decode(trim((string) strrchr("\n" . $out, "\n")), true);

        return ['exit' => $exit, 'out' => $out] + (is_array($json) ? $json : ['config' => null, 'body' => null, 'mode' => null, 'dirmode' => null]);
    }

    public function testTheConfigIsANewPrivateFileThatHoldsAnEmptyArray(): void
    {
        $run = $this->load($this->tmp);

        self::assertSame(0, $run['exit'], $run['out']);
        self::assertNotNull($run['config']);
        self::assertStringStartsWith($this->tmp . DIRECTORY_SEPARATOR . 'enom-live-', (string) $run['config']);
        self::assertNotSame($this->tmp, dirname((string) $run['config']), 'the file is in its own new folder');
        self::assertSame("<?php\nreturn [];\n", $run['body']);
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame('0600', $run['mode']);
            self::assertSame('0700', $run['dirmode']);
        }
        self::assertFileDoesNotExist((string) $run['config'], 'the file is removed when the process ends');
        self::assertSame([], array_values(array_diff(scandir($this->tmp) ?: [], ['.', '..'])), 'nothing is left in the temp folder');
    }

    public function testAFileAtTheOldFixedPathIsNeitherUsedNorChanged(): void
    {
        $planted = $this->tmp . DIRECTORY_SEPARATOR . 'enom-live-empty-config.php';
        file_put_contents($planted, "<?php\nreturn ['planted' => true];\n");

        $run = $this->load($this->tmp);

        self::assertSame(0, $run['exit'], $run['out']);
        self::assertNotSame(realpath($planted), realpath((string) $run['config']));
        self::assertSame("<?php\nreturn ['planted' => true];\n", file_get_contents($planted));
    }

    public function testASymlinkAtTheOldFixedPathIsNotFollowed(): void
    {
        $target = $this->tmp . DIRECTORY_SEPARATOR . 'dummy-target.txt';
        file_put_contents($target, 'dummy');
        if (!@symlink($target, $this->tmp . DIRECTORY_SEPARATOR . 'enom-live-empty-config.php')) {
            $this->markTestSkipped('this system cannot create symlinks');
        }

        $run = $this->load($this->tmp);

        self::assertSame(0, $run['exit'], $run['out']);
        self::assertSame('dummy', file_get_contents($target));
    }

    public function testAnUnwritableTempFolderStopsBeforeTheHostIsLoaded(): void
    {
        $run = $this->load($this->tmp . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . 'nested');

        self::assertNotSame(0, $run['exit'], 'the tool carried on without a private config');
        self::assertNull($run['config']);
        self::assertStringContainsString('private config', $run['out']);
    }

    public function testAnExistingFileIsNeverOpenedForWriting(): void
    {
        require_once dirname(__DIR__) . '/tools/live_readonly_check.php';
        $dir = $this->tmp . DIRECTORY_SEPARATOR . 'own';
        mkdir($dir);
        $file = $dir . DIRECTORY_SEPARATOR . 'config.php';
        file_put_contents($file, 'keep');

        try {
            enom_live_write_new_file($file, "<?php\nreturn [];\n");
            $this->fail('an existing file was reused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('private config', $e->getMessage());
        }
        self::assertSame('keep', file_get_contents($file));
    }
}
