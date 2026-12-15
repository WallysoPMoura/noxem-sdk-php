<?php

declare(strict_types=1);

namespace Noxem;

/** Dados que acompanham os eventos capturados enquanto o escopo está ativo. */
final class Scope
{
    private ?array $user = null;
    /** @var array<string, string> */
    private array $tags = [];
    private array $extra = [];
    private array $contexts = [];
    private array $breadcrumbs = [];
    private ?string $level = null;
    private ?array $fingerprint = null;
    private ?string $transaction = null;
    private ?array $request = null;

    public function __construct(private int $maxBreadcrumbs = 100)
    {
    }

    public function setUser(?array $user): self
    {
        $this->user = $user === null ? null : array_filter($user, static fn ($v) => $v !== null);
        return $this;
    }

    public function setTag(string $key, string $value): self
    {
        $this->tags[substr($key, 0, 200)] = substr($value, 0, 200);
        return $this;
    }

    /** @param array<string, scalar> $tags */
    public function setTags(array $tags): self
    {
        foreach ($tags as $k => $v) {
            $this->setTag((string) $k, (string) $v);
        }
        return $this;
    }

    public function setExtra(string $key, mixed $value): self
    {
        $this->extra[$key] = $value;
        return $this;
    }

    public function setContext(string $key, ?array $context): self
    {
        if ($context === null) {
            unset($this->contexts[$key]);
        } else {
            $this->contexts[$key] = $context;
        }
        return $this;
    }

    public function setLevel(?string $level): self
    {
        $this->level = $level;
        return $this;
    }

    public function setFingerprint(?array $fingerprint): self
    {
        $this->fingerprint = $fingerprint === null ? null : array_map('strval', array_values($fingerprint));
        return $this;
    }

    public function setTransaction(?string $transaction): self
    {
        $this->transaction = $transaction;
        return $this;
    }

    public function setRequest(?array $request): self
    {
        $this->request = $request;
        return $this;
    }

    public function getRequest(): ?array
    {
        return $this->request;
    }

    public function addBreadcrumb(array $breadcrumb): self
    {
        if ($this->maxBreadcrumbs <= 0) {
            return $this;
        }
        $crumb = ['timestamp' => $breadcrumb['timestamp'] ?? microtime(true)];
        foreach (['type', 'category', 'level', 'message'] as $key) {
            if (isset($breadcrumb[$key]) && is_scalar($breadcrumb[$key])) {
                $crumb[$key] = substr((string) $breadcrumb[$key], 0, 1000);
            }
        }
        if (isset($breadcrumb['data']) && is_array($breadcrumb['data']) && $breadcrumb['data'] !== []) {
            $crumb['data'] = $breadcrumb['data'];
        }
        $this->breadcrumbs[] = $crumb;
        if (count($this->breadcrumbs) > $this->maxBreadcrumbs) {
            $this->breadcrumbs = array_slice($this->breadcrumbs, -$this->maxBreadcrumbs);
        }
        return $this;
    }

    public function getBreadcrumbs(): array
    {
        return $this->breadcrumbs;
    }

    public function clear(): self
    {
        $this->user = null;
        $this->tags = $this->extra = $this->contexts = $this->breadcrumbs = [];
        $this->level = $this->transaction = null;
        $this->fingerprint = $this->request = null;
        return $this;
    }

    /** O que o evento já traz vence o escopo. */
    public function applyToEvent(array $event): array
    {
        if ($this->user !== null || isset($event['user'])) {
            $event['user'] = array_merge($this->user ?? [], $event['user'] ?? []);
        }
        $event['tags'] = array_merge($this->tags, $event['tags'] ?? []);
        $event['extra'] = array_merge($this->extra, $event['extra'] ?? []);
        $event['contexts'] = array_merge($this->contexts, $event['contexts'] ?? []);
        if (!isset($event['level']) && $this->level !== null) {
            $event['level'] = $this->level;
        }
        if (!isset($event['fingerprint']) && $this->fingerprint !== null) {
            $event['fingerprint'] = $this->fingerprint;
        }
        if (!isset($event['transaction']) && $this->transaction !== null) {
            $event['transaction'] = $this->transaction;
        }
        if (!isset($event['request']) && $this->request !== null) {
            $event['request'] = $this->request;
        }
        $crumbs = array_merge($this->breadcrumbs, $event['breadcrumbs'] ?? []);
        if ($crumbs !== [] && $this->maxBreadcrumbs > 0) {
            $event['breadcrumbs'] = array_slice($crumbs, -$this->maxBreadcrumbs);
        }
        return $event;
    }
}
