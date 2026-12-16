<?php

declare(strict_types=1);

namespace Kptv\IptvSync;

class CurlClient
{
    private const MAX_REQUESTS = 2;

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
                $ch = $this->buildHandle($url, $headers);

                $body  = curl_exec($ch);
                $errno = curl_errno($ch);
                $error = curl_error($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
            } finally {
                fclose($slot);
            }

            if ($body !== false && $errno === 0) {
                // Treat 4xx/5xx as fatal — no retry will help auth errors
                if ($httpCode >= 400) {
                    throw new \RuntimeException(
                        "HTTP {$httpCode} response — {$url}"
                    );
                }
                return $body;
            }

            $attempt++;
            if ($attempt >= $this->maxRetries) {
                throw new \RuntimeException(
                    "curl failed after {$this->maxRetries} attempts [{$errno}]: {$error} — {$url}"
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
     * @return array<int|string, array{body: string, status: int, result: int}>
     */
    public function getMulti(array $urls, array $headers = []): array
    {
        $results = [];
        $pending = $urls;
        $active  = [];   // key => curl handle
        $slots   = [];   // key => request slot lock
        $multi   = curl_multi_init();

        $addNext = function () use (&$pending, &$active, &$slots, $multi, $headers): void {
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
                $ch  = $this->buildHandle($url, $headers);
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
                        'body' => (string)curl_multi_getcontent($done),
                        'status' => curl_getinfo($done, CURLINFO_HTTP_CODE),
                        'result' => $info['result'],
                    ];

                    curl_multi_remove_handle($multi, $done);
                    curl_close($done);
                    fclose($slots[$doneKey]);
                    unset($active[$doneKey], $slots[$doneKey]);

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

    private function buildHandle(string $url, array $extraHeaders = []): \CurlHandle
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            CURLOPT_HTTPHEADER     => array_merge(self::$defaultHeaders, $extraHeaders),
        ]);
        return $ch;
    }
}
