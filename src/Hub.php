<?php

declare(strict_types=1);

namespace Noxem;

/** O cliente atual e a pilha de escopos. As funções de `functions.php` falam com ele. */
final class Hub
{
    private static ?self $current = null;

    /** @var list<Scope> */
    private array $scopes;

    public function __construct(private ?Client $client = null, ?Scope $scope = null)
    {
        $max = $client?->getOptions()->maxBreadcrumbs ?? 100;
        $this->scopes = [$scope ?? new Scope($max)];
    }

    public static function getCurrent(): self
    {
        return self::$current ??= new self();
    }

    public static function setCurrent(self $hub): void
    {
        self::$current = $hub;
    }

    public function getClient(): ?Client
    {
        return $this->client;
    }

    public function getScope(): Scope
    {
        return $this->scopes[count($this->scopes) - 1];
    }

    /**
     * Roda `$callback` com uma cópia do escopo atual. O que mudar ali não vaza.
     *
     * @template T
     * @param callable(Scope): T $callback
     * @return T
     */
    public function withScope(callable $callback): mixed
    {
        $scope = clone $this->getScope();
        $this->scopes[] = $scope;
        try {
            return $callback($scope);
        } finally {
            array_pop($this->scopes);
        }
    }

    /** Abre um escopo novo (cópia do atual). Feche com `popScope()`. Útil em filas e workers longos. */
    public function pushScope(): Scope
    {
        $scope = clone $this->getScope();
        $this->scopes[] = $scope;
        return $scope;
    }

    public function popScope(): bool
    {
        if (count($this->scopes) <= 1) {
            return false;
        }
        array_pop($this->scopes);
        return true;
    }

    public function configureScope(callable $callback): void
    {
        try {
            $callback($this->getScope());
        } catch (\Throwable) {
            // ignora
        }
    }

    public function captureException(\Throwable $error, array $hint = []): ?string
    {
        return $this->client?->captureException($error, $this->getScope(), $hint);
    }

    public function captureMessage(string $message, string $level = 'info', array $hint = []): ?string
    {
        return $this->client?->captureMessage($message, $level, $this->getScope(), $hint);
    }

    public function captureEvent(array $partial, array $hint = []): ?string
    {
        return $this->client?->captureEvent($partial, $this->getScope(), $hint);
    }

    public function addBreadcrumb(array $breadcrumb): void
    {
        try {
            $this->getScope()->addBreadcrumb($breadcrumb);
        } catch (\Throwable) {
            // ignora
        }
    }

    public function flush(): bool
    {
        return $this->client?->flush() ?? true;
    }
}
