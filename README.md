# noxem/noxem

Rastreamento de erros da [Noxem](https://noxem.cloud) para PHP 8.1+ (e Laravel, em breve neste pacote).

Envia exceções não tratadas, erros fatais (inclusive falta de memória) e o que você capturar à mão,
com a pilha de chamadas, as linhas de código em volta e uma trilha do que aconteceu antes.
Os valores dos argumentos das funções nunca saem do servidor, nem cookies ou cabeçalhos de autenticação.

## Instalação

```bash
composer require noxem/noxem
```

## Uso

```php
\Noxem\init([
    'dsn' => 'https://<chave>@ingest.noxem.cloud/<projeto>',
    'environment' => 'production',
    'release' => 'loja@1.4.2',
]);
```

Pronto: a partir daí as exceções não tratadas e os erros fatais são enviados no fim da requisição
(em PHP-FPM, depois que a resposta já foi entregue ao visitante).

```php
try {
    $pedido->salvar();
} catch (\Throwable $e) {
    \Noxem\captureException($e);
}

\Noxem\captureMessage('Estoque abaixo do mínimo', 'warning');

\Noxem\configureScope(function (\Noxem\Scope $scope) {
    $scope->setUser(['id' => '42']);
    $scope->setTag('plano', 'pro');
});

\Noxem\addBreadcrumb(['category' => 'pagamento', 'message' => 'Cobrança enviada']);
```

## Opções

| Opção | Padrão | O que faz |
| --- | --- | --- |
| `dsn` | — | Endereço do projeto. Sem ele o SDK fica desligado, sem erro. |
| `environment` | `production` | Ambiente mostrado no painel. |
| `release` | — | Versão da aplicação. |
| `sample_rate` | `1.0` | Fração dos eventos enviados. |
| `before_send` | — | `fn (array $event, array $hint): ?array`. Devolva `null` para descartar. |
| `error_types` | `E_USER_ERROR \| E_RECOVERABLE_ERROR` | Avisos que viram evento; os demais entram só na trilha. |
| `send_default_pii` | `false` | Envia IP e query string. |
| `in_app_exclude` | `['vendor']` | Pastas que não são código da aplicação. |
| `context_lines` | `5` | Linhas de código antes e depois de cada quadro. |
| `max_breadcrumbs` | `100` | Tamanho da trilha. |
| `http_timeout` | `2` | Tempo máximo do envio, em segundos. |

## Testes

```bash
composer install
vendor/bin/phpunit --testsuite core
```

## Licença

MIT
