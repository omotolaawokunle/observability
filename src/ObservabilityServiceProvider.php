<?php

namespace Lectern\Observability;

use Illuminate\Support\ServiceProvider;
use Illuminate\Log\LogManager;
use Lectern\Observability\Logging\LokiHandler;
use Prometheus\CollectorRegistry;
use Prometheus\Storage\InMemory as PrometheusInMemory;
use Prometheus\Storage\Redis as PrometheusRedis;

class ObservabilityServiceProvider extends ServiceProvider
{
    /**
     * Start times of jobs this worker is running, keyed by job, in hrtime nanoseconds.
     *
     * @var array<string, int>
     */
    protected array $jobStartedAt = [];

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/config/observability.php', 'observability');

        $this->app->singleton(CollectorRegistry::class, function () {
            if (! config('observability.metrics.enabled')) {
                return new CollectorRegistry(new PrometheusInMemory());
            }

            // promphp ignores a "prefix" connection option, so without setPrefix every app
            // sharing a Redis database wrote to the same PROMETHEUS_ keys and saw each other's metrics.
            PrometheusRedis::setDefaultOptions(config('observability.metrics.redis'));
            PrometheusRedis::setPrefix('obs:' . config('observability.project') . ':');

            return new CollectorRegistry(new PrometheusRedis());
        });
        $this->app->singleton(Services\Metrics::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/config/observability.php' => config_path('observability.php'),
        ], 'observability-config');

        $this->commands([
            Console\Commands\InstallObservability::class,
        ]);

        $this->registerLokiChannel();
        $this->registerLokiFlushing();
        $this->registerMetricsRoute();
        $this->registerQueueMetrics();

        $router = $this->app['router'];

        $router->aliasMiddleware(
            'observe:record',
            \Http\Middleware\RecordRequestMetrics::class
        );
    }

    protected function registerLokiChannel(): void
    {
        if (! config('observability.loki.enabled')) {
            return;
        }

        $this->app->extend('log', function (LogManager $manager) {
            $manager->extend('lectern-loki', function ($app, array $config) {
                return new \Monolog\Logger('loki', [
                    new LokiHandler(
                        endpoint: config('observability.loki.endpoint'),
                        labels: [
                            'job' => 'laravel',
                            'project' => config('observability.project'),
                            'env' => config('observability.env'),
                        ],
                    ),
                ]);
            });

            return $manager;
        });
    }

    /**
     * Loki lines are buffered; push them when a request, job or command finishes so a
     * long-running worker does not hold them until it exits.
     */
    protected function registerLokiFlushing(): void
    {
        if (! config('observability.loki.enabled')) {
            return;
        }

        $flush = fn () => LokiHandler::flushAll();

        $this->app->terminating($flush);

        foreach ([
            \Illuminate\Queue\Events\JobProcessed::class,
            \Illuminate\Queue\Events\JobFailed::class,
            \Illuminate\Queue\Events\JobExceptionOccurred::class,
            \Illuminate\Queue\Events\JobReleasedAfterException::class,
            \Illuminate\Console\Events\CommandFinished::class,
            \Illuminate\Console\Events\ScheduledTaskFinished::class,
        ] as $event) {
            $this->app['events']->listen($event, $flush);
        }

        register_shutdown_function($flush);
    }

    protected function registerMetricsRoute(): void
    {
        if (config('observability.metrics.enabled')) {
            $this->loadRoutesFrom(__DIR__ . '/routes/observability.php');
        }
    }

    protected function registerQueueMetrics(): void
    {
        if (! config('observability.metrics.enabled')) {
            return;
        }

        $this->app['events']->listen(\Illuminate\Queue\Events\JobProcessing::class, function ($event) {
            $this->jobStartedAt[$this->jobKey($event->job)] = hrtime(true);
        });

        $this->app['events']->listen(\Illuminate\Queue\Events\JobProcessed::class, function ($event) {
            // A job that calls fail() itself has already been recorded by JobFailed.
            if (! $event->job->hasFailed()) {
                $this->recordJob($event->job, 'success');
            }
        });

        $this->app['events']->listen(\Illuminate\Queue\Events\JobFailed::class, function ($event) {
            $this->recordJob($event->job, 'failed');
        });

        // A thrown exception that leads to a retry ends the attempt without either event above.
        $this->app['events']->listen(\Illuminate\Queue\Events\JobExceptionOccurred::class, function ($event) {
            unset($this->jobStartedAt[$this->jobKey($event->job)]);
        });
    }

    protected function recordJob(\Illuminate\Contracts\Queue\Job $job, string $status): void
    {
        $metrics = $this->app->make(Services\Metrics::class);
        $jobClass = $job->resolveName();

        $metrics->queueJobProcessed($jobClass, $status);

        $key = $this->jobKey($job);

        if (isset($this->jobStartedAt[$key])) {
            $metrics->queueJobDuration($jobClass, (hrtime(true) - $this->jobStartedAt[$key]) / 1e9);
            unset($this->jobStartedAt[$key]);
        }
    }

    protected function jobKey(\Illuminate\Contracts\Queue\Job $job): string
    {
        return $job->getConnectionName().':'.($job->uuid() ?? $job->getJobId());
    }
}
