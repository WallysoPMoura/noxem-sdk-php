<?php

declare(strict_types=1);

namespace Noxem\Transport;

/** Guarda os eventos em memória. Útil em testes da aplicação. */
final class MemoryTransport implements TransportInterface
{
    /** @var list<array<string, mixed>> */
    public array $events = [];
    /** @var array{name?: string, version?: string} SDK do último envio. */
    public array $sdk = [];

    public function send(array $events, array $sdk): int
    {
        $this->sdk = $sdk;
        foreach ($events as $event) {
            $this->events[] = $event;
        }
        return 200;
    }
}
