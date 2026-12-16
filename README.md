# noxem/noxem

Rastreamento de erros da [Noxem](https://noxem.cloud) para PHP 8.2+ e Laravel 12 e 13.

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

## Laravel

O pacote se registra sozinho. Coloque o endereço no `.env` e teste:

```bash
NOXEM_DSN=https://<chave>@ingest.noxem.cloud/<projeto>
NOXEM_RELEASE=loja@1.4.2   # opcional
```

```bash
php artisan noxem:test
```

Os erros chegam pelo `report()` do Laravel, então o que está em `dontReport` (ou é filtrado no
`withExceptions` do `bootstrap/app.php`) continua de fora. Cada erro leva:

- a rota (`GET /pedidos/{id}`) e a requisição, sem query string, cookies ou cabeçalhos de autenticação;
- o id do usuário logado (o e-mail só com `NOXEM_SEND_DEFAULT_PII=true`);
- a trilha: rota, consultas SQL **sem os valores**, logs, jobs e comandos do artisan.

Jobs com erro são enviados com a trilha do próprio job, e cada job (e cada requisição no Octane)
tem o seu escopo, para a trilha de um não aparecer no outro.

Para mudar o que entra na trilha, publique a configuração:

```bash
php artisan vendor:publish --tag=noxem-config
```

| Variável | Padrão |
| --- | --- |
| `NOXEM_DSN` | — (sem ele, nada é enviado) |
| `NOXEM_ENVIRONMENT` | o `APP_ENV` |
| `NOXEM_RELEASE` | — |
| `NOXEM_SAMPLE_RATE` | `1.0` |
| `NOXEM_SEND_DEFAULT_PII` | `false` |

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

# Laravel
composer require --dev --no-update laravel/framework:13.45.0 orchestra/testbench:11.3.1
composer update
vendor/bin/phpunit --testsuite laravel
```

## Publicação

O pacote `noxem/noxem` fica no [Packagist](https://packagist.org), que lê as tags deste repositório:

1. Suba `Client::VERSION` em `src/Client.php` num PR e mescle na `main`.
2. Em **Actions → Publicar versão → Run workflow**, rode na `main`.
3. O workflow roda os testes, cria a tag `vX.Y.Z` e a release no GitHub. O Packagist recebe o aviso pelo
   webhook e a versão nova aparece em poucos minutos.

## Licença

MIT
