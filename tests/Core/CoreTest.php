<?php

declare(strict_types=1);

namespace Noxem\Tests\Core;

use Noxem\Client;
use Noxem\Dsn;
use Noxem\EventFactory;
use Noxem\Hub;
use Noxem\Integration\RequestContext;
use Noxem\Options;
use Noxem\Scope;
use Noxem\Tests\IngestServer;
use Noxem\Tests\TestCase;
use Noxem\Transport\CurlTransport;
use Noxem\Transport\MemoryTransport;
use Noxem\Transport\StreamTransport;

final class CoreTest extends TestCase
{
    private MemoryTransport $memory;

    protected function setUp(): void
    {
        $this->memory = new MemoryTransport();
        \Noxem\init([
            'dsn' => 'https://' . self::KEY . '@ingest.noxem.test/1',
            'transport' => $this->memory,
            'default_integrations' => false,
            'project_root' => dirname(__DIR__, 2),
            'release' => 'loja@1.0.0',
        ]);
        Hub::getCurrent()->getScope()->clear();
    }

    private function captured(): array
    {
        \Noxem\flush();
        return $this->memory->events;
    }

    public function test_evento_de_excecao_passa_no_esquema_e_tem_causa_encadeada(): void
    {
        try {
            $this->salvarPedido(str_rot13('frterqb-qb-nethzragb'));
        } catch (\Throwable $e) {
            \Noxem\captureException($e);
        }
        $events = $this->captured();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame([], self::schemaErrors($event));
        self::assertSame('php', $event['platform']);
        self::assertSame('loja@1.0.0', $event['release']);
        self::assertSame(['PDOException', 'RuntimeException'], array_column($event['exceptions'], 'type'));
        self::assertSame('não foi possível salvar o pedido', $event['exceptions'][1]['value']);
        $last = $event['exceptions'][1]['frames'][count($event['exceptions'][1]['frames']) - 1];
        self::assertSame(self::class . '->salvarPedido', $last['function']);
        self::assertSame('tests/Core/CoreTest.php', $last['filename']);
        self::assertTrue($last['inApp']);
        self::assertStringContainsString("throw new \\RuntimeException('não foi possível salvar o pedido'", $last['contextLine']);
        self::assertCount(5, $last['preContext']);
        self::assertSame('php', $event['contexts']['runtime']['name']);
        self::assertStringNotContainsString('segredo-do-argumento', json_encode($event));
    }

    private function salvarPedido(string $senha): void
    {
        try {
            throw new \PDOException('conexão recusada');
        } catch (\PDOException $cause) {
            // linha 1
            // linha 2
            // linha 3
            // linha 4
            throw new \RuntimeException('não foi possível salvar o pedido', 0, $cause);
        }
    }

    public function test_quadros_de_vendor_ficam_fora_da_aplicacao(): void
    {
        $options = Options::fromArray(['project_root' => '/srv/app']);
        $factory = new EventFactory($options);
        $frames = $factory->stackTrace()->fromTrace(
            [
                ['file' => '/srv/app/vendor/laravel/framework/src/Router.php', 'line' => 80, 'function' => 'handle', 'class' => 'App\\Http\\PedidoController', 'type' => '->'],
                ['file' => '/srv/app/public/index.php', 'line' => 12, 'function' => 'dispatch', 'class' => 'Illuminate\\Routing\\Router', 'type' => '->'],
            ],
            '/srv/app/app/Http/PedidoController.php',
            31,
        );
        self::assertSame([
            ['public/index.php', null, true],
            ['vendor/laravel/framework/src/Router.php', 'Illuminate\\Routing\\Router->dispatch', false],
            ['app/Http/PedidoController.php', 'App\\Http\\PedidoController->handle', true],
        ], array_map(static fn ($f) => [$f['filename'], $f['function'] ?? null, $f['inApp']], $frames));
    }

    public function test_cabecalhos_cookie_e_authorization_nao_saem(): void
    {
        $request = RequestContext::fromServer([
            'REQUEST_METHOD' => 'post',
            'HTTPS' => 'on',
            'HTTP_HOST' => 'loja.exemplo.com',
            'REQUEST_URI' => '/checkout?cupom=NATAL',
            'HTTP_COOKIE' => 'sessao=abc',
            'HTTP_AUTHORIZATION' => 'Bearer xyz',
            'HTTP_X_API_KEY' => 'k',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
            'HTTP_X_FORWARDED_FOR' => '200.1.2.3',
            'REMOTE_ADDR' => '200.1.2.3',
        ], Options::fromArray([]));
        self::assertSame([
            'method' => 'POST',
            'url' => 'https://loja.exemplo.com/checkout',
            'headers' => ['Host' => 'loja.exemplo.com', 'User-Agent' => 'Mozilla/5.0'],
        ], $request);
        Hub::getCurrent()->getScope()->setRequest($request);
        \Noxem\captureMessage('falha no checkout', 'error');
        $json = json_encode($this->captured());
        foreach (['abc', 'xyz', 'NATAL', '200.1.2.3'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
    }

    public function test_escopo_withScope_nao_vaza_e_before_send_pode_descartar(): void
    {
        \Noxem\setTag('area', 'loja');
        \Noxem\withScope(static function (Scope $scope): void {
            $scope->setUser(['id' => '42']);
            \Noxem\captureMessage('dentro', 'warning');
        });
        \Noxem\captureMessage('fora', 'error');
        $events = $this->captured();
        self::assertSame(['id' => '42'], $events[0]['user']);
        self::assertArrayNotHasKey('user', $events[1]);
        self::assertSame(['area' => 'loja'], $events[1]['tags']);

        $memory = new MemoryTransport();
        \Noxem\init([
            'dsn' => 'https://' . self::KEY . '@ingest.noxem.test/1',
            'transport' => $memory,
            'default_integrations' => false,
            'before_send' => static fn (array $e) => str_contains($e['message']['formatted'] ?? '', 'ignorar') ? null : $e,
        ]);
        \Noxem\captureMessage('ignorar isto', 'error');
        \Noxem\captureMessage('enviar isto', 'error');
        \Noxem\flush();
        self::assertSame(['enviar isto'], array_map(static fn ($e) => $e['message']['formatted'], $memory->events));
    }

    public function test_dsn_invalido_desliga_sem_lancar(): void
    {
        self::assertNull(Dsn::parse('https://curta@host/1'));
        self::assertNull(Dsn::parse('ftp://' . self::KEY . '@host/1'));
        $client = \Noxem\init(['dsn' => 'não é dsn', 'default_integrations' => false]);
        self::assertFalse($client->isEnabled());
        self::assertNull(\Noxem\captureMessage('x'));
    }

    public function test_api_fora_do_ar_nao_lanca_e_respeita_timeout_de_2s(): void
    {
        $server = new IngestServer();
        $server->reply(['sleep' => 4]);
        try {
            foreach ([CurlTransport::class, StreamTransport::class] as $class) {
                $transport = new $class(Dsn::parse($server->dsn()), 2.0);
                $client = new Client(Options::fromArray(['dsn' => $server->dsn(), 'transport' => $transport]));
                $client->captureMessage('lento', 'error', new Scope());
                $start = microtime(true);
                self::assertFalse($client->flush());
                $elapsed = microtime(true) - $start;
                self::assertLessThan(3.0, $elapsed, "$class demorou {$elapsed}s");
            }
            // porta fechada
            $closed = new Client(Options::fromArray(['dsn' => 'http://' . self::KEY . '@127.0.0.1:9/1']));
            $closed->captureMessage('x', 'error', new Scope());
            self::assertFalse($closed->flush());
        } finally {
            $server->stop();
        }
    }

    public function test_429_suspende_envios_pelo_retry_after(): void
    {
        $server = new IngestServer();
        try {
            $server->reply(['status' => 429, 'headers' => ['Retry-After' => '120']]);
            $transport = new CurlTransport(Dsn::parse($server->dsn()));
            $transport->clearSuspension();
            self::assertSame(429, $transport->send([['id' => str_repeat('a', 32)]], ['name' => 't', 'version' => '0']));
            $server->reply(['status' => 200]);
            // outro transporte (como numa próxima requisição do PHP-FPM) também respeita a pausa
            $next = new CurlTransport(Dsn::parse($server->dsn()));
            self::assertSame(0, $next->send([['id' => str_repeat('b', 32)]], ['name' => 't', 'version' => '0']));
            self::assertTrue($next->suspended());
            self::assertCount(1, $server->batches());
            $next->clearSuspension();
            self::assertSame(200, $next->send([['id' => str_repeat('c', 32)]], ['name' => 't', 'version' => '0']));
        } finally {
            $server->stop();
        }
    }

    public function test_envio_real_leva_chave_sdk_e_gzip(): void
    {
        $server = new IngestServer();
        try {
            $client = new Client(Options::fromArray(['dsn' => $server->dsn()]));
            $client->captureMessage(str_repeat('mensagem longa ', 200), 'error', new Scope());
            self::assertTrue($client->flush());
            $batch = $server->batches()[0];
            self::assertSame('/api/ingest/v1/1/events', $batch['uri']);
            self::assertSame(self::KEY, $batch['headers']['x-noxem-key']);
            self::assertSame('gzip', $batch['headers']['content-encoding']);
            self::assertSame(['name' => 'noxem.php', 'version' => Client::VERSION], $batch['body']['sdk']);
        } finally {
            $server->stop();
        }
    }
}
