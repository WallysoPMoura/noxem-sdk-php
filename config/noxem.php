<?php

return [
    // Endereço do projeto, em Painel → Erros → Projeto → Chaves. Sem ele, nada é enviado.
    'dsn' => env('NOXEM_DSN'),

    // Sem valor, usa o ambiente do Laravel (APP_ENV).
    'environment' => env('NOXEM_ENVIRONMENT'),

    'release' => env('NOXEM_RELEASE'),

    // Fração dos erros enviados (0 a 1).
    'sample_rate' => (float) env('NOXEM_SAMPLE_RATE', 1.0),

    // Envia IP, e-mail do usuário logado e query string. Desligado por padrão.
    'send_default_pii' => (bool) env('NOXEM_SEND_DEFAULT_PII', false),

    // O que entra na trilha (o que aconteceu antes do erro).
    'breadcrumbs' => [
        // Consultas SQL, sem os valores.
        'sql' => true,
        'logs' => true,
        'queue' => true,
        'commands' => true,
    ],
];
