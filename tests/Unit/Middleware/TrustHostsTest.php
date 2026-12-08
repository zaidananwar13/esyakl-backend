<?php

namespace Tests\Unit\Middleware;

use App\Http\Kernel;
use App\Http\Middleware\TrustHosts;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Tests\TestCase;

class TrustHostsTest extends TestCase
{
    #[Test]
    public function trust_hosts_is_enabled_in_global_middleware(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $prop = new ReflectionProperty($kernel, 'middleware');
        $prop->setAccessible(true);

        $this->assertContains(TrustHosts::class, $prop->getValue($kernel));
    }

    #[Test]
    public function trust_hosts_reads_configured_patterns_with_default(): void
    {
        $middleware = new TrustHosts($this->app);

        $this->assertSame(['^api\.arabic-go\.com$'], config('app-settings.trusted_hosts'));
        $this->assertSame(['^api\.arabic-go\.com$'], $middleware->hosts());

        config(['app-settings.trusted_hosts' => ['^api\.arabic-go\.com$', '^staging\.arabic-go\.com$']]);
        $this->assertSame(['^api\.arabic-go\.com$', '^staging\.arabic-go\.com$'], $middleware->hosts());
    }
}
