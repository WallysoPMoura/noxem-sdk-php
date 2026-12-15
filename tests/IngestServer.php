<?php

declare(strict_types=1);

namespace Noxem\Tests;

/** Sobe `php -S` com o roteador de teste e lê os lotes recebidos. */
final class IngestServer
{
    public string $dir;
    public int $port;
    /** @var resource */
    private $process;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/noxem-php-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->port = random_int(20000, 40000);
        $router = __DIR__ . '/Fixtures/ingest-router.php';
        $this->process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $router],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['NOXEM_TEST_DIR' => $this->dir, 'PHP_CLI_SERVER_WORKERS' => '2'],
        );
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $this->port);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(100_000);
        }
        throw new \RuntimeException('servidor de teste não subiu');
    }

    public function dsn(): string
    {
        return 'http://' . TestCase::KEY . '@127.0.0.1:' . $this->port . '/1';
    }

    public function reply(array $reply): void
    {
        file_put_contents($this->dir . '/reply.json', json_encode($reply));
    }

    /** @return list<array{uri: string, headers: array<string, string>, body: array}> */
    public function batches(): array
    {
        $files = glob($this->dir . '/batch-*.json') ?: [];
        sort($files);
        return array_map(static fn ($f) => json_decode((string) file_get_contents($f), true), $files);
    }

    /** @return list<array<string, mixed>> */
    public function events(): array
    {
        $events = [];
        foreach ($this->batches() as $batch) {
            foreach ($batch['body']['events'] ?? [] as $event) {
                $events[] = $event;
            }
        }
        return $events;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    /** Roda um script PHP num processo separado com o autoload do SDK. */
    public static function runScript(string $code, array $env = []): array
    {
        $file = sys_get_temp_dir() . '/noxem-script-' . bin2hex(random_bytes(4)) . '.php';
        $autoload = var_export(realpath(__DIR__ . '/../vendor/autoload.php'), true);
        file_put_contents($file, "<?php\nrequire $autoload;\n" . $code);
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname($file), $env + getenv());
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $code = proc_close($process);
        @unlink($file);
        return ['code' => $code, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr, 'file' => $file];
    }
}
