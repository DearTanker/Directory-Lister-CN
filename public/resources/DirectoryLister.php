<?php

declare(strict_types=1);

namespace DirectoryLister;

interface Storage
{
    public function listPage(string $prefix, ?string $cursor): array;

    public function head(string $key): array;

    /** @return array{status: int, headers: array<string, string>, body: resource} */
    public function open(string $key, ?string $range, ?string $ifMatch): array;

    public function signedUrl(string $key, bool $head): string;
}

final class StorageException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $operation)
    {
        parent::__construct($operation);
    }
}

/**
 * Derived from Directory Lister, copyright 2017 Chris Kankiewicz.
 * Distributed under the MIT license.
 */
final readonly class DirectoryLister
{
    public function __construct(
        private Storage $storage,
        private string $downloadMode,
        private string $siteName = '',
    ) {
    }

    public static function fromEnvironment(string $directory): self
    {
        $path = $directory . '/.env';
        $file = [];
        if (is_file($path)) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                throw new \InvalidArgumentException('The .env file could not be read.');
            }
            foreach ($lines as $index => $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (!preg_match('~^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$~D', $line, $parts)
                    || !preg_match('~^(?:"([^"]*)"|\x27([^\x27]*)\x27|([^"\x27#]*?))(?:\s*\#.*)?$~D', $parts[2], $value, PREG_UNMATCHED_AS_NULL)) {
                    throw new \InvalidArgumentException('Invalid .env syntax on line ' . ($index + 1) . '.');
                }
                $file[$parts[1]] = $value[1] ?? $value[2] ?? rtrim($value[3]);
            }
        }
        $get = static function (string $name) use ($file): ?string {
            $value = getenv($name, true);

            return $value !== false ? $value : ($file[$name] ?? null);
        };

        $driver = $get('STORAGE_DRIVER') ?? 'r2';
        if (!in_array($driver, ['r2', 'local'], true)) {
            throw new \InvalidArgumentException('Unsupported STORAGE_DRIVER.');
        }
        $mode = $get('DOWNLOAD_MODE') ?? 'proxy';
        if (!in_array($mode, ['proxy', 'presigned'], true)) {
            throw new \InvalidArgumentException('DOWNLOAD_MODE must be proxy or presigned.');
        }
        $siteName = trim($get('SITE_NAME') ?? '');
        if ($driver === 'local') {
            if ($mode !== 'proxy' || PHP_INT_SIZE < 8) {
                throw new \InvalidArgumentException('Local storage requires 64-bit PHP and DOWNLOAD_MODE=proxy.');
            }

            return new self(new LocalStorage($get('LOCAL_ROOT') ?? '', $directory), $mode, $siteName);
        }
        if (PHP_INT_SIZE < 8 || !ini_get('allow_url_fopen') || !extension_loaded('openssl') || !extension_loaded('simplexml')) {
            throw new \InvalidArgumentException('R2 requires 64-bit PHP, allow_url_fopen, OpenSSL and SimpleXML.');
        }

        $endpoint = $get('R2_ENDPOINT') ?? '';
        $bucket = $get('R2_BUCKET') ?? '';
        $prefix = $get('R2_PREFIX') ?? '';
        $key = $get('R2_ACCESS_KEY_ID') ?? '';
        $secret = $get('R2_SECRET_ACCESS_KEY') ?? '';
        if (!preg_match('~\Ahttps://[0-9a-f]{32}(?:\.[a-z0-9-]+)?\.r2\.cloudflarestorage\.com/?\z~i', $endpoint)) {
            throw new \InvalidArgumentException('R2_ENDPOINT must be the HTTPS R2 S3 API endpoint for your account.');
        }
        if (!preg_match('/\A[a-z0-9][a-z0-9-]{1,61}[a-z0-9]\z/', $bucket)) {
            throw new \InvalidArgumentException('R2_BUCKET must be a valid R2 bucket name.');
        }
        if (strlen($prefix) > 1022 || self::requestKey(self::url($prefix)) !== $prefix) {
            throw new \InvalidArgumentException('R2_PREFIX must be a relative UTF-8 prefix.');
        }
        if ($prefix !== '' && !str_ends_with($prefix, '/')) {
            $prefix .= '/';
        }
        foreach (['R2_ACCESS_KEY_ID' => $key, 'R2_SECRET_ACCESS_KEY' => $secret] as $name => $value) {
            if ($value === '' || $value === 'replace-me' || preg_match('/[\s\x00-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException("Set $name to a bucket-scoped read-only credential.");
            }
        }

        return new self(new R2Storage(rtrim(strtolower($endpoint), '/'), $bucket, $prefix, $key, $secret), $mode, $siteName);
    }

    public function serve(array $server, array $query): void
    {
        $method = $server['REQUEST_METHOD'];
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            $this->error(405, false);

            return;
        }

        $head = $method === 'HEAD';
        try {
            $path = explode('?', $server['REQUEST_URI'], 2)[0];
            $key = self::requestKey($path);
            if ($key === null || !self::isVisible($key)) {
                throw new StorageException(404, 'Path is not available');
            }
            if ($key === '' || str_ends_with($key, '/')) {
                $this->listDirectory($key, $query['cursor'] ?? null, $head);
            } else {
                $this->download($key, $head, $server);
            }
        } catch (StorageException $exception) {
            if ($exception->status >= 500) {
                error_log('Directory Lister: ' . $exception->getMessage());
            }
            $this->error($exception->status, $head);
        }
    }

    public static function requestKey(string $path): ?string
    {
        if (!str_starts_with($path, '/') || preg_match('/%(?![0-9a-f]{2})/i', $path)) {
            return null;
        }
        if ($path === '/') {
            return '';
        }

        $directory = str_ends_with($path, '/');
        $key = substr($path, 1, $directory ? -1 : null);
        $segments = array_map('rawurldecode', explode('/', $key));
        foreach ($segments as $segment) {
            if (!self::validSegment($segment)) {
                return null;
            }
        }

        return implode('/', $segments) . ($directory ? '/' : '');
    }

    public static function url(string $key): string
    {
        return '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
    }

    public static function isVisible(string $key): bool
    {
        if ($key === '') {
            return true;
        }
        if (in_array($key, [
            'robots.txt',
            'resources/themes/bootstrap/css/style.css',
            'resources/themes/bootstrap/img/folder.png',
            'resources/themes/bootstrap/js/directorylister.js',
        ], true)) {
            return false;
        }
        $name = str_ends_with($key, '/') ? substr($key, 0, -1) : $key;
        foreach (explode('/', $name) as $segment) {
            if (!self::validSegment($segment) || str_starts_with($segment, '.')) {
                return false;
            }
        }

        return true;
    }

    private static function validSegment(string $segment): bool
    {
        return $segment !== '' && $segment !== '.' && $segment !== '..'
            && !str_contains($segment, '/') && !str_contains($segment, '\\')
            && preg_match('/\A[^\x00-\x1f\x7f]*\z/u', $segment) === 1;
    }

    private function listDirectory(string $key, mixed $cursor, bool $head): void
    {
        if ($cursor !== null && (!is_string($cursor) || $cursor === '' || strlen($cursor) > 8192)) {
            throw new StorageException(400, 'Invalid directory cursor');
        }
        $page = $this->storage->listPage($key, $cursor);
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        if ($head) {
            return;
        }

        $breadcrumbs = ['/' => '首页'];
        $prefix = '';
        foreach (explode('/', rtrim($key, '/')) as $segment) {
            if ($segment !== '') {
                $prefix .= $segment . '/';
                $breadcrumbs[self::url($prefix)] = $segment;
            }
        }
        $crumbUrls = array_keys($breadcrumbs);
        $parent = $crumbUrls[count($crumbUrls) - 2] ?? null;
        $entries = array_filter($page['entries'], static fn (array $entry): bool => self::isVisible($entry['key']));
        $next = $page['next'] === null ? null : self::url($key) . '?cursor=' . rawurlencode($page['next']);
        $siteName = $this->siteName;

        require __DIR__ . '/themes/bootstrap/index.php';
    }

    private function download(string $key, bool $head, array $server): void
    {
        if ($this->downloadMode === 'presigned') {
            header('Cache-Control: no-store');
            header('Location: ' . $this->storage->signedUrl($key, $head), true, 307);

            return;
        }

        $response = null;
        if ($head) {
            $headers = $this->storage->head($key);
        } else {
            $range = trim($server['HTTP_RANGE'] ?? '');
            $range = preg_match('/\Abytes=(?:[0-9]+-[0-9]*|-[0-9]+)\z/i', $range) ? strtolower($range) : null;
            try {
                $response = $this->openDownload($key, $range, $server['HTTP_IF_RANGE'] ?? null);
            } catch (StorageException $exception) {
                if ($exception->status !== 416) {
                    throw $exception;
                }
                $headers = $this->storage->head($key);
                header('Content-Range: bytes */' . $headers['ContentLength']);
                throw $exception;
            }
            $headers = $response['headers'];
            http_response_code($response['status']);
        }

        $name = substr(strrchr('/' . $key, '/'), 1);
        $fallback = preg_replace('/[^a-zA-Z0-9._ -]/', '_', $name);
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Accept-Ranges: bytes');
        header('X-Accel-Buffering: no');
        header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        foreach (['ContentLength' => 'Content-Length', 'ContentRange' => 'Content-Range', 'ETag' => 'ETag', 'LastModified' => 'Last-Modified'] as $field => $header) {
            if (isset($headers[$field])) {
                header($header . ': ' . $headers[$field]);
            }
        }

        if ($response !== null) {
            $body = $response['body'];
            $bytesSent = 0;
            $limit = $response['status'] === 206 && isset($headers['ContentLength']) ? (int) $headers['ContentLength'] : null;
            try {
                set_time_limit(0);
                ignore_user_abort(true);
                while (!connection_aborted() && !feof($body) && ($limit === null || $bytesSent < $limit)) {
                    $chunk = fread($body, $limit === null ? 65536 : min(65536, $limit - $bytesSent));
                    if ($chunk === false || ($chunk === '' && !feof($body))) {
                        throw new \RuntimeException('Download stream stopped producing data');
                    }
                    echo $chunk;
                    $bytesSent += strlen($chunk);
                    flush();
                }
                if (!connection_aborted() && isset($headers['ContentLength']) && $bytesSent !== (int) $headers['ContentLength']) {
                    throw new \RuntimeException('Download stream was shorter than declared');
                }
            } catch (\RuntimeException $exception) {
                error_log('Directory Lister: download stream interrupted.');
                if (!headers_sent()) {
                    header_remove('Content-Length');
                    header_remove('Content-Range');
                    header_remove('Content-Disposition');
                    header_remove('ETag');
                    header_remove('Last-Modified');
                    $this->error(502, false);
                }
            } finally {
                fclose($body);
            }
        }
    }

    private function openDownload(string $key, ?string $range, ?string $ifRange): array
    {
        if ($range === null || $ifRange === null) {
            return $this->storage->open($key, $range, null);
        }

        $ifRange = trim($ifRange);
        if (!preg_match('/\A"[^"\x00-\x20\x7f]+"\z/', $ifRange)) {
            $headers = $this->storage->head($key);
            if ($ifRange !== ($headers['LastModified'] ?? null) || !isset($headers['ETag'])) {
                return $this->storage->open($key, null, null);
            }
            $ifRange = $headers['ETag'];
        }

        try {
            return $this->storage->open($key, $range, $ifRange);
        } catch (StorageException $exception) {
            if ($exception->status !== 412) {
                throw $exception;
            }

            return $this->storage->open($key, null, null);
        }
    }

    private function error(int $status, bool $head): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=UTF-8');
        if (!$head) {
            echo match ($status) {
                400 => '请求无效。',
                404 => '文件或目录不存在。',
                405 => '不支持此请求方法。',
                416 => '请求的文件范围无效。',
                default => '存储服务暂不可用。',
            };
        }
    }
}
