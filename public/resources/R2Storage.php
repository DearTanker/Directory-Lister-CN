<?php

declare(strict_types=1);

namespace DirectoryLister;

final class R2Storage implements Storage
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $bucket,
        private readonly string $root,
        private readonly string $accessKey,
        #[\SensitiveParameter] private readonly string $secretKey,
        private readonly ?\Closure $transport = null,
    ) {
    }

    public function listPage(string $prefix, ?string $cursor): array
    {
        $objectPrefix = $this->root . $prefix;
        $query = ['list-type' => '2', 'prefix' => $objectPrefix, 'delimiter' => '/', 'max-keys' => '1000', 'encoding-type' => 'url'];
        if ($cursor !== null) {
            $query['continuation-token'] = $cursor;
        }
        [, , $body] = $this->request('GET', null, $query);
        try {
            $data = stream_get_contents($body, 8 * 1024 * 1024 + 1);
        } finally {
            fclose($body);
        }
        $xml = is_string($data) && strlen($data) <= 8 * 1024 * 1024 && !str_contains($data, '<!DOCTYPE')
            ? @simplexml_load_string($data, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) : false;
        if ($xml === false || $xml->getName() !== 'ListBucketResult' || !isset($xml->KeyCount, $xml->IsTruncated)) {
            throw new StorageException(502, 'R2 returned an invalid directory listing');
        }

        $entries = [];
        foreach ($xml->CommonPrefixes as $directory) {
            $key = rawurldecode((string) $directory->Prefix);
            if ($key !== $objectPrefix && str_starts_with($key, $objectPrefix)) {
                $entries[] = $this->entry($key, true);
            }
        }
        foreach ($xml->Contents as $file) {
            $key = rawurldecode((string) $file->Key);
            if ($key !== $objectPrefix && str_starts_with($key, $objectPrefix) && !str_ends_with($key, '/')) {
                $entries[] = $this->entry($key, false, $file);
            }
        }
        if ($prefix !== '' && $cursor === null && (int) $xml->KeyCount === 0) {
            throw new StorageException(404, 'Directory does not exist');
        }

        usort($entries, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));
        $truncated = (string) $xml->IsTruncated === 'true';
        $next = (string) $xml->NextContinuationToken;
        if ($truncated && ($next === '' || $next === $cursor)) {
            throw new StorageException(502, 'R2 returned an invalid continuation token');
        }

        return ['entries' => $entries, 'next' => $truncated ? $next : null];
    }

    public function head(string $key): array
    {
        [, $headers, $body] = $this->request('HEAD', $key);
        fclose($body);

        return $headers;
    }

    public function open(string $key, ?string $range, ?string $ifMatch): array
    {
        $headers = [];
        if ($range !== null) {
            $headers['range'] = $range;
        }
        if ($ifMatch !== null) {
            $headers['if-match'] = $ifMatch;
        }
        [$status, $headers, $body] = $this->request('GET', $key, [], $headers);

        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    public function signedUrl(string $key, bool $head): string
    {
        [$url] = $this->sign($head ? 'HEAD' : 'GET', $this->path($key), [], [], true);

        return $url;
    }

    private function entry(string $key, bool $directory, ?\SimpleXMLElement $file = null): array
    {
        try {
            $modified = $file !== null && isset($file->LastModified)
                ? new \DateTimeImmutable((string) $file->LastModified) : null;
        } catch (\DateMalformedStringException) {
            throw new StorageException(502, 'R2 returned an invalid modification time');
        }

        return [
            'key' => substr($key, strlen($this->root)),
            'directory' => $directory,
            'size' => $directory ? null : (int) $file->Size,
            'modified' => $modified,
        ];
    }

    private function path(?string $key): string
    {
        return '/' . rawurlencode($this->bucket) . ($key === null ? '' : DirectoryLister::url($this->root . $key));
    }

    private function sign(string $method, string $path, array $query, array $headers, bool $presigned = false): array
    {
        $dateTime = gmdate('Ymd\THis\Z');
        $day = substr($dateTime, 0, 8);
        $scope = "$day/auto/s3/aws4_request";
        $headers['host'] = parse_url($this->endpoint, PHP_URL_HOST);
        $payload = $presigned ? 'UNSIGNED-PAYLOAD' : hash('sha256', '');
        if ($presigned) {
            $query += [
                'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256', 'X-Amz-Credential' => $this->accessKey . '/' . $scope,
                'X-Amz-Date' => $dateTime, 'X-Amz-Expires' => '300', 'X-Amz-SignedHeaders' => 'host',
            ];
        } else {
            $headers['x-amz-content-sha256'] = $payload;
            $headers['x-amz-date'] = $dateTime;
        }
        ksort($headers, SORT_STRING);
        ksort($query, SORT_STRING);
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . preg_replace('/[ \t]+/', ' ', trim($value)) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonical = "$method\n$path\n$queryString\n$canonicalHeaders\n$signedHeaders\n$payload";
        $key = 'AWS4' . $this->secretKey;
        foreach ([$day, 'auto', 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $signature = hash_hmac('sha256', "AWS4-HMAC-SHA256\n$dateTime\n$scope\n" . hash('sha256', $canonical), $key);
        if ($presigned) {
            $queryString .= '&X-Amz-Signature=' . $signature;
        } else {
            $headers['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $scope
                . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        }

        return [$this->endpoint . $path . ($queryString === '' ? '' : '?' . $queryString), $headers];
    }

    private function request(string $method, ?string $key, array $query = [], array $headers = []): array
    {
        [$url, $headers] = $this->sign($method, $this->path($key), $query, $headers);
        [$status, $responseHeaders, $body] = $this->transport === null ? self::connect($method, $url, $headers)
            : ($this->transport)($method, $url, $headers);
        if ($status !== 200 && !($key !== null && $method === 'GET' && $status === 206)) {
            fclose($body);
            $error = match (true) {
                $key !== null && in_array($status, [404, 412, 416], true) => $status,
                $status === 400 && isset($query['continuation-token']) => 400,
                default => 502,
            };
            throw new StorageException($error, 'R2 request failed (HTTP ' . $status . ')');
        }

        $forward = [];
        foreach (['content-length' => 'ContentLength', 'content-range' => 'ContentRange', 'etag' => 'ETag', 'last-modified' => 'LastModified'] as $name => $field) {
            if (isset($responseHeaders[$name])) {
                $forward[$field] = $responseHeaders[$name];
            }
        }

        return [$status, $forward, $body];
    }

    private static function connect(string $method, string $url, array $headers): array
    {
        $lines = ['Connection: close'];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        $context = stream_context_create([
            'http' => ['method' => $method, 'header' => $lines, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $body = @fopen($url, 'rb', false, $context);
        if ($body === false) {
            throw new StorageException(502, 'R2 HTTPS request failed');
        }

        $status = 0;
        $response = [];
        foreach (stream_get_meta_data($body)['wrapper_data'] ?? [] as $line) {
            if (preg_match('~^HTTP/\S+ (\d{3})(?: |$)~', $line, $parts)) {
                $status = (int) $parts[1];
                $response = [];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $response[strtolower($name)] = trim($value);
            }
        }

        return [$status, $response, $body];
    }
}
