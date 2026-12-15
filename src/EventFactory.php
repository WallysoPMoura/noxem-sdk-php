<?php

declare(strict_types=1);

namespace Noxem;

/** Monta eventos do protocolo v1 a partir de exceções e mensagens. */
final class EventFactory
{
    public const MAX_EXCEPTIONS = 10;
    private const MAX_VALUE = 8192;

    private StackTrace $stack;

    public function __construct(private Options $options)
    {
        $this->stack = new StackTrace($options);
    }

    public function stackTrace(): StackTrace
    {
        return $this->stack;
    }

    /** @return array<string, mixed> */
    public function fromThrowable(\Throwable $error, bool $handled, string $mechanism): array
    {
        $chain = [];
        $seen = [];
        for ($e = $error; $e !== null && count($chain) < self::MAX_EXCEPTIONS; $e = $e->getPrevious()) {
            $id = spl_object_id($e);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;
            $chain[] = $e;
        }
        $exceptions = [];
        // do mais antigo (causa) para o mais recente
        foreach (array_reverse($chain) as $e) {
            $exception = [
                'type' => $e::class,
                'value' => self::truncate($e->getMessage()),
                'handled' => $handled,
                'mechanism' => $mechanism,
                'frames' => $this->stack->fromTrace($e->getTrace(), $e->getFile(), $e->getLine()),
            ];
            if ($exception['value'] === '') {
                unset($exception['value']);
            }
            $exceptions[] = $exception;
        }

        return ['level' => 'error', 'exceptions' => $exceptions];
    }

    /** Erro fatal visto no fim do script (sem pilha, só arquivo e linha). */
    public function fromFatal(array $error): array
    {
        $type = self::errorName((int) ($error['type'] ?? E_ERROR));
        $frame = $this->stack->frame((string) ($error['file'] ?? ''), (int) ($error['line'] ?? 0), null);

        return [
            'level' => 'fatal',
            'exceptions' => [[
                'type' => $type,
                'value' => self::truncate((string) ($error['message'] ?? '')),
                'handled' => false,
                'mechanism' => 'shutdown',
                'frames' => [$frame],
            ]],
        ];
    }

    /** @return array<string, mixed> */
    public function fromMessage(string $message, string $level): array
    {
        return ['level' => $level, 'message' => ['formatted' => self::truncate($message)]];
    }

    public static function truncate(string $text, int $max = self::MAX_VALUE): string
    {
        return strlen($text) > $max ? substr($text, 0, $max) . '…' : $text;
    }

    public static function errorName(int $type): string
    {
        return match ($type) {
            E_ERROR => 'E_ERROR',
            E_WARNING => 'E_WARNING',
            E_PARSE => 'E_PARSE',
            E_NOTICE => 'E_NOTICE',
            E_CORE_ERROR => 'E_CORE_ERROR',
            E_CORE_WARNING => 'E_CORE_WARNING',
            E_COMPILE_ERROR => 'E_COMPILE_ERROR',
            E_COMPILE_WARNING => 'E_COMPILE_WARNING',
            E_USER_ERROR => 'E_USER_ERROR',
            E_USER_WARNING => 'E_USER_WARNING',
            E_USER_NOTICE => 'E_USER_NOTICE',
            E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
            E_DEPRECATED => 'E_DEPRECATED',
            E_USER_DEPRECATED => 'E_USER_DEPRECATED',
            default => 'E_UNKNOWN',
        };
    }
}
