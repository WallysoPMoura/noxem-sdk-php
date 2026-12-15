<?php

declare(strict_types=1);

namespace Noxem\Laravel;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\ServiceProvider;
use Noxem\Client;
use Noxem\EventFactory;
use Noxem\Hub;
use Noxem\Integration\RequestContext;
use Noxem\Scope;

/**
 * Liga o SDK no Laravel:
 * - os erros chegam pelo `report()` do Laravel, então `dontReport`, `reportable` e afins continuam valendo;
 * - trilha com SQL (sem valores), logs, filas e comandos;
 * - rota, usuário logado (só o id, a não ser com `send_default_pii`) e requisição em cada erro;
 * - envio no fim da requisição, de cada job e de cada comando.
 */
final class NoxemServiceProvider extends ServiceProvider
{
    public const SDK_NAME = 'noxem.laravel';

    /** Exceções já enviadas (o worker da fila reporta de novo depois do job). */
    private \WeakMap $sent;
    private bool $inRequest = false;

    public function register(): void
    {
        $this->sent = new \WeakMap();
        $this->mergeConfigFrom(__DIR__ . '/../../config/noxem.php', 'noxem');

        $this->app->singleton(Client::class, function ($app): Client {
            $config = (array) $app['config']->get('noxem', []);
            $options = $config + [
                'project_root' => $app->basePath(),
                'sdk_name' => self::SDK_NAME,
                'in_app_exclude' => ['vendor', 'storage/framework', 'bootstrap/cache'],
            ];
            // O Laravel já trata exceções, avisos e erros fatais. O SDK recebe tudo pelo report().
            $options['environment'] ??= (string) $app->environment();
            $options['default_integrations'] = false;
            unset($options['breadcrumbs']);
            return \Noxem\init($options);
        });
        $this->app->alias(Client::class, 'noxem');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../../config/noxem.php' => $this->app->configPath('noxem.php')], 'noxem-config');
            $this->commands([TestCommand::class]);
        }

        $client = $this->app->make(Client::class);
        if (!$client->isEnabled()) {
            return;
        }

        $this->registerReporter();
        $this->registerBreadcrumbs((array) $this->app['config']->get('noxem.breadcrumbs', []));

        // Os erros fatais são reportados pelo Laravel no shutdown; o envio vem depois.
        register_shutdown_function(static fn () => Hub::getCurrent()->flush());
        $this->app->terminating(static fn () => Hub::getCurrent()->flush());
    }

    private function registerReporter(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        if (!method_exists($handler, 'reportable')) {
            return;
        }
        // Só é chamado para o que o Laravel vai reportar (respeita dontReport e shouldReport).
        $handler->reportable(function (\Throwable $error): void {
            $this->capture($error);
        });
    }

    /** Envia uma exceção com o usuário logado e a requisição atual. Nunca lança. */
    public function capture(\Throwable $error, array $hint = []): ?string
    {
        if (isset($this->sent[$error])) {
            return null;
        }
        $this->sent[$error] = true;
        try {
            $hub = Hub::getCurrent();
            return $hub->withScope(function (Scope $scope) use ($hub, $error, $hint): ?string {
                $this->applyUser($scope);
                return $hub->captureException($error, $hint + ['mechanism' => 'laravel', 'handled' => false]);
            });
        } catch (\Throwable) {
            return null;
        }
    }

    private function applyUser(Scope $scope): void
    {
        try {
            if (!$this->app->resolved('auth') && !$this->app->bound('auth')) {
                return;
            }
            $user = $this->app['auth']->user();
            if ($user === null) {
                return;
            }
            $data = ['id' => (string) $user->getAuthIdentifier()];
            if (Hub::getCurrent()->getClient()?->getOptions()->sendDefaultPii && isset($user->email)) {
                $data['email'] = (string) $user->email;
            }
            $scope->setUser($data);
        } catch (\Throwable) {
            // sem auth configurado
        }
    }

    /** @param array<string, bool> $enabled */
    private function registerBreadcrumbs(array $enabled): void
    {
        $events = $this->app['events'];
        $on = static fn (string $key): bool => (bool) ($enabled[$key] ?? true);

        // Cada requisição tem o seu escopo (importa no Octane, onde o processo atende várias).
        $events->listen(RouteMatched::class, function (RouteMatched $event): void {
            $route = $event->route;
            $name = $event->request->getMethod() . ' /' . ltrim($route->uri(), '/');
            $hub = Hub::getCurrent();
            if (!$this->inRequest) {
                $hub->pushScope();
                $this->inRequest = true;
            }
            $options = $hub->getClient()?->getOptions();
            $request = $options !== null ? RequestContext::fromServer($event->request->server->all(), $options) : null;
            $hub->configureScope(static function (Scope $s) use ($name, $request): void {
                $s->setTransaction($name);
                if ($request !== null) {
                    $s->setRequest($request);
                }
            });
            $hub->addBreadcrumb([
                'type' => 'navigation',
                'category' => 'route',
                'message' => $name,
                'data' => array_filter(['name' => $route->getName(), 'action' => $route->getActionName()]),
            ]);
        });

        $events->listen(RequestHandled::class, function (): void {
            if ($this->inRequest) {
                Hub::getCurrent()->popScope();
                $this->inRequest = false;
            }
        });

        if ($on('sql')) {
            $events->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
                Hub::getCurrent()->addBreadcrumb([
                    'type' => 'query',
                    'category' => 'db.sql',
                    // Só o SQL com os marcadores (?): os valores ficam no servidor.
                    'message' => EventFactory::truncate($event->sql),
                    'data' => ['connection' => $event->connectionName, 'durationMs' => round((float) $event->time, 2)],
                ]);
            });
        }

        if ($on('logs')) {
            $events->listen(MessageLogged::class, static function (MessageLogged $event): void {
                if (isset($event->context['exception'])) {
                    return; // o próprio erro, que já vai no evento
                }
                Hub::getCurrent()->addBreadcrumb([
                    'category' => 'log',
                    'level' => match ($event->level) {
                        'emergency', 'alert', 'critical' => 'fatal',
                        'error' => 'error',
                        'warning' => 'warning',
                        'debug' => 'debug',
                        default => 'info',
                    },
                    'message' => EventFactory::truncate((string) $event->message),
                ]);
            });
        }

        if ($on('queue')) {
            // Cada job tem o seu escopo: a trilha de um não vaza para o próximo.
            $events->listen(JobProcessing::class, static function (JobProcessing $event): void {
                $hub = Hub::getCurrent();
                $scope = $hub->pushScope();
                $name = $event->job->resolveName();
                $scope->setTransaction($name);
                $scope->setTag('queue', (string) $event->job->getQueue());
                $hub->addBreadcrumb(['category' => 'queue', 'message' => 'Processando ' . $name]);
            });
            $finish = static function (): void {
                $hub = Hub::getCurrent();
                $hub->flush();
                $hub->popScope();
            };
            $events->listen(JobProcessed::class, $finish);
            $events->listen(JobFailed::class, $finish);
            // O worker só reporta depois de fechar o job; aqui o erro ainda tem a trilha do job.
            $events->listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event): void {
                $handler = $this->app->make(ExceptionHandler::class);
                if (method_exists($handler, 'shouldReport') && !$handler->shouldReport($event->exception)) {
                    return;
                }
                $this->capture($event->exception, ['mechanism' => 'laravel.queue']);
                Hub::getCurrent()->flush();
            });
        }

        if ($on('commands')) {
            $events->listen(CommandStarting::class, static function (CommandStarting $event): void {
                if ($event->command === null) {
                    return;
                }
                Hub::getCurrent()->configureScope(static fn (Scope $s) => $s->setTransaction('artisan ' . $event->command));
                Hub::getCurrent()->addBreadcrumb(['category' => 'console', 'message' => 'artisan ' . $event->command]);
            });
        }
    }
}
