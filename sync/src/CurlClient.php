<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

class CurlClient
{
    private const MAX_REQUESTS = 2;
    private const MAX_CATALOG_BYTES = 1024 * 1024 * 1024;
    private const MAX_EPISODE_RESPONSE_BYTES = 16 * 1024 * 1024;

    private int $cnxLimit;
    private int $maxRetries;
    private int $retryDelay;
    private int $connectTimeout;
    private int $timeout;

    private static array $defaultHeaders = [
        'Accept: */*',
        'Connection: keep-alive',
    ];

    public function __construct(
        int $cnxLimit      = 1,
        int $maxRetries    = 3,
        int $retryDelay    = 2,
        int $connectTimeout = 10,
        int $timeout       = 180
    ) {
        $this->cnxLimit       = min(self::MAX_REQUESTS, max(1, $cnxLimit));
        $this->maxRetries     = $maxRetries;
        $this->retryDelay     = $retryDelay;
        $this->connectTimeout = $connectTimeout;
        $this->timeout        = $timeout;
    }

    /**
     * Fetch a single URL. Returns response body as string.
     * Retries on connection/timeout errors.
     */
    public function get(string $url, array $headers = []): string
    {
        $attempt = 0;

        while (true) {
            $slot = $this->acquireRequestSlot(wait: true);
            try {
                [$ch, $response] = $this->buildHandle($url, $headers, self::MAX_CATALOG_BYTES);

                $completed = curl_exec($ch);
                $errno = curl_errno($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            } finally {
                unset($ch);
                fclose($slot);
            }

            if ($response->tooLarge) {
                throw new \RuntimeException('Provider catalog exceeds the 1 GiB response limit');
            }

            if ($completed !== false && $errno === CURLE_OK) {
                // reconciliation requires the complete response
                if ($httpCode < 200 || $httpCode >= 300 || $httpCode === 206) {
                    throw new \RuntimeException(
                        "Unexpected HTTP status {$httpCode}"
                    );
                }
                return $response->body;
            }

            $attempt++;
            if ($attempt >= $this->maxRetries) {
                throw new \RuntimeException(
                    "cURL failed after {$this->maxRetries} attempts [{$errno}]: " . curl_strerror($errno)
                );
            }

            $delay = in_array($errno, [CURLE_OPERATION_TIMEDOUT, CURLE_COULDNT_CONNECT], true)
                ? $this->retryDelay * $attempt
                : $this->retryDelay;

            sleep($delay);
        }
    }

    /**
     * Fetch multiple URLs in parallel, rolling window capped at $cnxLimit.
     * Returns array keyed by the same keys as $urls.
     *
     * @param  array<int|string, string> $urls
     * @return array<int|string, array{body: string, status: int, result: int, too_large: bool}>
     */
    public function getMulti(array $urls, array $headers = []): array
    {
        $results = [];
        $pending = $urls;
        $active  = [];   // key => curl handle
        $slots   = [];   // key => request slot lock
        $responses = []; // key => bounded response buffer
        $multi   = curl_multi_init();

        $addNext = function () use (&$pending, &$active, &$slots, &$responses, $multi, $headers): void {
            while (count($active) < $this->cnxLimit && !empty($pending)) {
                // Let active transfers make progress while another process has the remaining slot
                $slot = $this->acquireRequestSlot(wait: empty($active));
                if ($slot === null) {
                    break;
                }

                $key = array_key_first($pending);
                $slots[$key] = $slot;
                $url = $pending[$key];
                unset($pending[$key]);
                [$ch, $responses[$key]] = $this->buildHandle($url, $headers, self::MAX_EPISODE_RESPONSE_BYTES);
                if (curl_multi_add_handle($multi, $ch) !== CURLM_OK) {
                    throw new \RuntimeException('Could not start provider request');
                }
                $active[$key] = $ch;
            }
        };

        try {
            $addNext();

            do {
                $status = curl_multi_exec($multi, $running);
                if ($status > CURLM_OK) {
                    break;
                }

                while ($info = curl_multi_info_read($multi)) {
                    $done    = $info['handle'];
                    $doneKey = array_search($done, $active, true);

                    $results[$doneKey] = [
                        'body' => $info['result'] === CURLE_OK ? $responses[$doneKey]->body : '',
                        'too_large' => $responses[$doneKey]->tooLarge,
                        'status' => curl_getinfo($done, CURLINFO_HTTP_CODE),
                        'result' => $info['result'],
                    ];

                    curl_multi_remove_handle($multi, $done);
                    fclose($slots[$doneKey]);
                    unset($active[$doneKey], $slots[$doneKey], $responses[$doneKey], $done, $info);

                    $addNext();
                }

                if ($running) {
                    curl_multi_select($multi, 0.1);
                }
            } while ($running || !empty($active));
        } finally {
            foreach ($active as $handle) {
                curl_multi_remove_handle($multi, $handle);
            }
            curl_multi_close($multi);
            foreach ($slots as $slot) {
                fclose($slot);
            }
        }

        return $results;
    }

    /** @return resource|null */
    private function acquireRequestSlot(bool $wait)
    {
        // Share the slots across sync and connection checks for this installation
        $prefix = sys_get_temp_dir() . '/kptv-sync-' . hash('sha256', dirname(__DIR__, 2));

        do {
            for ($index = 0; $index < self::MAX_REQUESTS; $index++) {
                $lock = fopen("{$prefix}-{$index}.lock", 'c');
                if ($lock === false) {
                    throw new \RuntimeException('Could not open provider request slot');
                }

                if (flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    return $lock;
                }

                fclose($lock);
                if (!$wouldBlock) {
                    throw new \RuntimeException('Could not lock provider request slot');
                }
            }

            if ($wait) {
                usleep(50000);
            }
        } while ($wait);

        return null;
    }

    /**
     * @return array{\CurlHandle, object{body: string, tooLarge: bool}}
     */
    private function buildHandle(string $url, array $extraHeaders, int $maxBytes): array
    {
        $response = (object)['body' => '', 'tooLarge' => false];
        $ch = curl_init();
        if ($ch === false) {
            throw new \RuntimeException('Could not initialize provider request');
        }

        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_PROTOCOLS_STR  => 'http,https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'http,https',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            CURLOPT_HTTPHEADER     => array_merge(self::$defaultHeaders, $extraHeaders),
            CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use ($response): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $response->body = '';
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => static function (\CurlHandle $handle, string $chunk) use ($response, $maxBytes): int {
                $length = strlen($chunk);
                // Bound the decoded body even when the server omits Content-Length.
                if (strlen($response->body) + $length > $maxBytes) {
                    $response->tooLarge = true;
                    $response->body = '';
                    return 0;
                }

                $response->body .= $chunk;
                return $length;
            },
        ];
        if (!curl_setopt_array($ch, $options)) {
            throw new \RuntimeException('Could not configure provider request');
        }

        return [$ch, $response];
    }
}
