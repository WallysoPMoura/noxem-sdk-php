<?php

declare(strict_types=1);

namespace Noxem\Transport;

/** Para servidores sem a extensão cURL. */
final class StreamTransport extends HttpTransport
{
    protected function post(string $url, string $body, array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ],
        ]);
        $responseHeaders = [];
        $status = 0;
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            return [0, []];
        }
        $meta = stream_get_meta_data($stream);
        fclose($stream);
        foreach ($meta['wrapper_data'] ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m)) {
                $status = (int) $m[1];
                continue;
            }
            $parts = explode(':', (string) $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return [$status, $responseHeaders];
    }
}
