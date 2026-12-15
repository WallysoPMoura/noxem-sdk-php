<?php

declare(strict_types=1);

namespace Noxem;

/** `https://<chave>@<host>/<número>`, a mesma regra da API e do SDK JavaScript. */
final class Dsn
{
    private function __construct(
        public readonly string $publicKey,
        public readonly int $projectNumber,
        public readonly string $origin,
    ) {
    }

    public static function parse(?string $dsn): ?self
    {
        if ($dsn === null || trim($dsn) === '') {
            return null;
        }
        $parts = parse_url(trim($dsn));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['user'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && $scheme !== 'http') {
            return null;
        }
        if (!preg_match('/^[0-9a-f]{32}$/i', $parts['user']) || isset($parts['pass'])) {
            return null;
        }
        if (!preg_match('#^/(\d{1,12})/?$#', $parts['path'] ?? '', $m)) {
            return null;
        }
        $number = (int) $m[1];
        if ($number <= 0) {
            return null;
        }
        $origin = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return new self(strtolower($parts['user']), $number, $origin);
    }

    public function eventsUrl(): string
    {
        return $this->origin . '/api/ingest/v1/' . $this->projectNumber . '/events';
    }
}
