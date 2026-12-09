<?php
declare(strict_types=1);

namespace Tests\Unit\Services;

use Core\Services\FileUploadService;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;

/** A local adapter that records the visibility each write asked for. */
final class RecordingLocalAdapter extends LocalFilesystemAdapter
{
    public array $visibility = [];

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->visibility[$path] = $config->get('visibility');
        parent::writeStream($path, $contents, $config);
    }
}

/**
 * FileUploadService can store a file PRIVATE and read it back (9 Dec 2026) — for survey answers, which can hold
 * personal documents and must never sit at a public address. Default stays public, so no existing caller changes.
 */
final class PrivateUploadTest extends TestCase
{
    private string $root;
    private RecordingLocalAdapter $adapter;
    private FileUploadService $svc;
    private string $tmp;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pu_' . bin2hex(random_bytes(4));
        mkdir($this->root, 0777, true);
        $this->adapter = new RecordingLocalAdapter($this->root);
        $this->svc = (new \ReflectionClass(FileUploadService::class))->newInstanceWithoutConstructor();
        $prop = new \ReflectionProperty(FileUploadService::class, 'fs');
        $prop->setValue($this->svc, new Filesystem($this->adapter));
        $this->tmp = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($this->tmp, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->tmp);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
        @rmdir($this->root);
    }

    private function file(): array
    {
        return ['name' => 'cv.pdf', 'tmp_name' => $this->tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize($this->tmp)];
    }

    public function test_a_private_upload_is_written_private_and_reads_back(): void
    {
        $key = $this->svc->uploadFile($this->file(), 'private/surveys/7', ['application/pdf' => 'pdf'], 1048576, 'private');
        $this->assertMatchesRegularExpression('#^private/surveys/7/[a-f0-9]{32}\.pdf$#', $key);
        $this->assertSame('private', $this->adapter->visibility[$key]);
        $this->assertSame((string) file_get_contents($this->tmp), $this->svc->read($key));
    }

    public function test_the_default_stays_public(): void
    {
        $key = $this->svc->uploadFile($this->file(), 'docs', ['application/pdf' => 'pdf']);
        $this->assertSame('public', $this->adapter->visibility[$key]);
    }

    public function test_only_private_means_private(): void
    {
        $key = $this->svc->uploadFile($this->file(), 'docs', ['application/pdf' => 'pdf'], 1048576, 'anything-else');
        $this->assertSame('public', $this->adapter->visibility[$key]);
    }

    public function test_the_uploads_route_never_serves_the_private_folder(): void
    {
        $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 3) . '/app/Controllers/UploadsController.php'));
        $refuse = strpos($src, "if (\$folder === 'private') {\n            return new Response('', 404);");
        $this->assertNotFalse($refuse);
        $this->assertLessThan(strpos($src, 'if (!in_array($folder, self::PUBLIC_FOLDERS, true)) {'), $refuse,
            'refused before the signed-in check, which any account passes');
    }

    public function test_read_refuses_keys_that_could_leave_the_folder(): void
    {
        foreach (['', '../etc/passwd', 'a/../../b', 'a\\b', "a\x00b"] as $bad) {
            try {
                $this->svc->read($bad);
                $this->fail('read accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
