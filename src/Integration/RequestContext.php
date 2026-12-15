<?php

declare(strict_types=1);

namespace Noxem\Integration;

use Noxem\Options;

/** Requisição atual a partir de `$_SERVER`: método, endereço sem query e cabeçalhos sem segredos. */
final class RequestContext
{
    /** Cabeçalhos que nunca saem do servidor. */
    public const SENSITIVE_HEADERS = ['cookie', 'authorization', 'proxy-authorization', 'x-api-key', 'x-auth-token', 'x-csrf-token', 'x-xsrf-token', 'set-cookie'];

    /** @param array<string, mixed> $server */
    public static function fromServer(array $server, Options $options): ?array
    {
        if (!isset($server['REQUEST_METHOD'])) {
            return null;
        }
        $https = !empty($server['HTTPS']) && strtolower((string) $server['HTTPS']) !== 'off';
        $scheme = $https || (($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        $host = (string) ($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? 'localhost');
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        $path = explode('?', $uri, 2)[0];
        $request = [
            'method' => strtoupper((string) $server['REQUEST_METHOD']),
            'url' => $scheme . '://' . $host . $path,
        ];
        if ($options->sendDefaultPii && isset(explode('?', $uri, 2)[1])) {
            $request['queryString'] = explode('?', $uri, 2)[1];
        }
        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', '-', strtolower(substr($key, 5)));
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = str_replace('_', '-', strtolower($key));
            } else {
                continue;
            }
            if (in_array($name, self::SENSITIVE_HEADERS, true)) {
                continue;
            }
            if (!$options->sendDefaultPii && in_array($name, ['x-forwarded-for', 'x-real-ip', 'forwarded'], true)) {
                continue;
            }
            $headers[ucwords($name, '-')] = substr((string) $value, 0, 1000);
        }
        if ($headers !== []) {
            $request['headers'] = $headers;
        }
        return $request;
    }

    public static function clientIp(array $server): ?string
    {
        $ip = $server['REMOTE_ADDR'] ?? null;
        return is_string($ip) && $ip !== '' ? $ip : null;
    }
}
