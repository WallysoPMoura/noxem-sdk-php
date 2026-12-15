<?php

declare(strict_types=1);

namespace Noxem\Transport;

use Noxem\Dsn;

/**
 * Regras do protocolo comuns aos transportes HTTP: 429 suspende os envios até o `Retry-After`
 * (guardado num arquivo temporário, para valer também nas próximas requisições do PHP-FPM);
 * 403 desliga o envio até o fim do processo e avisa uma vez.
 */
abstract class HttpTransport implements TransportInterface
{
    public const MAX_BATCH = 50;

    private bool $disabled = false;

    public function __construct(protected Dsn $dsn, protected float $timeout = 2.0)
    {
    }

    /** @return array{0: int, 1: array<string, string>} status e cabeçalhos em minúsculas */
    abstract protected function post(string $url, string $body, array $headers): array;

    public function send(array $events, array $sdk): int
    {
        if ($this->disabled || $events === [] || $this->suspended()) {
            return 0;
        }
        $status = 0;
        foreach (array_chunk($events, self::MAX_BATCH) as $batch) {
            $json = json_encode(
                ['sdk' => $sdk, 'events' => $batch],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
            if ($json === false) {
                continue;
            }
            $headers = ['Content-Type' => 'application/json', 'X-Noxem-Key' => $this->dsn->publicKey];
            if (function_exists('gzencode') && strlen($json) > 1024) {
                $gz = gzencode($json, 6);
                if ($gz !== false) {
                    $json = $gz;
                    $headers['Content-Encoding'] = 'gzip';
                }
            }
            try {
                [$status, $responseHeaders] = $this->post($this->dsn->eventsUrl(), $json, $headers);
            } catch (\Throwable) {
                $status = 0;
                $responseHeaders = [];
            }
            if ($status === 429) {
                $retry = (int) ($responseHeaders['retry-after'] ?? 0);
                $this->suspend($retry > 0 ? $retry : 60);
                break;
            }
            if ($status === 403) {
                $this->disabled = true;
                @error_log('[noxem] a chave do DSN foi recusada (403); o envio ficou desligado neste processo.');
                break;
            }
        }

        return $status;
    }

    private function suspensionFile(): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
            . 'noxem-' . $this->dsn->projectNumber . '-' . substr(sha1($this->dsn->publicKey . $this->dsn->origin), 0, 12) . '.suspend';
    }

    private function suspend(int $seconds): void
    {
        @file_put_contents($this->suspensionFile(), (string) (time() + min($seconds, 86400)), LOCK_EX);
    }

    public function suspended(): bool
    {
        $file = $this->suspensionFile();
        if (!is_file($file)) {
            return false;
        }
        $until = (int) @file_get_contents($file);
        if ($until > time()) {
            return true;
        }
        @unlink($file);
        return false;
    }

    /** Só para testes. */
    public function clearSuspension(): void
    {
        @unlink($this->suspensionFile());
    }
}
