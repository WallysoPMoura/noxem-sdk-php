<?php

declare(strict_types=1);

namespace Noxem\Tests\Core;

use Noxem\Tests\IngestServer;
use Noxem\Tests\TestCase;

/** Captura automática em processos de verdade (php CLI). */
final class ProcessTest extends TestCase
{
    private IngestServer $server;

    protected function setUp(): void
    {
        $this->server = new IngestServer();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    public function test_excecao_nao_tratada_e_enviada_e_o_php_continua_mostrando_o_erro(): void
    {
        $result = IngestServer::runScript(sprintf(<<<'PHP'
\Noxem\init(['dsn' => %s]);
function processarPedido() { throw new \DomainException('estoque negativo'); }
processarPedido();
PHP, var_export($this->server->dsn(), true)));
        self::assertSame(255, $result['code']);
        self::assertStringContainsString('Uncaught DomainException: estoque negativo', $result['stderr']);
        $events = $this->server->events();
        self::assertCount(1, $events);
        self::assertSame('fatal', $events[0]['level']);
        self::assertSame(['type' => 'DomainException', 'value' => 'estoque negativo', 'handled' => false, 'mechanism' => 'uncaught'], array_diff_key($events[0]['exceptions'][0], ['frames' => 1]));
        self::assertSame([], self::schemaErrors($events[0]));
    }

    public function test_erro_fatal_capturado_no_shutdown(): void
    {
        $result = IngestServer::runScript(sprintf(<<<'PHP'
\Noxem\init(['dsn' => %s]);
ini_set('memory_limit', '16M');
$dados = [];
while (true) { $dados[] = str_repeat('x', 1024 * 1024); }
PHP, var_export($this->server->dsn(), true)));
        $events = $this->server->events();
        self::assertCount(1, $events, 'saída do script: ' . $result['stderr'] . $result['stdout']);
        self::assertSame('fatal', $events[0]['level']);
        self::assertSame('E_ERROR', $events[0]['exceptions'][0]['type']);
        self::assertStringContainsString('Allowed memory size', $events[0]['exceptions'][0]['value']);
        self::assertSame('shutdown', $events[0]['exceptions'][0]['mechanism']);
    }

    public function test_handler_anterior_continua_sendo_chamado(): void
    {
        $result = IngestServer::runScript(sprintf(<<<'PHP'
set_exception_handler(function (\Throwable $e) { echo "handler da aplicação: " . $e->getMessage(); });
set_error_handler(function ($type, $message) { echo "erro da aplicação: $message\n"; return true; });
\Noxem\init(['dsn' => %s]);
echo $indefinida;
throw new \LogicException('regra quebrada');
PHP, var_export($this->server->dsn(), true)));
        self::assertStringContainsString('erro da aplicação: Undefined variable $indefinida', $result['stdout']);
        self::assertStringContainsString('handler da aplicação: regra quebrada', $result['stdout']);
        $events = $this->server->events();
        self::assertCount(1, $events);
        self::assertSame('LogicException', $events[0]['exceptions'][0]['type']);
        // o aviso virou trilha
        self::assertStringContainsString('Undefined variable', $events[0]['breadcrumbs'][0]['message']);
    }

    public function test_script_sem_erro_nao_envia_nada_e_mensagens_vao_no_fim(): void
    {
        $result = IngestServer::runScript(sprintf(<<<'PHP'
\Noxem\init(['dsn' => %s]);
\Noxem\captureMessage('relatório gerado com avisos', 'warning');
echo 'ok';
PHP, var_export($this->server->dsn(), true)));
        self::assertSame(0, $result['code']);
        self::assertSame('ok', $result['stdout']);
        self::assertCount(1, $this->server->events());
    }
}
