<?php

/**
 * Live Stream Proxy for CORS bypass
 * Handles HLS, MPEG-TS, and live video streams
 * PHP 8.4 compatible - NO CACHING/DOWNLOADS
 */

// no direct access
defined('KPTV_PATH') || die('Direct Access is not allowed!');

class KPTV_Proxy
{
    private const MAX_REDIRECTS = 5;
    private const MAX_URL_LENGTH = 2048;
    private const MAX_PLAYLIST_SIZE = 2097152;
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private array $allowedOrigins = [];

    public function handleStreamPlayback(): void
    {
        try {
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if ($method === 'OPTIONS') {
                $this->sendHeaders();
                header('Access-Control-Max-Age: 86400');
                http_response_code(204);
                return;
            }
            if (!in_array($method, ['GET', 'HEAD'], true)) {
                header('Allow: GET, HEAD, OPTIONS');
                $this->sendError('Method not allowed', 405);
                return;
            }

            $url = $_GET['url'] ?? null;
            if (!is_string($url) || $url === '') {
                $this->sendError('No URL provided', 400);
                return;
            }
            if (strlen($url) > self::MAX_URL_LENGTH) {
                $this->sendError('URL too long', 414);
                return;
            }

            $user = KPTV_User::get_current_user();
            if (!$user) {
                $this->sendError('Authentication required', 401);
                return;
            }

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $this->loadAllowedOrigins((int)$user->id);

            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                $origin = $this->parseOrigin($url);
                if (!$origin || !isset($this->allowedOrigins[$origin['url']])) {
                    $this->sendError('Stream destination not allowed', 403);
                    return;
                }

                $addresses = $this->resolvePublicAddresses($origin['host']);
                if (!$addresses) {
                    $this->sendError('Stream destination not allowed', 403);
                    return;
                }

                $redirect = $this->transfer($url, $origin, $addresses, $method === 'HEAD');
                if ($redirect === null) {
                    return;
                }

                $next = $this->parseOrigin($redirect);
                if ($origin['scheme'] === 'https' && ($next['scheme'] ?? '') !== 'https') {
                    $this->sendError('Stream redirect not allowed', 403);
                    return;
                }
                $url = $redirect;
            }

            $this->sendError('Too many stream redirects', 502);
        } catch (\Throwable $error) {
            \KPT\Logger::error('Stream proxy request failed');
            if (!headers_sent()) {
                $this->sendError('Proxy error', 502);
            }
        }
    }

    private function loadAllowedOrigins(int $userId): void
    {
        foreach ((array)(KPTV::get_setting('proxy')?->allowed_domains ?? []) as $entry) {
            if (!is_string($entry)) {
                continue;
            }

            $urls = str_contains($entry, '://') ? [$entry] : ['https://' . $entry, 'http://' . $entry];
            foreach ($urls as $url) {
                $origin = $this->parseOrigin($url);
                if ($origin) {
                    $this->allowedOrigins[$origin['url']] = true;
                }
            }
        }

        $db = new \KPT\Database(KPTV::get_setting('database'));
        $providers = $db->query('CALL ListOwnedProviderOrigins(?)')
            ->bind([$userId])
            ->many()
            ->fetch();

        foreach ($providers ?: [] as $provider) {
            $origin = $this->parseOrigin($provider->sp_domain);
            if ($origin) {
                $this->allowedOrigins[$origin['url']] = true;
            }
        }
    }

    /** @return array{url: string, scheme: string, host: string, port: int}|null */
    private function parseOrigin(string $url): ?array
    {
        if (strlen($url) > self::MAX_URL_LENGTH || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower(trim($parts['host'] ?? '', '[]'));
        $ip = filter_var($host, FILTER_VALIDATE_IP);
        if (!$ip && (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !preg_match('/\.[a-z][a-z0-9-]*\z/', $host))) {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
        return ['url' => "{$scheme}://{$authority}:{$port}", 'scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    private function resolvePublicAddresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $addresses = [$host];
        } else {
            $records = dns_get_record($host, DNS_A | DNS_AAAA);
            $addresses = array_merge(array_column($records ?: [], 'ip'), array_column($records ?: [], 'ipv6'));
        }

        // Use only globally routed addresses. Exclude IPv6 translation ranges as well.
        return array_values(array_unique(array_filter($addresses, static function (string $ip): bool {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return false;
            }

            $binary = inet_pton($ip);
            return strlen($binary) === 4 || ((ord($binary[0]) & 0xe0) === 0x20 && !str_starts_with($binary, "\x20\x02"));
        })));
    }

    /** Return the next URL only when the upstream response is a redirect. */
    private function transfer(string $url, array $origin, array $addresses, bool $head): ?string
    {
        $extension = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
        $playlist = $extension === 'm3u8';
        $fallbackType = $extension === 'ts' ? 'video/mp2t' : 'application/octet-stream';
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        $headers = [];
        if (!$playlist && is_string($range) && preg_match('/\Abytes=\d*-\d*(,\d*-\d*)*\z/', $range)) {
            $headers[] = 'Range: ' . $range;
        }

        $responseStatus = 0;
        $responseHeaders = [];
        $body = '';
        $started = false;
        $tooLarge = false;
        $startedAt = hrtime(true);
        $ch = curl_init($url);
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_ENCODING => 'identity',
            CURLOPT_TIMEOUT => $playlist ? 12 : 0,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 15,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => static function () use (&$playlist, $startedAt): int {
                return (int)(connection_aborted() || ($playlist && hrtime(true) - $startedAt > 12_000_000_000));
            },
            CURLOPT_BUFFERSIZE => 4096,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_NOBODY => $head,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseStatus, &$responseHeaders): int {
                if (preg_match('~\AHTTP/\S+\s+(\d{3})~', $line, $match)) {
                    $responseStatus = (int)$match[1];
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (
                &$responseStatus, &$responseHeaders, &$playlist, &$body, &$started, &$tooLarge, $fallbackType
            ): int {
                $playlist = $playlist || $this->isPlaylistType($responseHeaders['content-type'] ?? '');
                if ($responseStatus < 200 || $responseStatus >= 300 || connection_aborted()
                    || ($responseStatus === 206 && ($playlist || $this->hasContentEncoding($responseHeaders)))) {
                    return 0;
                }

                $length = strlen($chunk);
                if (!$started && !$playlist && $responseStatus === 200) {
                    // Hold enough bytes to recognize an extensionless playlist with or without a BOM.
                    $chunk = $body . $chunk;
                    $body = '';
                    if (strlen($chunk) < 10) {
                        $body = $chunk;
                        return $length;
                    }
                    $playlist = str_starts_with($chunk, '#EXTM3U') || str_starts_with($chunk, "\xEF\xBB\xBF#EXTM3U");
                }

                if ($playlist) {
                    if (strlen($body) + strlen($chunk) > self::MAX_PLAYLIST_SIZE) {
                        $tooLarge = true;
                        return 0;
                    }
                    $body .= $chunk;
                } else {
                    if (!$started) {
                        $this->sendStreamHeaders($responseStatus, $responseHeaders, $fallbackType);
                        $started = true;
                        if (ob_get_level() > 0) {
                            ob_flush();
                        }
                    }
                    echo $chunk;
                    if (ob_get_level() > 0) {
                        ob_flush();
                    }
                    flush();
                }

                return $length;
            },
        ];

        if (!filter_var($origin['host'], FILTER_VALIDATE_IP)) {
            $pinned = array_map(static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip, $addresses);
            $options[CURLOPT_RESOLVE] = [sprintf('%s:%d:%s', $origin['host'], $origin['port'], implode(',', $pinned))];
        }

        if (!curl_setopt_array($ch, $options)) {
            throw new \RuntimeException('Could not configure proxy transfer');
        }

        curl_exec($ch);
        $error = curl_errno($ch);
        $redirect = curl_getinfo($ch, CURLINFO_REDIRECT_URL);

        if (in_array($responseStatus, self::REDIRECT_STATUSES, true) && is_string($redirect) && $redirect !== '') {
            return $redirect;
        }
        if ($started || connection_aborted()) {
            return null;
        }
        if ($responseStatus === 416 && isset($responseHeaders['content-range'])) {
            $this->sendHeaders();
            http_response_code(416);
            header('Content-Range: ' . $responseHeaders['content-range']);
            return null;
        }
        $playlist = $playlist || $this->isPlaylistType($responseHeaders['content-type'] ?? '');
        if ($responseStatus === 206 && $playlist) {
            $this->sendError('Upstream returned a partial playlist', 502);
            return null;
        }
        if ($error !== CURLE_OK || $responseStatus < 200 || $responseStatus >= 300
            || ($responseStatus === 206 && $this->hasContentEncoding($responseHeaders))) {
            $this->sendError($tooLarge ? 'Playlist too large' : 'Could not load stream', 502);
            return null;
        }

        if ($playlist) {
            $this->sendHeaders();
            http_response_code($responseStatus);
            header('Content-Type: application/vnd.apple.mpegurl');
            if (!$head) {
                echo $this->processPlaylist($body, $url, $origin['url']);
            }
        } else {
            $this->sendStreamHeaders($responseStatus, $responseHeaders, $fallbackType);
            if (!$head) {
                echo $body;
            }
        }

        return null;
    }

    private function hasContentEncoding(array $headers): bool
    {
        $encoding = strtolower($headers['content-encoding'] ?? '');
        return $encoding !== '' && $encoding !== 'identity';
    }

    private function isPlaylistType(string $type): bool
    {
        return in_array(strtolower(trim(explode(';', $type, 2)[0])), [
            'application/vnd.apple.mpegurl', 'application/x-mpegurl', 'audio/mpegurl', 'audio/x-mpegurl',
        ], true);
    }

    private function processPlaylist(string $content, string $url, string $origin): string
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        $path = parse_url($url, PHP_URL_PATH) ?: '/';
        $pathBase = substr($path, 0, strrpos($path, '/') + 1);
        $scheme = parse_url($url, PHP_URL_SCHEME);

        $proxyUrl = static function (string $uri) use ($origin, $scheme, $path, $pathBase): string {
            if (str_starts_with($uri, '//')) {
                $uri = $scheme . ':' . $uri;
            } elseif (str_starts_with($uri, '/')) {
                $uri = $origin . $uri;
            } elseif (str_starts_with($uri, '?')) {
                $uri = $origin . $path . $uri;
            } elseif (!preg_match('/\A[a-z][a-z0-9+.-]*:/i', $uri)) {
                $uri = $origin . $pathBase . $uri;
            }

            return preg_match('~\Ahttps?://~i', $uri) ? '/proxy/stream?url=' . rawurlencode($uri) : $uri;
        };

        $lines = explode("\n", $content);
        foreach ($lines as &$line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $line = str_starts_with($line, '#')
                ? preg_replace_callback('/\bURI="([^"]+)"/', static fn (array $match): string => 'URI="' . $proxyUrl($match[1]) . '"', $line)
                : $proxyUrl($line);
        }

        return implode("\n", $lines);
    }

    private function sendStreamHeaders(int $status, array $headers, string $fallbackType): void
    {
        $this->sendHeaders();
        http_response_code($status);

        $type = $headers['content-type'] ?? '';
        $multipartBoundary = <<<'REGEX'
~\Amultipart/byteranges[ \t]*;[ \t]*boundary=(?:[a-z0-9'+_.-]{1,70}|"[a-z0-9'()+_,./:=? -]{0,69}[a-z0-9'()+_,./:=?-]")\z~i
REGEX;
        $multipart = $status === 206 && preg_match($multipartBoundary, $type) === 1;
        if (!$multipart && !preg_match('~\A(?:audio|video)/[a-z0-9.+-]+\z~i', $type)) {
            $type = $fallbackType;
        }
        header('Content-Type: ' . $type);

        if (!$this->hasContentEncoding($headers)) {
            $forwarded = ['content-length', 'content-range', 'accept-ranges', 'etag', 'last-modified'];
        } else {
            // cURL decoded the response, so the encoded length, ranges, and ETag no longer apply.
            $forwarded = ['last-modified'];
        }

        foreach ($forwarded as $name) {
            if (isset($headers[$name]) && (!$multipart || $name !== 'content-range')) {
                header($name . ': ' . $headers[$name]);
            }
        }
    }

    private function sendHeaders(): void
    {
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $app = $this->parseOrigin(KPTV_URI);
        if ($app && is_string($requestOrigin)) {
            $defaultPort = $app['scheme'] === 'https' ? 443 : 80;
            $origin = $app['port'] === $defaultPort ? substr($app['url'], 0, -strlen(':' . $defaultPort)) : $app['url'];
            if ($requestOrigin === $origin) {
                header('Access-Control-Allow-Origin: ' . $origin);
            }
        }
        header('Access-Control-Allow-Methods: GET, HEAD, OPTIONS');
        header('Access-Control-Allow-Headers: Range, Origin, Content-Type, Accept');
        header('Access-Control-Expose-Headers: Content-Length, Content-Range');
    }

    private function sendError(string $message, int $status): void
    {
        $this->sendHeaders();
        http_response_code($status);
        header('Content-Type: text/plain');
        echo $message;
    }
}
