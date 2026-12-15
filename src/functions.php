<?php

declare(strict_types=1);

namespace Noxem;

use Noxem\Integration\ErrorHandler;
use Noxem\Integration\RequestContext;

/**
 * Liga o SDK. Sem `dsn`, fica desligado sem erro. Nunca lança.
 *
 * @param array<string, mixed> $options
 */
function init(array $options = []): Client
{
    try {
        $o = Options::fromArray($options);
    } catch (\Throwable) {
        $o = Options::fromArray(['enabled' => false]);
    }
    $client = new Client($o);
    $previous = Hub::getCurrent()->getScope();
    Hub::setCurrent(new Hub($client, $previous));
    if ($client->isEnabled() && $o->defaultIntegrations) {
        ErrorHandler::register();
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
            $request = RequestContext::fromServer($_SERVER, $o);
            if ($request !== null) {
                Hub::getCurrent()->getScope()->setRequest($request);
                Hub::getCurrent()->getScope()->setTransaction($request['method'] . ' ' . (parse_url($request['url'], PHP_URL_PATH) ?: '/'));
            }
            $ip = RequestContext::clientIp($_SERVER);
            if ($o->sendDefaultPii && $ip !== null) {
                Hub::getCurrent()->getScope()->setUser(['ipAddress' => $ip]);
            }
        } else {
            // no terminal, envia ao fim do script (o ErrorHandler já faz isso no shutdown)
        }
    }
    return $client;
}

/** @param array<string, mixed> $hint */
function captureException(\Throwable $error, array $hint = []): ?string
{
    return Hub::getCurrent()->captureException($error, $hint);
}

function captureMessage(string $message, string $level = 'info', array $hint = []): ?string
{
    return Hub::getCurrent()->captureMessage($message, $level, $hint);
}

/** @param callable(Scope): void $callback */
function configureScope(callable $callback): void
{
    Hub::getCurrent()->configureScope($callback);
}

/**
 * @template T
 * @param callable(Scope): T $callback
 * @return T
 */
function withScope(callable $callback): mixed
{
    return Hub::getCurrent()->withScope($callback);
}

/** @param array{message?: string, category?: string, level?: string, type?: string, data?: array<string, mixed>} $breadcrumb */
function addBreadcrumb(array $breadcrumb): void
{
    Hub::getCurrent()->addBreadcrumb($breadcrumb);
}

function setUser(?array $user): void
{
    Hub::getCurrent()->configureScope(static fn (Scope $s) => $s->setUser($user));
}

function setTag(string $key, string $value): void
{
    Hub::getCurrent()->configureScope(static fn (Scope $s) => $s->setTag($key, $value));
}

function setContext(string $key, ?array $context): void
{
    Hub::getCurrent()->configureScope(static fn (Scope $s) => $s->setContext($key, $context));
}

/** Envia agora o que está guardado (o SDK já faz isso no fim do script). */
function flush(): bool
{
    return Hub::getCurrent()->flush();
}
