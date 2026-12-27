<?php

namespace RenokiCo\PhpK8s\Test;

use Orchestra\Testbench\TestCase as Orchestra;
use RenokiCo\PhpK8s\Exceptions\PhpK8sException;
use RenokiCo\PhpK8s\Instances\Container;
use RenokiCo\PhpK8s\K8s;
use RenokiCo\PhpK8s\Kinds\K8sPod;
use RenokiCo\PhpK8s\KubernetesCluster;
use RenokiCo\PhpK8s\PhpK8sServiceProvider;

abstract class TestCase extends Orchestra
{
    /**
     * The cluster to the Kubernetes cluster.
     */
    protected KubernetesCluster $cluster;

    /**
     * Set up the tests.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->cluster = new KubernetesCluster('http://127.0.0.1:8080');

        // When the CI `timeout` wrapper kills a stalled run, dump where PHP was blocked. Without this
        // the only evidence is the events trail, which names the test but not the blocking call.
        static $sigtermArmed = false;
        if (! $sigtermArmed && function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, static function (): void {
                $frames = array_map(static fn (array $f): string => ($f['class'] ?? '').($f['type'] ?? '').($f['function'] ?? '').'() at '.($f['file'] ?? '?').':'.($f['line'] ?? '?'), debug_backtrace());
                fwrite(STDERR, PHP_EOL.'SIGTERM received; PHP was here:'.PHP_EOL.implode(PHP_EOL, $frames).PHP_EOL);
                exit(143);
            });
            $sigtermArmed = true;
        }

        $this->cluster->withoutSslChecks();

        set_exception_handler(function ($exception) {
            if ($exception instanceof PhpK8sException) {
                dump($exception->getPayload());
                dump($exception->getMessage());
            }
        });

        K8s::flushMacros();
    }

    /**
     * Poll until $condition returns true, failing with cluster diagnostics
     * instead of hanging forever when a workload never converges (e.g. an
     * image pull that is throttled and sits in ImagePullBackOff).
     *
     * @param  callable(): bool  $condition
     * @param  callable(): void  $refresh  Invoked after each sleep, before the next check (e.g. ->refresh(...))
     */
    protected function waitFor(string $what, callable $condition, ?callable $refresh = null, int $timeoutSeconds = 120): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            if ($condition()) {
                return;
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            sleep(1);

            if ($refresh) {
                $refresh();
            }
        } while (true);

        $message = "Timed out after {$timeoutSeconds}s waiting for {$what}.".PHP_EOL.$this->clusterDiagnostics();

        // PHPUnit only prints failure details at the end of the run; echo them now so they reach the
        // CI log even when a later test stalls and the run is killed by the outer timeout.
        fwrite(STDERR, PHP_EOL.$message.PHP_EOL);

        $this->fail($message);
    }

    /**
     * Summarise pods and their container states for wait timeouts.
     */
    protected function clusterDiagnostics(): string
    {
        try {
            $lines = [];

            foreach ($this->cluster->getAllPods() as $pod) {
                $states = [];

                foreach (array_merge($pod->getStatus('initContainerStatuses', []), $pod->getStatus('containerStatuses', [])) as $status) {
                    $state = $status['state'] ?? [];
                    $key = array_key_first($state) ?: '?';
                    $states[] = ($status['name'] ?? '?').':'.$key.(isset($state[$key]['reason']) ? '/'.$state[$key]['reason'] : '');
                }

                $lines[] = sprintf('pod %s: phase=%s%s', $pod->getName(), $pod->getStatus('phase', '?'), $states ? ' ['.implode(', ', $states).']' : '');

                // The kubelet's own message (e.g. "toomanyrequests: You have reached your pull rate limit")
                // is only in the pod's events, and it is what distinguishes throttling from a missing image.
                if ($pod->getStatus('phase') !== 'Running' || preg_match('/waiting\/(ImagePull|ErrImage)/', end($states) ?: '')) {
                    foreach ($pod->getEvents() as $event) {
                        if ($reason = $event->getReason()) {
                            $lines[] = sprintf('  event %s: %s %s', $reason, $event->getMessage(), $event->getFirstTimestamp() ?: '');
                        }
                    }
                }
            }

            return $lines ? "Cluster pods:\n".implode("\n", $lines) : 'Cluster pods: none';
        } catch (\Throwable $e) {
            return "Could not collect cluster diagnostics: {$e->getMessage()}";
        }
    }

    /**
     * Get the package providers.
     *
     * @param  mixed  $app
     * @return array
     */
    #[\Override]
    protected function getPackageProviders($app)
    {
        return [
            PhpK8sServiceProvider::class,
        ];
    }

    /**
     * Set up the environment.
     *
     * @param  mixed  $app
     * @return void
     */
    #[\Override]
    public function getEnvironmentSetUp($app)
    {
        //
    }

    /**
     * Create a standard mariadb container with common configuration.
     *
     * @param  array  $options  Override options for customization
     */
    protected function createMariadbContainer(array $options = []): Container
    {
        $container = K8s::container()
            ->setName($options['name'] ?? 'mariadb')
            ->setAttribute('image', $options['image'] ?? static::image('mariadb'))
            // CI preloads the image into the node; without this Kubernetes defaults to Always for
            // :latest tags, which makes every pod depend on anonymous registry rate limits.
            ->setAttribute('imagePullPolicy', 'IfNotPresent')
            ->setPorts([
                ['name' => 'mariadb', 'protocol' => 'TCP', 'containerPort' => 3306],
            ]);

        if (isset($options['env']) || isset($options['includeEnv']) && $options['includeEnv']) {
            $container->setEnv($options['env'] ?? ['MARIADB_ROOT_PASSWORD' => 'test']);
        }

        if (isset($options['additionalPort'])) {
            $container->addPort($options['additionalPort'], 'TCP', 'mariadb-alt');
        }

        return $container;
    }

    /**
     * Create a standard Perl container for computation tasks.
     *
     * @param  array  $options  Override options for customization
     */
    protected function createPerlContainer(array $options = []): Container
    {
        $container = K8s::container()
            ->setName($options['name'] ?? 'pi')
            ->setCommand($options['command'] ?? ['perl', '-Mbignum=bpi', '-wle', 'print bpi(200)']);

        $container->setAttribute('image', $options['image'] ?? static::image('perl'));

        // See createMariadbContainer: rely on the image preloaded by CI instead of an anonymous pull.
        $container->setAttribute('imagePullPolicy', 'IfNotPresent');

        return $container;
    }

    /**
     * Create a standard Busybox container.
     *
     * @param  array  $options  Override options for customization
     */
    protected function createBusyboxContainer(array $options = []): Container
    {
        $container = K8s::container()
            ->setName($options['name'] ?? 'busybox')
            ->setCommand($options['command'] ?? ['/bin/sh']);

        $container->setAttribute('image', $options['image'] ?? static::image('busybox'));

        // See createMariadbContainer: rely on the image preloaded by CI instead of an anonymous pull.
        $container->setAttribute('imagePullPolicy', 'IfNotPresent');

        return $container;
    }

    /**
     * Image the suite runs pods from for a given purpose (busybox, mariadb, perl, nginx).
     *
     * Each one is steerable with an environment variable holding the full reference
     * (BUSYBOX_IMAGE, MARIADB_IMAGE, PERL_IMAGE, NGINX_IMAGE); TEST_IMAGE_REGISTRY only
     * prefixes the defaults. CI points them at a registry it controls because public.ecr.aws
     * rate-limits anonymous pulls from shared runner IPs (HTTP 429 "toomanyrequests:
     * Data limit exceeded"), which leaves every pod the suite creates in ImagePullBackOff.
     */
    public static function image(string $name): string
    {
        $registry = getenv('TEST_IMAGE_REGISTRY') ?: 'public.ecr.aws/docker/library';

        $defaults = [
            'busybox' => ['BUSYBOX_IMAGE', 'busybox:latest'],
            'mariadb' => ['MARIADB_IMAGE', 'mariadb:11.8'],
            'perl' => ['PERL_IMAGE', 'perl:stable'],
            'nginx' => ['NGINX_IMAGE', 'nginx:latest'],
        ];

        [$variable, $default] = $defaults[$name];

        return getenv($variable) ?: "{$registry}/{$default}";
    }

    /**
     * Create a standard Nginx container.
     *
     * @param  array  $options  Override options for customization
     */
    protected function createNginxContainer(array $options = []): Container
    {
        $container = K8s::container()
            ->setName($options['name'] ?? 'nginx')
            ->setPorts([
                ['name' => 'http', 'protocol' => 'TCP', 'containerPort' => 80],
            ]);

        $container->setAttribute('image', $options['image'] ?? static::image('nginx'));

        // See createMariadbContainer: rely on the image preloaded by CI instead of an anonymous pull.
        $container->setAttribute('imagePullPolicy', 'IfNotPresent');

        return $container;
    }

    /**
     * Create a standard mariadb pod with common configuration.
     *
     * @param  array  $options  Override options for customization
     */
    protected function createMariadbPod(array $options = []): K8sPod
    {
        $mariadb = $this->createMariadbContainer($options['container'] ?? []);

        return $this->cluster->pod()
            ->setName($options['name'] ?? 'mariadb')
            ->setLabels($options['labels'] ?? ['tier' => 'backend'])
            ->setContainers([$mariadb]);
    }

    /**
     * Create a standard Perl pod for computation tasks.
     *
     * @param  array  $options  Override options for customization
     */
    protected function createPerlPod(array $options = []): K8sPod
    {
        $perl = $this->createPerlContainer($options['container'] ?? []);

        $pod = $this->cluster->pod()
            ->setName($options['name'] ?? 'perl')
            ->setLabels($options['labels'] ?? ['tier' => 'compute'])
            ->setContainers([$perl]);

        if (isset($options['restartPolicy'])) {
            if ($options['restartPolicy'] === 'Never') {
                $pod->neverRestart();
            } elseif ($options['restartPolicy'] === 'OnFailure') {
                $pod->restartOnFailure();
            }
        }

        return $pod;
    }
}
