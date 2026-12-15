<?php

declare(strict_types=1);

namespace Noxem\Integration;

use Noxem\EventFactory;
use Noxem\Hub;

/**
 * Captura automática:
 * - `set_exception_handler`: exceções não tratadas (o handler anterior continua sendo chamado;
 *   sem ele, a exceção volta para o PHP, que mostra o erro como sempre);
 * - `set_error_handler`: avisos e notices viram trilha; os tipos de `error_types` viram eventos.
 *   O tratamento padrão do PHP continua acontecendo;
 * - `register_shutdown_function`: erros fatais (`error_get_last()`) e o envio no fim do script.
 */
final class ErrorHandler
{
    private const FATAL = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;

    private static ?self $instance = null;

    /** @var callable|null */
    private $previousExceptionHandler = null;
    /** @var callable|null */
    private $previousErrorHandler = null;
    private ?string $reserved = null;
    /** Mensagem da exceção que já foi enviada, para o shutdown não enviá-la de novo. */
    private ?string $uncaughtMessage = null;

    public static function register(): self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }
        $handler = self::$instance = new self();
        // Reserva memória para conseguir enviar um erro de falta de memória.
        $handler->reserved = str_repeat(' ', 32 * 1024);
        $handler->previousExceptionHandler = set_exception_handler([$handler, 'handleException']);
        $handler->previousErrorHandler = set_error_handler([$handler, 'handleError']);
        register_shutdown_function([$handler, 'handleShutdown']);

        return $handler;
    }

    public function handleException(\Throwable $error): void
    {
        $hub = Hub::getCurrent();
        $hub->captureException($error, ['handled' => false, 'mechanism' => 'uncaught', 'level' => 'fatal']);
        $hub->flush();
        $previous = $this->previousExceptionHandler;
        if ($previous !== null) {
            $previous($error);
            return;
        }
        // Sem handler anterior: devolve a exceção ao PHP, que mostra "Uncaught ..." e sai com 255.
        $this->uncaughtMessage = $error->getMessage();
        set_exception_handler(null);
        throw $error;
    }

    public function handleError(int $type, string $message, string $file = '', int $line = 0): bool
    {
        try {
            if (!(error_reporting() & $type)) {
                // silenciado com @: só a trilha
                $this->breadcrumb($type, $message, $file, $line);
            } else {
                $hub = Hub::getCurrent();
                $types = $hub->getClient()?->getOptions()->errorTypes ?? 0;
                if ($types & $type) {
                    $factory = $hub->getClient()?->getEventFactory();
                    if ($factory !== null) {
                        $frames = $factory->stackTrace()->fromTrace(array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 1), $file, $line);
                        $hub->captureEvent([
                            'level' => 'error',
                            'exceptions' => [[
                                'type' => EventFactory::errorName($type),
                                'value' => EventFactory::truncate($message),
                                'handled' => false,
                                'mechanism' => 'error_handler',
                                'frames' => $frames,
                            ]],
                        ]);
                    }
                } else {
                    $this->breadcrumb($type, $message, $file, $line);
                }
            }
        } catch (\Throwable) {
            // ignora
        }
        $previous = $this->previousErrorHandler;
        if ($previous !== null) {
            return (bool) $previous($type, $message, $file, $line);
        }
        return false; // o PHP segue com o tratamento padrão (log, exibição)
    }

    public function handleShutdown(): void
    {
        $this->reserved = null;
        try {
            $error = error_get_last();
            if ($error !== null && str_starts_with((string) $error['message'], 'Allowed memory size')) {
                self::raiseMemoryLimit();
            }
            $hub = Hub::getCurrent();
            if ($error !== null && ($error['type'] & self::FATAL)
                && !($this->uncaughtMessage !== null && str_starts_with((string) $error['message'], 'Uncaught '))) {
                $factory = $hub->getClient()?->getEventFactory();
                if ($factory !== null) {
                    $hub->captureEvent($factory->fromFatal($error));
                }
            }
            if (function_exists('fastcgi_finish_request') && PHP_SAPI === 'fpm-fcgi') {
                @fastcgi_finish_request();
            }
            $hub->flush();
        } catch (\Throwable) {
            // ignora
        }
    }

    /** Depois de faltar memória, dá 5 MiB a mais para montar e enviar o evento. */
    private static function raiseMemoryLimit(): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return;
        }
        $bytes = (int) $limit;
        $unit = strtolower(substr($limit, -1));
        $bytes *= match ($unit) { 'g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10, default => 1 };
        @ini_set('memory_limit', (string) ($bytes + 5 * 1024 * 1024));
    }

    private function breadcrumb(int $type, string $message, string $file, int $line): void
    {
        $level = match (true) {
            (bool) ($type & (E_WARNING | E_USER_WARNING | E_CORE_WARNING | E_COMPILE_WARNING)) => 'warning',
            (bool) ($type & (E_DEPRECATED | E_USER_DEPRECATED | E_NOTICE | E_USER_NOTICE)) => 'info',
            default => 'error',
        };
        Hub::getCurrent()->addBreadcrumb([
            'category' => 'php',
            'level' => $level,
            'message' => EventFactory::errorName($type) . ': ' . $message,
            'data' => ['file' => $file, 'line' => $line],
        ]);
    }
}
