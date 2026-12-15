<?php

declare(strict_types=1);

namespace Noxem\Tests\Laravel;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Noxem\Hub;
use Noxem\Laravel\NoxemServiceProvider;
use Noxem\Laravel\TestException;
use Noxem\Tests\TestCase as SchemaCase;
use Noxem\Transport\MemoryTransport;
use Orchestra\Testbench\TestCase;

final class LaravelTest extends TestCase
{
    private MemoryTransport $memory;
    private ?string $dsn = 'https://0123456789abcdef0123456789abcdef@ingest.noxem.test/42';

    protected function setUp(): void
    {
        Hub::setCurrent(new Hub());
        $this->memory = new MemoryTransport();
        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [NoxemServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('noxem.dsn', $this->dsn);
        $app['config']->set('noxem.release', 'loja@2.0.0');
        $app['config']->set('noxem.transport', $this->memory);
        $app['config']->set('database.default', 'testing');
    }

    protected function defineRoutes($router): void
    {
        $router->get('/pedidos/{id}', function (string $id) {
            DB::select('select ? as cartao', ['4111111111111111']);
            Log::warning('Pagamento recusado');
            throw new \DomainException("Pedido {$id} sem estoque");
        });
        $router->get('/ignorado', function () {
            throw new IgnoredException('não reportar');
        });
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        Hub::getCurrent()->flush();
        return $this->memory->events;
    }

    public function test_erro_na_rota_chega_com_rota_requisicao_e_trilha_sem_valores(): void
    {
        $this->withHeaders(['Cookie' => 'sessao=segredo', 'Authorization' => 'Bearer segredo'])
            ->get('/pedidos/77?cupom=PROMO')
            ->assertStatus(500);

        $events = $this->events();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertSame([], SchemaCase::schemaErrorsFor($event));
        self::assertSame('noxem.laravel', $this->memory->sdk['name']);
        self::assertSame('testing', $event['environment']); // o APP_ENV do Laravel
        self::assertSame('loja@2.0.0', $event['release']);
        self::assertSame('GET /pedidos/{id}', $event['transaction']);
        self::assertSame('DomainException', $event['exceptions'][0]['type']);
        self::assertSame('laravel', $event['exceptions'][0]['mechanism']);
        self::assertSame('http://localhost/pedidos/77', $event['request']['url']);

        $crumbs = array_column($event['breadcrumbs'], 'message', 'category');
        self::assertSame('select ? as cartao', $crumbs['db.sql']);
        self::assertSame('Pagamento recusado', $crumbs['log']);
        self::assertSame('GET /pedidos/{id}', $crumbs['route']);

        // Fora o código-fonte das linhas de contexto (que é o deste teste), nada dos valores sai.
        $semCodigo = $event;
        unset($semCodigo['exceptions']);
        $json = (string) json_encode($semCodigo);
        foreach (['4111111111111111', 'segredo', 'PROMO'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        // a pilha aponta para a rota deste arquivo
        $frames = $event['exceptions'][0]['frames'];
        self::assertStringContainsString('throw new \DomainException', end($frames)['contextLine'] ?? '');
    }

    public function test_respeita_dont_report(): void
    {
        $this->app->make(ExceptionHandler::class)->dontReport(IgnoredException::class);
        $this->get('/ignorado')->assertStatus(500);
        $this->get('/nao-existe')->assertStatus(404);
        self::assertSame([], $this->events());
    }

    public function test_usuario_logado_vai_so_com_id(): void
    {
        $user = new User();
        $user->forceFill(['id' => 9, 'email' => 'cliente@example.com']);
        $this->actingAs($user)->get('/pedidos/1')->assertStatus(500);
        $event = $this->events()[0];
        self::assertSame(['id' => '9'], $event['user']);
    }

    public function test_report_manual_tambem_e_enviado(): void
    {
        report(new \RuntimeException('falha ao gerar nota fiscal'));
        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame('falha ao gerar nota fiscal', $events[0]['exceptions'][0]['value']);
    }

    public function test_job_com_erro_tem_escopo_proprio(): void
    {
        $this->app['config']->set('queue.default', 'sync');
        try {
            dispatch(new FailingJob());
        } catch (\Throwable) {
            // o driver sync relança
        }
        $events = $this->events();
        self::assertNotEmpty($events);
        $event = $events[0];
        self::assertSame(FailingJob::class, $event['transaction']);
        self::assertSame('Processando ' . FailingJob::class, $event['breadcrumbs'][0]['message'] ?? null);
        // o escopo do job foi fechado
        self::assertArrayNotHasKey('queue', Hub::getCurrent()->getScope()->applyToEvent([])['tags'] ?? []);
    }

    public function test_comando_noxem_test_envia_erro(): void
    {
        $this->artisan('noxem:test')->assertSuccessful();
        $events = $this->events();
        self::assertCount(1, $events);
        self::assertSame(TestException::class, $events[0]['exceptions'][0]['type']);
    }
}

final class IgnoredException extends \RuntimeException
{
}

final class FailingJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable;
    use \Illuminate\Foundation\Bus\Dispatchable;
    use \Illuminate\Queue\InteractsWithQueue;

    public function handle(): void
    {
        \Noxem\addBreadcrumb(['category' => 'nota', 'message' => 'gerando nota']);
        throw new \RuntimeException('falha no job');
    }
}
