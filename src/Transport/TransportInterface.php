<?php

declare(strict_types=1);

namespace Noxem\Transport;

interface TransportInterface
{
    /**
     * Envia um lote (até 50 eventos). Nunca lança.
     *
     * @param list<array<string, mixed>> $events
     * @param array{name: string, version: string} $sdk
     * @return int status HTTP, ou 0 se não houve resposta
     */
    public function send(array $events, array $sdk): int;
}
