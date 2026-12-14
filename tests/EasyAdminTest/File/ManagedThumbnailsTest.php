<?php declare(strict_types=1);

namespace EasyAdminTest\File;

use EasyAdmin\File\ManagedFileException;
use EasyAdmin\File\ManagedFileHttp;
use EasyAdmin\File\ManagedThumbnails;
use EasyAdmin\File\RegenerationThumbnailManager;
use Laminas\Log\Logger;
use Laminas\ServiceManager\ServiceManager;
use Omeka\Entity\Media;
use Omeka\File\Exception\CannotCreateThumbnailException;
use Omeka\File\Store\Local;
use Omeka\File\Store\StoreInterface;
use Omeka\File\TempFile;
use Omeka\File\Thumbnailer\ThumbnailerInterface;
use Omeka\File\Validator;
use PHPUnit\Framework\TestCase;

class ManagedThumbnailsTest extends TestCase
{
    private $dir;
    private $media;
    private $http;
    private $thumbnailer;
    private $sourcePath;
    private $types = ['large', 'medium', 'square', 'extra'];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/managed-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/original');
        $this->media = new Media();
        $this->media->setStorageId('abc');
        $this->media->setExtension('png');
        $this->media->setSource('https://unrelated.example/staging.tmp');
        $this->media->setHasOriginal(true);
        $this->http = $this->createMock(ManagedFileHttp::class);
        $this->thumbnailer = $this->createMock(ThumbnailerInterface::class);
        $this->thumbnailer->method('setSource')->willReturnCallback(function ($file) {
            $this->sourcePath = $file->getTempPath();
            $this->assertSame('abc', $file->getStorageId());
            $this->assertSame('abc.png', $file->getSourceName());
            $this->assertSame('original', file_get_contents($this->sourcePath));
        });
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') as $path) {
            unlink($path);
        }
        foreach (glob($this->dir . '/*') as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
    }

    private function service(StoreInterface $store): ManagedThumbnails
    {
        $services = new ServiceManager();
        $services->setService('Config', ['thumbnails' => [
            'thumbnailer_options' => [],
            'types' => array_fill_keys($this->types, ['strategy' => 'default', 'constraint' => 80, 'options' => []]),
            'fallbacks' => ['default' => ['a', 'b'], 'fallbacks' => []],
        ]]);
        $services->setFactory('Omeka\File\Thumbnailer', fn () => $this->thumbnailer);
        $manager = new RegenerationThumbnailManager($services);
        $build = fn () => new TempFile($this->dir, [], $store, $manager, new Validator());
        return new ManagedThumbnails($store, $manager, $build, $this->http);
    }

    private function output(): string
    {
        $file = tempnam($this->dir, 'thumb');
        file_put_contents($file, 'thumbnail');
        return $file;
    }

    public function testCustomLocalPathAndJpegNames(): void
    {
        $this->http->expects($this->never())->method('download');
        $this->http->expects($this->never())->method('exists');
        $service = $this->service(new Local($this->dir, '/files', new Logger()));
        $original = $this->dir . '/original/abc.png';
        file_put_contents($original, 'original');
        $this->thumbnailer->expects($this->exactly(8))->method('create')->willReturnCallback(fn () => $this->output());
        $this->assertFalse($service->complete('abc'));
        $service->regenerate($this->media);
        $this->assertTrue($service->complete('abc'));
        $this->assertSame($original, $this->sourcePath);
        file_put_contents($this->dir . '/extra/abc.jpg', 'old');
        $service->regenerate($this->media);
        foreach ($this->types as $type) {
            $this->assertSame('thumbnail', file_get_contents($this->dir . '/' . $type . '/abc.jpg'));
        }
        $this->assertSame('original', file_get_contents($original));
        $this->assertSame([], glob($this->dir . '/omeka*'));
    }

    public function testOriginalPrefixCannotBeOverwritten(): void
    {
        $this->types[] = 'original';
        $this->expectException(ManagedFileException::class);
        $this->service(new Local($this->dir, '', new Logger()));
    }

    public function testMissingLocalFile(): void
    {
        $this->expectExceptionCode(404);
        $this->expectException(ManagedFileException::class);
        $this->service(new Local($this->dir, '', new Logger()))->regenerate($this->media);
    }

    public function testUnreadableLocalFile(): void
    {
        $path = $this->dir . '/original/abc.png';
        touch($path);
        chmod($path, 0000);
        if (is_readable($path)) {
            $this->markTestSkipped('Privileged user can read mode 0000.');
        }
        $this->expectExceptionCode(403);
        $this->expectException(ManagedFileException::class);
        $this->service(new Local($this->dir, '', new Logger()))->regenerate($this->media);
    }

    public function testMissingRemoteDerivative(): void
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getUri')->willReturnCallback(fn ($key) => 'https://storage.example/' . $key);
        $this->http->expects($this->exactly(4))->method('exists')
            ->willReturnCallback(fn ($uri) => $uri !== 'https://storage.example/extra/abc.jpg');
        $this->assertFalse($this->service($store)->complete('abc'));
    }

    public function outcomes(): array
    {
        return [['success'], ['timeout'], ['html'], ['generation'], ['upload']];
    }

    /** @dataProvider outcomes */
    public function testRemoteCleanup(string $outcome): void
    {
        $store = $this->createMock(StoreInterface::class);
        $store->expects($this->never())->method('delete');
        $store->expects($this->once())->method('getUri')->with('original/abc.png')->willReturn('https://storage.example/abc.png');
        $this->http->expects($this->once())->method('download')
            ->willReturnCallback(function ($uri, $path) use ($outcome) {
                file_put_contents($path, $outcome === 'html' ? '<html>error</html>' : 'original');
                if ($outcome === 'timeout') {
                    throw new ManagedFileException('Storage transfer failed (cURL 28).');
                }
            });
        $created = 0;
        $this->thumbnailer->method('create')->willReturnCallback(function () use ($outcome, &$created) {
            if (++$created === 2 && $outcome === 'generation') {
                throw new CannotCreateThumbnailException();
            }
            return $this->output();
        });
        $writes = [];
        $store->method('put')->willReturnCallback(function ($path, $key) use ($outcome, &$writes) {
            if ($outcome === 'upload' && count($writes) === 1) {
                throw new \RuntimeException('signed?secret');
            }
            $writes[] = $key;
        });
        try {
            $this->service($store)->regenerate($this->media);
            $this->assertSame('success', $outcome);
            $this->assertSame(['large/abc.jpg', 'medium/abc.jpg', 'square/abc.jpg', 'extra/abc.jpg'], $writes);
        } catch (ManagedFileException $e) {
            $this->assertNotSame('success', $outcome);
            $this->assertStringNotContainsString('secret', $e->getMessage());
            $this->assertSame($outcome === 'upload' ? ['large/abc.jpg'] : [], $writes);
        }
        $this->assertSame([$this->dir . '/original'], glob($this->dir . '/*'));
    }
}
