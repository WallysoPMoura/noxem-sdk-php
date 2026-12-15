<?php

declare(strict_types=1);

namespace Noxem;

use Noxem\Transport\TransportInterface;

/** Opções do SDK, com os padrões. Chaves desconhecidas são ignoradas. */
final class Options
{
    public ?string $dsn = null;
    public string $environment = 'production';
    public ?string $release = null;
    public ?string $serverName = null;
    public float $sampleRate = 1.0;
    public int $maxBreadcrumbs = 100;
    /** @var (callable(array<string, mixed>): ?array<string, mixed>)|null */
    public $beforeSend = null;
    public bool $sendDefaultPii = false;
    /** Erros do PHP que viram eventos (os demais viram trilha). */
    public int $errorTypes = E_USER_ERROR | E_RECOVERABLE_ERROR;
    /** Tempo máximo de cada envio, em segundos. */
    public float $httpTimeout = 2.0;
    /** Pastas que não são código da aplicação. */
    public array $inAppExclude = ['vendor'];
    public ?string $projectRoot = null;
    public int $contextLines = 5;
    public bool $defaultIntegrations = true;
    public bool $enabled = true;
    public ?TransportInterface $transport = null;
    /** Nome do SDK nos eventos (as integrações trocam). */
    public string $sdkName = 'noxem.php';

    private const MAP = [
        'dsn' => 'dsn',
        'environment' => 'environment',
        'release' => 'release',
        'server_name' => 'serverName',
        'sample_rate' => 'sampleRate',
        'max_breadcrumbs' => 'maxBreadcrumbs',
        'before_send' => 'beforeSend',
        'send_default_pii' => 'sendDefaultPii',
        'error_types' => 'errorTypes',
        'http_timeout' => 'httpTimeout',
        'in_app_exclude' => 'inAppExclude',
        'project_root' => 'projectRoot',
        'context_lines' => 'contextLines',
        'default_integrations' => 'defaultIntegrations',
        'enabled' => 'enabled',
        'transport' => 'transport',
        'sdk_name' => 'sdkName',
    ];

    /** @param array<string, mixed> $options */
    public static function fromArray(array $options): self
    {
        $o = new self();
        foreach (self::MAP as $key => $property) {
            if (!array_key_exists($key, $options) || $options[$key] === null) {
                continue;
            }
            $value = $options[$key];
            try {
                $o->{$property} = match ($property) {
                    'sampleRate', 'httpTimeout' => (float) $value,
                    'maxBreadcrumbs', 'errorTypes', 'contextLines' => (int) $value,
                    'sendDefaultPii', 'defaultIntegrations', 'enabled' => (bool) $value,
                    'environment', 'release', 'serverName', 'dsn', 'projectRoot', 'sdkName' => (string) $value,
                    default => $value,
                };
            } catch (\Throwable) {
                // valor de tipo errado: fica o padrão
            }
        }
        $o->maxBreadcrumbs = max(0, min(100, $o->maxBreadcrumbs));
        $o->httpTimeout = max(0.1, min(10.0, $o->httpTimeout));
        if ($o->serverName === null) {
            $host = gethostname();
            $o->serverName = $host === false ? null : $host;
        }
        if ($o->projectRoot === null) {
            $cwd = getcwd();
            $o->projectRoot = $cwd === false ? null : $cwd;
        }

        return $o;
    }
}
