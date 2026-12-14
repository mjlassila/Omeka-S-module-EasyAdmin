<?php declare(strict_types=1);

namespace EasyAdminTest\File;

use EasyAdmin\File\ManagedFileException;
use EasyAdmin\File\ManagedFileHttp;
use PHPUnit\Framework\TestCase;

class ManagedFileHttpTest extends TestCase
{
    private const URI = 'https://storage.example/large/id.jpg?signature=a%2Bb';

    public function setUp(): void
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('Remote reads require cURL.');
        }
    }

    public function statuses(): array
    {
        return [
            [200, true], [404, false], [301, null], [401, null], [403, null],
            [429, null], [500, null], [503, null],
        ];
    }

    /** @dataProvider statuses */
    public function testProbe(int $status, ?bool $expected): void
    {
        $client = $this->getMockBuilder(ManagedFileHttp::class)->onlyMethods(['request'])->getMock();
        $client->expects($this->once())->method('request')
            ->with(self::URI, [CURLOPT_NOBODY => true])->willReturn($status);
        if ($expected === null) {
            $this->expectException(ManagedFileException::class);
            $this->expectExceptionMessage("HTTP $status");
        }
        $this->assertSame($expected, $client->exists(self::URI));
    }

    public function testRangeFallbackStopsOnFirstChunk(): void
    {
        $client = $this->getMockBuilder(ManagedFileHttp::class)->onlyMethods(['request'])->getMock();
        $client->expects($this->exactly(2))->method('request')
            ->willReturnCallback(function ($uri, $options, $probe = false) {
                $this->assertSame(self::URI, $uri);
                if (isset($options[CURLOPT_NOBODY])) {
                    return 405;
                }
                $this->assertTrue($probe);
                $this->assertSame('0-0', $options[CURLOPT_RANGE]);
                $this->assertSame(0, $options[CURLOPT_WRITEFUNCTION](null, 'ignored range'));
                return 206;
            });
        $this->assertTrue($client->exists(self::URI));
    }

    public function testNonHttpUriRejected(): void
    {
        $this->expectException(ManagedFileException::class);
        (new ManagedFileHttp())->exists('file:///etc/hosts');
    }

    public function downloads(): array
    {
        return [
            [404, '', null, null],
            [403, '', null, null],
            [206, 'a', null, null],
            [200, '', null, null],
            [200, 'a', 2, null],
            [200, 'ab', 2, hash('sha256', 'xx')],
            [200, 'ab', 2, hash('sha256', 'ab'), true],
        ];
    }

    /** @dataProvider downloads */
    public function testStream(int $status, string $body, ?int $size, ?string $hash, bool $valid = false): void
    {
        $client = $this->getMockBuilder(ManagedFileHttp::class)->onlyMethods(['request'])->getMock();
        $client->method('request')->willReturnCallback(function ($uri, $options) use ($body, $status) {
            $this->assertSame(self::URI, $uri);
            foreach (str_split($body) as $chunk) {
                $this->assertSame(1, $options[CURLOPT_WRITEFUNCTION](null, $chunk));
            }
            return $status;
        });
        $path = tempnam(sys_get_temp_dir(), 'http');
        try {
            if (!$valid) {
                $this->expectException(ManagedFileException::class);
            }
            $client->download(self::URI, $path, $size, $hash);
            $this->assertSame($body, file_get_contents($path));
        } finally {
            unlink($path);
        }
    }
}
