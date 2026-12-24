<?php

declare(strict_types=1);

namespace Kptv\IptvSync\Parsers;

class M3UProvider extends BaseProvider
{
    public function fetchStreams(?int $type = null): array
    {
        // the playlist parser has live, 24/7 and VOD rows, with no series catalog
        if ($type === 10) {
            return [];
        }

        $content = $this->makeRequest($this->domain);

        if (!preg_match('/\A(?:\xEF\xBB\xBF)?\s*#EXTM3U(?:\s|$)/', $content)) {
            throw new \RuntimeException('Invalid M3U playlist header');
        }

        $streams = $this->parseM3u($content, $type);
        return $streams;
    }

    private function parseM3u(string $content, ?int $type): array
    {
        $streams = [];
        $pending = null;
        $size = strlen($content);

        $offset = str_starts_with($content, "\xEF\xBB\xBF") ? 3 : 0;
        for (; $offset < $size;) {
            $length = strcspn($content, "\r\n", $offset);
            $line = trim(substr($content, $offset, $length));
            $offset += $length;
            if ($offset < $size) {
                $offset += strspn($content, "\r\n", $offset);
            }

            if (str_starts_with($line, '#EXTINF:')) {
                if ($pending !== null) {
                    throw new \RuntimeException('M3U playlist entry is missing its stream URL');
                }

                $pending = $this->parseExtinfLine($line);
                continue;
            }

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if ($pending === null) {
                throw new \RuntimeException('M3U playlist contains a stream URL without EXTINF metadata');
            }

            $url = parse_url($line);
            if ($pending['name'] === '' || !isset($url['scheme'], $url['host'])
                || !preg_match('/\A(?:https?|rtmps?|rmmps|rtsp|srt)\z/i', $url['scheme'])
                || preg_match('/[\x00-\x20\x7f]/', $line)) {
                throw new \RuntimeException('M3U playlist contains an incomplete stream entry');
            }

            $streamType = $this->determineStreamType($line, $pending);
            // 24/7 entries are part of the live batch.
            $batchType = $streamType === 5 ? 0 : $streamType;
            if ($type === null || $type === $batchType) {
                $streams[] = [
                    's_type_id' => $streamType,
                    's_orig_name' => $pending['name'],
                    's_name' => $pending['title'],
                    's_stream_uri' => $line,
                    's_tvg_id' => $pending['tvg_id'],
                    's_tvg_group' => $pending['group'],
                    's_tvg_logo' => $pending['logo'],
                    's_extras' => null,
                ];
            }
            $pending = null;
        }

        if ($pending !== null) {
            throw new \RuntimeException('M3U playlist entry is missing its stream URL');
        }

        return $streams;
    }

    private function parseExtinfLine(string $line): array
    {
        $metadata = substr($line, strlen('#EXTINF:'));
        $separator = $this->findTitleSeparator($metadata);
        $attributes = $separator === null ? $metadata : substr($metadata, 0, $separator);
        $title = $separator === null ? '' : trim(substr($metadata, $separator + 1));

        $pattern = <<<'REGEX'
~(?:^|\s)([a-z0-9_-]+)\s*=\s*(?:"((?:\\.|[^"\\])*)"|'((?:\\.|[^'\\])*)'|([^\s"']+))~i
REGEX;
        preg_match_all($pattern, $attributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        $values = [];
        foreach ($matches as [, $name, $doubleQuoted, $singleQuoted, $bare]) {
            if ($doubleQuoted !== null) {
                $value = strtr($doubleQuoted, ['\\"' => '"', '\\\\' => '\\']);
            } elseif ($singleQuoted !== null) {
                $value = strtr($singleQuoted, ["\\'" => "'", '\\\\' => '\\']);
            } else {
                $value = $bare;
            }

            $values[strtolower($name)] ??= $value;
        }

        // Keep tvg-name as the provider identity used by sync and its existing filters.
        $name = trim($values['tvg-name'] ?? '');

        return [
            'name' => $name !== '' ? $name : $title,
            'title' => $title !== '' ? $title : $name,
            'tvg_id' => ($values['tvg-id'] ?? '') !== '' ? $values['tvg-id'] : null,
            'group' => ($values['group-title'] ?? '') !== '' ? $values['group-title'] : null,
            'logo' => ($values['tvg-logo'] ?? '') !== '' ? $values['tvg-logo'] : null,
        ];
    }

    private function findTitleSeparator(string $metadata): ?int
    {
        $quote = null;
        $previous = '';
        $length = strlen($metadata);

        for ($index = 0; $index < $length; $index++) {
            $character = $metadata[$index];
            if ($quote !== null) {
                if ($character === '\\' && $index + 1 < $length) {
                    $index++;
                } elseif ($character === $quote) {
                    $quote = null;
                    $previous = $character;
                }
                continue;
            }

            if ($character === ',') {
                return $index;
            }

            if ($previous === '=' && ($character === '"' || $character === "'")) {
                $quote = $character;
            }
            if (!ctype_space($character)) {
                $previous = $character;
            }
        }

        if ($quote !== null) {
            throw new \RuntimeException('M3U playlist contains an unterminated attribute');
        }

        return null;
    }

    private function determineStreamType(string $url, array $info): int
    {
        $groupLower = strtolower($info['group'] ?? '');

        // Direct-play series belong with 24/7 streams, even if their URL looks like VOD.
        if (
            str_contains($groupLower, 'series')
            || str_contains($groupLower, '24/7')
            || str_contains($info['name'], '24/7')
        ) {
            return 5;
        }

        $path = strtolower((string)parse_url($url, PHP_URL_PATH));
        if (str_contains($path, '/movie/') || str_contains($path, '/vod/')
            || preg_match('/(?<![a-z0-9])(?:vod|movies?)(?![a-z0-9])/', $groupLower)
        ) {
            return 4;
        }

        return 0; // Live
    }
}
