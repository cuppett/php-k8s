<?php

namespace RenokiCo\PhpK8s\Test;

use RenokiCo\PhpK8s\Exceptions\KubernetesAPIException;
use RenokiCo\PhpK8s\KubernetesCluster;

class HttpTimeoutTest extends TestCase
{
    public function test_http_calls_are_bounded_by_default(): void
    {
        // Timeouts are applied per request in call(), read here via reflection.
        $defaults = fn (string $property) => \Closure::bind(fn () => $this->{$property}, $this->cluster, $this->cluster)();
        $this->assertSame(60.0, $defaults('timeout'));
        $this->assertSame(60.0, $defaults('readTimeout'));
        $this->assertSame(10.0, $defaults('connectTimeout'));
    }

    public function test_timeouts_can_be_overridden(): void
    {
        $this->cluster
            ->withTimeout(5.0)
            ->withReadTimeout(7.0)
            ->withConnectTimeout(2.0);

        $value = fn (string $property) => \Closure::bind(fn () => $this->{$property}, $this->cluster, $this->cluster)();
        $this->assertSame(5.0, $value('timeout'));
        $this->assertSame(7.0, $value('readTimeout'));
        $this->assertSame(2.0, $value('connectTimeout'));
    }

    public function test_a_stalled_server_raises_an_api_exception_instead_of_hanging(): void
    {
        // A listening socket that never accepts or answers: the TCP connect
        // succeeds, then the request waits for a response that never comes.
        // This is what a wedged kubectl proxy looks like from the client side.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, "Could not bind a stalled-server socket: {$errstr}");

        $address = stream_socket_get_name($server, false);
        $cluster = (new KubernetesCluster("http://{$address}"))
            ->withoutSslChecks()
            ->withTimeout(1);

        $started = microtime(true);

        try {
            $cluster->call('GET', '/version');
            $this->fail('Expected a KubernetesAPIException from the stalled server.');
        } catch (KubernetesAPIException $e) {
            $this->assertSame(0, $e->getCode());
        }

        $this->assertLessThan(5.0, microtime(true) - $started, 'The call should fail fast, not block.');

        fclose($server);
    }
}
