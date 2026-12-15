<?php

declare(strict_types=1);

namespace Noxem;

/** Monta os quadros do protocolo a partir de uma exceção do PHP, sem os argumentos das funções. */
final class StackTrace
{
    public const MAX_FRAMES = 100;
    private const MAX_FILES = 100;
    private const MAX_FILE_BYTES = 1048576;
    private const MAX_LINE = 200;

    /** @var array<string, list<string>|null> */
    private static array $files = [];

    public function __construct(private Options $options)
    {
    }

    /**
     * Quadros do chamador para o chamado (o último é onde a exceção nasceu).
     *
     * @param list<array<string, mixed>> $trace saída de `Throwable::getTrace()`
     * @return list<array<string, mixed>>
     */
    public function fromTrace(array $trace, string $file, int $line): array
    {
        // Cada linha (arquivo:linha) está dentro da função do elemento de mesmo índice do trace.
        $locations = [['file' => $file, 'line' => $line]];
        foreach ($trace as $element) {
            $locations[] = ['file' => $element['file'] ?? null, 'line' => $element['line'] ?? null];
        }
        $frames = [];
        foreach ($locations as $index => $location) {
            $element = $trace[$index] ?? null;
            $function = null;
            if ($element !== null && isset($element['function'])) {
                $function = isset($element['class'])
                    ? $element['class'] . ($element['type'] ?? '::') . $element['function']
                    : $element['function'];
            }
            if ($location['file'] === null) {
                continue; // chamada interna do PHP: sem arquivo
            }
            $frames[] = $this->frame((string) $location['file'], (int) $location['line'], $function);
            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }
        }

        return array_reverse($frames);
    }

    /** @return array<string, mixed> */
    public function frame(string $absPath, int $line, ?string $function): array
    {
        $frame = ['filename' => $this->relative($absPath), 'absPath' => $absPath, 'lineno' => $line];
        if ($function !== null && $function !== '' && !str_starts_with($function, '{closure')) {
            $frame['function'] = $function;
        } elseif ($function !== null && str_starts_with($function, '{closure')) {
            $frame['function'] = '{closure}';
        }
        $frame['inApp'] = $this->isInApp($absPath);
        if ($frame['inApp'] && $this->options->contextLines > 0) {
            $this->addContext($frame, $absPath, $line);
        }
        return $frame;
    }

    public function isInApp(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);
        if (str_contains($normalized, '/vendor/') || str_contains($normalized, '(') || str_starts_with($normalized, 'phar://')) {
            return false;
        }
        $relative = $this->relative($path);
        foreach ($this->options->inAppExclude as $exclude) {
            $exclude = trim(str_replace('\\', '/', (string) $exclude), '/');
            if ($exclude !== '' && ($relative === $exclude || str_starts_with($relative, $exclude . '/'))) {
                return false;
            }
        }
        return true;
    }

    private function relative(string $path): string
    {
        $root = $this->options->projectRoot;
        $normalized = str_replace('\\', '/', $path);
        if ($root !== null && $root !== '') {
            $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
            if (str_starts_with($normalized, $root)) {
                return substr($normalized, strlen($root));
            }
        }
        return $normalized;
    }

    private function addContext(array &$frame, string $path, int $line): void
    {
        $lines = self::lines($path);
        if ($lines === null || $line < 1 || $line > count($lines)) {
            return;
        }
        $n = $this->options->contextLines;
        $cut = static fn (string $l): string => strlen($l) > self::MAX_LINE ? substr($l, 0, self::MAX_LINE) . '…' : $l;
        $index = $line - 1;
        $frame['contextLine'] = $cut($lines[$index]);
        $frame['preContext'] = array_map($cut, array_slice($lines, max(0, $index - $n), $index - max(0, $index - $n)));
        $frame['postContext'] = array_map($cut, array_slice($lines, $index + 1, $n));
    }

    /** @return list<string>|null */
    private static function lines(string $path): ?array
    {
        if (array_key_exists($path, self::$files)) {
            return self::$files[$path];
        }
        $content = null;
        if (is_file($path) && is_readable($path) && (int) @filesize($path) <= self::MAX_FILE_BYTES) {
            $raw = @file_get_contents($path);
            if ($raw !== false) {
                $content = preg_split('/\r\n|\n|\r/', $raw) ?: null;
            }
        }
        self::$files[$path] = $content;
        if (count(self::$files) > self::MAX_FILES) {
            array_shift(self::$files);
        }
        return $content;
    }
}
