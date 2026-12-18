<?php

declare(strict_types=1);

namespace DirectoryLister;

final readonly class LocalStorage implements Storage
{
    private string $root;

    public function __construct(string $root, string $project)
    {
        $root = self::normalize($root);
        $absolute = DIRECTORY_SEPARATOR === '\\'
            ? preg_match('~\A(?:[a-z]:/|//[^/]+/[^/]+(?:/|$))~i', $root) === 1
            : str_starts_with($root, '/');
        if (!$absolute) {
            throw new \InvalidArgumentException('LOCAL_ROOT must be an absolute directory path.');
        }
        $resolved = realpath($root);
        $project = realpath($project);
        if ($resolved === false || $project === false || !is_dir($resolved) || !is_readable($resolved)) {
            throw new \InvalidArgumentException('LOCAL_ROOT must be a readable directory.');
        }
        $root = rtrim(self::normalize($resolved), '/');
        $project = rtrim(self::normalize($project), '/');
        $public = realpath($project . '/public');
        $rootPath = self::pathKey($root . '/');
        $projectPath = self::pathKey($project . '/');
        $relative = str_starts_with($rootPath, $projectPath) ? substr($root . '/', strlen($project . '/')) : '';
        if ($root === '' || preg_match('~\A[a-z]:\z~i', $root) || str_starts_with($projectPath, $rootPath)
            || !DirectoryLister::isVisible($relative)
            || str_starts_with($rootPath, self::pathKey($project . '/public/'))
            || ($public !== false && str_starts_with($rootPath, self::pathKey(rtrim(self::normalize($public), '/') . '/')))) {
            throw new \InvalidArgumentException('LOCAL_ROOT must be a separate data directory outside public/.');
        }
        $this->root = $root;
    }

    public function listPage(string $prefix, ?string $cursor): array
    {
        if ($cursor !== null) {
            throw new StorageException(400, 'Local directory listings do not use cursors');
        }
        $path = $this->resolve($prefix);
        if (!is_dir($path)) {
            throw new StorageException(404, 'Local directory does not exist');
        }
        $names = @scandir($path, SCANDIR_SORT_NONE);
        if ($names === false) {
            throw new StorageException(500, 'Could not read local directory');
        }
        natcasesort($names);
        $directories = [];
        $files = [];
        foreach ($names as $name) {
            $key = $prefix . $name;
            try {
                $child = $this->resolve($key);
            } catch (StorageException $exception) {
                if ($exception->status !== 404) {
                    throw $exception;
                }
                continue;
            }
            $stat = @stat($child);
            if ($stat === false) {
                continue;
            }
            $modified = new \DateTimeImmutable('@' . $stat['mtime']);
            if (is_dir($child)) {
                $directories[] = ['key' => $key . '/', 'directory' => true, 'size' => null, 'modified' => $modified];
            } elseif (is_file($child)) {
                $files[] = ['key' => $key, 'directory' => false, 'size' => $stat['size'], 'modified' => $modified];
            }
        }

        return ['entries' => array_merge($directories, $files), 'next' => null];
    }

    public function head(string $key): array
    {
        $response = $this->open($key, null, null);
        fclose($response['body']);

        return $response['headers'];
    }

    public function open(string $key, ?string $range, ?string $ifMatch): array
    {
        $path = $this->resolve($key);
        if (!is_file($path)) {
            throw new StorageException(404, 'Local file does not exist');
        }
        $body = @fopen($path, 'rb');
        if ($body === false) {
            throw new StorageException(500, 'Could not open local file');
        }
        try {
            $stat = fstat($body);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                throw new StorageException(500, 'Could not read local file metadata');
            }
            if ($ifMatch !== null) {
                throw new StorageException(412, 'Local files do not provide a strong validator');
            }
            $size = $stat['size'];
            $headers = ['ContentLength' => (string) $size, 'LastModified' => gmdate('D, d M Y H:i:s', $stat['mtime']) . ' GMT'];
            $status = 200;
            if ($range !== null) {
                [$start, $end] = self::rangeBounds($range, $size);
                if (fseek($body, $start) !== 0) {
                    throw new StorageException(500, 'Could not seek in local file');
                }
                $headers['ContentLength'] = (string) ($end - $start + 1);
                $headers['ContentRange'] = "bytes $start-$end/$size";
                $status = 206;
            }

            return ['status' => $status, 'headers' => $headers, 'body' => $body];
        } catch (StorageException $exception) {
            fclose($body);
            throw $exception;
        }
    }

    public function signedUrl(string $key, bool $head): string
    {
        throw new \LogicException('Local storage does not support signed URLs.');
    }

    private static function rangeBounds(string $range, int $size): array
    {
        if (!preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/', $range, $matches) || ($matches[1] === '' && $matches[2] === '')) {
            throw new StorageException(416, 'Invalid local file range');
        }
        $start = $matches[1] === '' ? max(0, $size - (int) $matches[2]) : (int) $matches[1];
        $end = $matches[1] === '' || $matches[2] === '' ? $size - 1 : min($size - 1, (int) $matches[2]);
        if ($start > $end) {
            throw new StorageException(416, 'Local file range is not satisfiable');
        }

        return [$start, $end];
    }

    private function resolve(string $key): string
    {
        $rootEntry = self::pathKey(explode('/', $key, 2)[0]);
        if (!DirectoryLister::isVisible($key) || in_array($rootEntry, ['index.php', 'resources', 'robots.txt'], true)) {
            throw new StorageException(404, 'Local path is not available');
        }
        $path = $this->root;
        clearstatcache(true);
        foreach ($key === '' ? [] : explode('/', rtrim($key, '/')) as $segment) {
            if (DIRECTORY_SEPARATOR === '\\' && (strpbrk($segment, ':*?"<>|') !== false || rtrim($segment, '. ') !== $segment)) {
                throw new StorageException(404, 'Local path is not available');
            }
            $path .= '/' . $segment;
            if (is_link($path)) {
                throw new StorageException(404, 'Local path is not available');
            }
        }
        $resolved = realpath($path);
        if ($resolved === false || self::pathKey(self::normalize($resolved)) !== self::pathKey($path)) {
            throw new StorageException(404, 'Local path is not available');
        }

        return $resolved;
    }

    private static function normalize(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    private static function pathKey(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }
}
