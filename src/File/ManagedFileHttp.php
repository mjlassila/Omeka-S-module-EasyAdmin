<?php declare(strict_types=1);

namespace EasyAdmin\File;

/**
 * Read only store-issued URLs. Omeka's Downloader logs full URLs on
 * failure and cannot distinguish missing objects from failed requests.
 */
class ManagedFileHttp
{
    protected $options;

    public function __construct(array $httpConfig = [])
    {
        $this->options = $httpConfig;
    }

    public function exists(string $uri): bool
    {
        $this->checkCurl();
        $status = $this->request($uri, [CURLOPT_NOBODY => true]);
        if (in_array($status, [405, 501], true)) {
            // Some servers ignore Range. Stop on the first body chunk.
            $status = $this->request($uri, [
                CURLOPT_RANGE => '0-0',
                CURLOPT_WRITEFUNCTION => static function () {
                    return 0;
                },
            ], true);
        }
        if ($status === 404) {
            return false;
        }
        if ($status !== 200 && $status !== 206) {
            throw new ManagedFileException('Derivative check failed (HTTP ' . $status . ').');
        }
        return true;
    }

    public function download(string $uri, string $path, ?int $size, ?string $sha256): void
    {
        $this->checkCurl();
        $stream = fopen($path, 'wb');
        if (!$stream) {
            throw new ManagedFileException('Cannot open temporary file.');
        }

        $hash = $sha256 ? hash_init('sha256') : null;
        $bytes = 0;
        try {
            $status = $this->request($uri, [
                CURLOPT_WRITEFUNCTION => static function ($curl, $chunk) use ($stream, $size, $hash, &$bytes) {
                    $length = strlen($chunk);
                    if ($size !== null && $bytes + $length > $size) {
                        return 0;
                    }
                    if ($hash) {
                        hash_update($hash, $chunk);
                    }
                    $bytes += $length;
                    return fwrite($stream, $chunk);
                },
            ]);
            if ($status !== 200) {
                throw new ManagedFileException('Original download failed (HTTP ' . $status . ').', $status);
            }
            if (!fflush($stream) || !$bytes || ($size !== null && $bytes !== $size)
                || ($hash && hash_final($hash) !== strtolower($sha256))
            ) {
                throw new ManagedFileException('Original is empty or failed integrity checks.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function checkCurl(): void
    {
        if (!extension_loaded('curl')) {
            throw new ManagedFileException('Remote thumbnail regeneration requires PHP cURL.');
        }
    }

    protected function request(string $uri, array $options, bool $probe = false): int
    {
        $parts = parse_url($uri);
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
        ) {
            throw new ManagedFileException('Unsupported managed file URI.');
        }

        $curl = curl_init();
        try {
            // Inherit trust and proxy settings, never request-specific headers,
            // credentials, redirect policy or callbacks from another client.
            $config = $this->options;
            $options += [
                CURLOPT_URL => $uri,
                CURLOPT_FAILONERROR => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => isset($options[CURLOPT_NOBODY]) || $probe ? 30 : 1800,
                CURLOPT_LOW_SPEED_LIMIT => 1,
                CURLOPT_LOW_SPEED_TIME => 60,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Accept-Encoding: identity'],
            ];
            $options += array_intersect_key($config['curloptions'] ?? [], array_flip([
                CURLOPT_CAINFO, CURLOPT_CAPATH, CURLOPT_PROXY, CURLOPT_PROXYPORT,
                CURLOPT_PROXYUSERPWD, CURLOPT_NOPROXY, CURLOPT_HTTP_VERSION,
            ]));
            if (!empty($config['sslcafile'])) {
                $options[CURLOPT_CAINFO] = $config['sslcafile'];
            }
            if (!empty($config['sslcapath'])) {
                $options[CURLOPT_CAPATH] = $config['sslcapath'];
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new ManagedFileException('Cannot configure storage request.');
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if (!$ok && curl_errno($curl) !== CURLE_HTTP_RETURNED_ERROR
                && !($probe && curl_errno($curl) === CURLE_WRITE_ERROR)
            ) {
                throw new ManagedFileException('Storage transfer failed (cURL ' . curl_errno($curl) . ').');
            }
            $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            if ($status === 200 && preg_match('~^(text/html|application/xhtml\+xml)\b~i', $type)) {
                throw new ManagedFileException('Storage returned HTML.');
            }
            return $status;
        } finally {
            unset($curl);
        }
    }
}
