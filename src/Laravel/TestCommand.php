<?php

declare(strict_types=1);

namespace Noxem\Laravel;

use Illuminate\Console\Command;
use Noxem\Client;
use Noxem\Hub;

/** `php artisan noxem:test`: confere a configuração e envia um erro de teste. */
final class TestCommand extends Command
{
    protected $signature = 'noxem:test';

    protected $description = 'Envia um erro de teste para a Noxem';

    public function handle(Client $client): int
    {
        if ($client->getDsn() === null) {
            $this->error('NOXEM_DSN não está definido no .env. Copie o endereço em Painel → Erros → Projeto → Chaves.');
            return self::FAILURE;
        }
        $this->line('Projeto: ' . $client->getDsn()->projectNumber . ' · ambiente: ' . $client->getOptions()->environment);

        $id = Hub::getCurrent()->captureException(
            new TestException('Erro de teste enviado pelo comando noxem:test. Se você está vendo isto no painel, está tudo certo.'),
            ['mechanism' => 'noxem:test', 'handled' => true]
        );
        $sent = Hub::getCurrent()->flush();
        if ($id === null || !$sent) {
            $this->error('Não foi possível enviar. Confira o DSN e se o servidor alcança a Noxem.');
            return self::FAILURE;
        }
        $this->info("Erro de teste enviado (id {$id}). Ele aparece em Erros no painel em alguns segundos.");
        return self::SUCCESS;
    }
}
