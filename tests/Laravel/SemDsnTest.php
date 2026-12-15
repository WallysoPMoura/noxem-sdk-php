<?php

declare(strict_types=1);

namespace Noxem\Tests\Laravel;

use Noxem\Hub;
use Noxem\Laravel\NoxemServiceProvider;
use Orchestra\Testbench\TestCase;

final class SemDsnTest extends TestCase
{
    protected function setUp(): void
    {
        Hub::setCurrent(new Hub());
        parent::setUp();
    }

    protected function getPackageProviders($app): array
    {
        return [NoxemServiceProvider::class];
    }

    public function test_sem_dsn_o_comando_explica_e_nada_quebra(): void
    {
        $this->artisan('noxem:test')
            ->expectsOutputToContain('NOXEM_DSN')
            ->assertFailed();
        report(new \RuntimeException('sem dsn'));
        self::assertTrue(Hub::getCurrent()->flush());
    }
}
