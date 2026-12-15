<?php

declare(strict_types=1);

namespace Noxem;

use Noxem\Transport\CurlTransport;
use Noxem\Transport\StreamTransport;
use Noxem\Transport\TransportInterface;

/**
 * Monta, filtra e guarda os eventos durante a requisição; envia tudo em `flush()`, que o SDK
 * chama no fim do script (depois de `fastcgi_finish_request()` no PHP-FPM).
 */
final class Client
{
    public const VERSION = '0.1.0';
    /** Eventos guardados antes do envio; acima disso, o mais antigo sai. */
    public const MAX_PENDING = 100;

    private ?Dsn $dsn;
    private ?TransportInterface $transport = null;
    private EventFactory $factory;
    private bool $enabled;
    /** @var list<array<string, mixed>> */
    private array $pending = [];
    /** @var array<string, float> */
    private array $recent = [];

    public function __construct(private Options $options)
    {
        $this->dsn = Dsn::parse($options->dsn);
        if ($options->dsn !== null && $options->dsn !== '' && $this->dsn === null) {
            @error_log('[noxem] DSN inválido; o SDK ficou desligado.');
        }
        $this->enabled = $options->enabled && $this->dsn !== null;
        if ($this->enabled && $this->dsn !== null) {
            $this->transport = $options->transport
                ?? (function_exists('curl_init')
                    ? new CurlTransport($this->dsn, $options->httpTimeout)
                    : new StreamTransport($this->dsn, $options->httpTimeout));
        }
        $this->factory = new EventFactory($options);
    }

    public function getOptions(): Options
    {
        return $this->options;
    }

    public function getDsn(): ?Dsn
    {
        return $this->dsn;
    }

    public function getTransport(): ?TransportInterface
    {
        return $this->transport;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getEventFactory(): EventFactory
    {
        return $this->factory;
    }

    /** @param array<string, mixed> $hint `handled`, `mechanism` e o contexto da captura (`tags`, `extra`, `contexts`, `user`, `level`, `fingerprint`) */
    public function captureException(\Throwable $error, Scope $scope, array $hint = []): ?string
    {
        try {
            $partial = $this->factory->fromThrowable($error, (bool) ($hint['handled'] ?? true), (string) ($hint['mechanism'] ?? 'generic'));
            return $this->captureEvent($partial, $scope, $hint);
        } catch (\Throwable) {
            return null;
        }
    }

    public function captureMessage(string $message, string $level, Scope $scope, array $hint = []): ?string
    {
        try {
            return $this->captureEvent($this->factory->fromMessage($message, $level), $scope, $hint);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $partial */
    public function captureEvent(array $partial, Scope $scope, array $hint = []): ?string
    {
        if (!$this->enabled) {
            return null;
        }
        try {
            $o = $this->options;
            $event = array_merge([
                'id' => bin2hex(random_bytes(16)),
                'timestamp' => round(microtime(true), 3),
                'platform' => 'php',
                'environment' => $o->environment,
            ], $o->release !== null ? ['release' => $o->release] : [], $o->serverName !== null ? ['serverName' => $o->serverName] : [], $partial);
            $event = $scope->applyToEvent($event);
            $event = self::applyHint($event, $hint);
            $event['contexts'] = array_merge([
                'runtime' => ['name' => 'php', 'version' => PHP_VERSION],
                'os' => ['name' => PHP_OS_FAMILY, 'version' => php_uname('r')],
            ], $event['contexts'] ?? []);
            if ($o->sendDefaultPii && isset($event['user']) && !isset($event['user']['ipAddress'])) {
                $event['user']['ipAddress'] = '{{auto}}';
            }
            $event = self::prune($event);
            if ($this->isDuplicate($event)) {
                return null;
            }
            if ($o->sampleRate < 1.0 && (mt_rand() / mt_getrandmax()) >= $o->sampleRate) {
                return null;
            }
            if (is_callable($o->beforeSend)) {
                $original = $event;
                try {
                    $result = ($o->beforeSend)($event);
                    if ($result === null) {
                        return null;
                    }
                    $event = is_array($result) && isset($result['id']) ? $result : $original;
                } catch (\Throwable) {
                    $event = $original;
                }
            }
            $this->pending[] = $event;
            if (count($this->pending) > self::MAX_PENDING) {
                array_shift($this->pending);
            }
            return (string) $event['id'];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Envia o que está guardado. Nunca lança. */
    public function flush(): bool
    {
        if ($this->transport === null || $this->pending === []) {
            return true;
        }
        $events = $this->pending;
        $this->pending = [];
        try {
            $status = $this->transport->send($events, ['name' => $this->options->sdkName, 'version' => self::VERSION]);
            return $status >= 200 && $status < 300;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<array<string, mixed>> */
    public function pending(): array
    {
        return $this->pending;
    }

    private static function applyHint(array $event, array $hint): array
    {
        if (isset($hint['user']) && is_array($hint['user'])) {
            $event['user'] = array_merge($event['user'] ?? [], $hint['user']);
        }
        foreach (['tags', 'extra', 'contexts'] as $key) {
            if (isset($hint[$key]) && is_array($hint[$key])) {
                $event[$key] = array_merge($event[$key] ?? [], $hint[$key]);
            }
        }
        if (isset($hint['tags']) && is_array($hint['tags'])) {
            $event['tags'] = array_map('strval', $event['tags']);
        }
        if (isset($hint['level'])) {
            $event['level'] = (string) $hint['level'];
        }
        if (isset($hint['fingerprint']) && is_array($hint['fingerprint'])) {
            $event['fingerprint'] = array_map('strval', array_values($hint['fingerprint']));
        }
        return $event;
    }

    private static function prune(array $event): array
    {
        foreach (['tags', 'extra', 'contexts', 'user'] as $key) {
            if (array_key_exists($key, $event) && (!is_array($event[$key]) || $event[$key] === [])) {
                unset($event[$key]);
            }
        }
        // objetos JSON, não listas
        foreach (['tags', 'extra', 'contexts', 'user'] as $key) {
            if (isset($event[$key]) && array_is_list($event[$key])) {
                $event[$key] = (object) $event[$key];
            }
        }
        return $event;
    }

    private function isDuplicate(array $event): bool
    {
        $now = microtime(true);
        foreach ($this->recent as $key => $at) {
            if ($now - $at >= 1.0) {
                unset($this->recent[$key]);
            }
        }
        $last = $event['exceptions'][count($event['exceptions'] ?? []) - 1] ?? null;
        $frame = $last['frames'][count($last['frames'] ?? []) - 1] ?? null;
        $key = sha1(json_encode([
            $last['type'] ?? null,
            $last['value'] ?? ($event['message']['formatted'] ?? null),
            $frame['absPath'] ?? null,
            $frame['lineno'] ?? null,
        ]) ?: '');
        if (isset($this->recent[$key])) {
            return true;
        }
        $this->recent[$key] = $now;
        return false;
    }
}
