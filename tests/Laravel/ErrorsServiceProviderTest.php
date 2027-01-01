<?php

declare(strict_types=1);

namespace RealUptime\Errors\Tests\Laravel;

use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\SyncQueue;
use PHPUnit\Framework\TestCase;
use RealUptime\Errors\Client;
use RealUptime\Errors\Laravel\CapturingExceptionHandler;
use RealUptime\Errors\Laravel\ErrorsServiceProvider;
use RealUptime\Errors\Transport;

/**
 * Boots a minimal real Laravel Application (not a mock) and registers the
 * provider through it, the way `composer test` in a Laravel app actually
 * would. Verifies the two integration points the README promises: the
 * exception handler decoration captures without changing behavior, and
 * the JobFailed listener is wired.
 */
final class ErrorsServiceProviderTest extends TestCase
{
    protected function tearDown(): void
    {
        Client::reset();
    }

    private function bootApp(array $config): Application
    {
        $app = new Application(sys_get_temp_dir());
        $app->singleton('events', fn () => new Dispatcher($app));
        $app->instance('config', new \Illuminate\Config\Repository(['realuptime-errors' => $config]));

        // A minimal handler stub so extend() has something to decorate.
        $app->singleton(ExceptionHandlerContract::class, fn () => new class implements ExceptionHandlerContract {
            public array $reported = [];
            public function report(\Throwable $e): void
            {
                $this->reported[] = $e;
            }
            public function shouldReport(\Throwable $e): bool
            {
                return true;
            }
            public function render($request, \Throwable $e)
            {
                return null;
            }
            public function renderForConsole($output, \Throwable $e): void
            {
            }
        });

        $provider = new ErrorsServiceProvider($app);
        $provider->register();
        $provider->boot();

        return $app;
    }

    public function testBootInitializesTheClientSingletonFromConfig(): void
    {
        $this->bootApp(['dsn' => 'https://example.test/ingest', 'release' => 'v1.2.3']);
        $this->assertNotNull(Client::instance());
    }

    public function testBootWithoutADsnLeavesTheSdkUninitialized(): void
    {
        $this->bootApp(['dsn' => '']);
        $this->assertNull(Client::instance());
    }

    public function testDecoratedHandlerCapturesThenDelegatesToTheOriginal(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);

        $sent = [];
        $reflection = new \ReflectionClass(Client::instance());
        $transportProp = $reflection->getProperty('transport');
        $transportProp->setValue(Client::instance(), new Transport(
            'https://example.test/ingest',
            httpPost: function (string $url, string $body) use (&$sent): array {
                $sent[] = json_decode($body, true);
                return ['status' => 200, 'body' => '{"accepted":1,"droppedOverQuota":0,"overQuota":false}'];
            },
            log: static function (): void {
            },
        ));

        $handler = $app->make(ExceptionHandlerContract::class);
        $this->assertInstanceOf(CapturingExceptionHandler::class, $handler);

        $exception = new \RuntimeException('boom');
        $handler->report($exception);

        $this->assertCount(1, $sent);
        $this->assertSame('boom', $sent[0]['events'][0]['message']);
    }

    /** @return \ArrayObject<int, array<string, mixed>> */
    private function recordEvents(): \ArrayObject
    {
        $events = new \ArrayObject();
        (new \ReflectionClass(Client::class))->getProperty('transport')->setValue(Client::instance(), new Transport(
            'https://example.test/ingest',
            httpPost: static function (string $url, string $body) use ($events): array {
                foreach (json_decode($body, true)['events'] as $event) {
                    $events[$event['message']] = $event['user']['id'] ?? null;
                }
                return ['status' => 200, 'body' => '{"accepted":1,"droppedOverQuota":0,"overQuota":false}'];
            },
            log: static function (): void {
            },
        ));
        return $events;
    }

    private function runSyncJob(Application $app, \Closure $job): void
    {
        $app->instance('realuptime.test-job', new class ($job) {
            public function __construct(private readonly \Closure $job)
            {
            }
            public function fire(): void
            {
                ($this->job)();
            }
        });
        $queue = new SyncQueue();
        $queue->setContainer($app);
        $queue->setConnectionName('sync');
        $queue->push('realuptime.test-job');
    }

    public function testEveryOctaneRequestStartsWithACleanScope(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);
        $events = $this->recordEvents();
        $client = Client::instance();
        foreach (['RequestReceived', 'TaskReceived', 'TickReceived'] as $name) {
            $client->setUser(['id' => 'alice']);
            $app->make('events')->dispatch('Laravel\Octane\Events\\' . $name);
            $client->captureMessage($name);
        }
        $client->flush();
        $this->assertSame(['RequestReceived' => null, 'TaskReceived' => null, 'TickReceived' => null], $events->getArrayCopy());
    }

    public function testEveryWorkerJobStartsWithACleanScope(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);
        $events = $this->recordEvents();
        $client = Client::instance();
        $job = $this->createStub(Job::class);

        $app->make('events')->dispatch(new JobProcessing('redis', $job));
        $client->setUser(['id' => 'alice']);
        $app->make('events')->dispatch(new JobFailed('redis', $job, new \RuntimeException('failed')));
        $client->captureMessage('reported after the job');
        $app->make('events')->dispatch(new Looping('redis', 'default'));
        $client->captureMessage('between jobs');
        $client->setUser(['id' => 'bob']);
        $app->make('events')->dispatch(new JobProcessing('redis', $job));
        $client->captureMessage('next job');
        $client->flush();

        $this->assertSame(
            ['failed' => 'alice', 'reported after the job' => 'alice', 'between jobs' => null, 'next job' => null],
            $events->getArrayCopy(),
        );
    }

    public function testASyncJobGivesTheRequestItsScopeBack(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);
        $app->instance(DispatcherContract::class, $app->make('events'));
        $events = $this->recordEvents();
        $client = Client::instance();
        $client->setUser(['id' => 'alice']);

        $this->runSyncJob($app, static function () use ($client): void {
            $client->captureMessage('inherited');
            $client->setUser(['id' => 'bob']);
        });
        $client->captureMessage('after success');
        try {
            $this->runSyncJob($app, static function () use ($client): void {
                $client->setUser(['id' => 'bob']);
                throw new \RuntimeException('failed');
            });
            $this->fail('the job must throw');
        } catch (\RuntimeException) {
            $client->captureMessage('after failure');
        }
        $client->flush();

        $this->assertSame(
            ['inherited' => 'alice', 'after success' => 'alice', 'failed' => 'bob', 'after failure' => 'alice'],
            $events->getArrayCopy(),
        );
    }

    /** @return \ArrayObject<int, string> every message that was sent */
    private function recordMessages(): \ArrayObject
    {
        $messages = new \ArrayObject();
        (new \ReflectionClass(Client::class))->getProperty('transport')->setValue(Client::instance(), new Transport(
            'https://example.test/ingest',
            httpPost: static function (string $url, string $body) use ($messages): array {
                foreach (json_decode($body, true)['events'] as $event) {
                    $messages[] = $event['message'];
                }
                return ['status' => 200, 'body' => '{}'];
            },
        ));
        return $messages;
    }

    public function testAFailedWorkerJobIsReportedOnce(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);
        $messages = $this->recordMessages();
        $events = $app->make('events');
        $handler = $app->make(ExceptionHandlerContract::class);
        $job = $this->createStub(Job::class);
        $shared = new \RuntimeException('failed');

        $events->dispatch(new JobProcessing('redis', $job));
        $handler->report($shared);
        $this->assertCount(1, $messages, 'an attempt that is tried again');
        $events->dispatch(new JobProcessing('redis', $job));
        $events->dispatch(new JobFailed('redis', $job, $shared));
        $handler->report($shared);
        $this->assertCount(2, $messages, 'the last attempt');
        $handler->report($shared);
        $this->assertCount(3, $messages, 'the same object reported again later');
        foreach ([1, 2] as $ignored) {
            $events->dispatch(new JobProcessing('redis', $job));
            $events->dispatch(new JobFailed('redis', $job, $shared));
        }
        $this->assertCount(5, $messages, 'the same object thrown by two more jobs');
        $events->dispatch(new JobProcessing('redis', $job));
        $handler->report($shared);
        $this->assertCount(6, $messages, 'the same object in a job that did not fail for good');
    }

    public function testAFailedSyncJobIsReportedOnce(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);
        $app->instance(DispatcherContract::class, $app->make('events'));
        $messages = $this->recordMessages();
        try {
            $this->runSyncJob($app, fn () => $this->runSyncJob($app, static fn () => throw new \RuntimeException('failed')));
            $this->fail('the job must throw');
        } catch (\RuntimeException $e) {
            $app->make(ExceptionHandlerContract::class)->report($e);
        }

        $this->assertSame(['failed'], $messages->getArrayCopy());
    }

    public function testOctaneSendsAfterTheResponse(): void
    {
        $app = $this->bootApp(['dsn' => 'https://example.test/ingest']);
        $messages = $this->recordMessages();
        foreach (['RequestTerminated', 'WorkerErrorOccurred'] as $i => $end) {
            $app->make('events')->dispatch('Laravel\Octane\Events\RequestReceived');
            Client::instance()->captureMessage($end);
            $this->assertCount($i, $messages);
            $app->make('events')->dispatch('Laravel\Octane\Events\\' . $end);
            $this->assertCount($i + 1, $messages);
        }
    }
}
