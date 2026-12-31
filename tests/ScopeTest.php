<?php

declare(strict_types=1);

namespace RealUptime\Errors\Tests;

use PHPUnit\Framework\TestCase;
use RealUptime\Errors\Client;
use RealUptime\Errors\Transport;

final class ScopeTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $events = [];

    private function client(): Client
    {
        return new Client(dsn: 'https://example.test/ingest', transport: new Transport(
            'https://example.test/ingest',
            httpPost: function (string $url, string $body): array {
                array_push($this->events, ...json_decode($body, true)['events']);
                return ['status' => 200, 'body' => '{"accepted":1,"droppedOverQuota":0,"overQuota":false}'];
            },
            log: static function (): void {
            },
        ));
    }

    public function testOverlappingFibersKeepTheirOwnScope(): void
    {
        $client = $this->client();
        $client->setTag('service', 'shop');
        $client->setContext('region', 'eu');
        $request = static function (string $user) use ($client): void {
            $client->setUser(['id' => $user]);
            $client->setTag('tenant', $user);
            $client->setContext('cart', $user);
            $client->addBreadcrumb($user);
            \Fiber::suspend();
            $client->captureMessage($user);
        };
        $alice = new \Fiber($request);
        $bob = new \Fiber($request);
        $alice->start('alice');
        $bob->start('bob');
        $alice->resume();
        $bob->resume();
        $client->captureMessage('outside');
        $client->flush();

        $this->assertSame(['alice', 'bob', 'outside'], array_column($this->events, 'message'));
        foreach (['alice', 'bob'] as $i => $user) {
            $this->assertSame(['id' => $user], $this->events[$i]['user']);
            $this->assertSame(['service' => 'shop', 'tenant' => $user], $this->events[$i]['tags']);
            $this->assertSame(['region' => 'eu', 'cart' => $user], $this->events[$i]['context']);
            $this->assertSame([$user], array_column($this->events[$i]['breadcrumbs'], 'message'));
        }
        $this->assertArrayNotHasKey('user', $this->events[2]);
        $this->assertSame(['service' => 'shop'], $this->events[2]['tags']);
    }

    public function testAFiberStartsWithTheScopeOutsideOfFibers(): void
    {
        $client = $this->client();
        $client->setUser(['id' => 'alice']);
        (new \Fiber(static fn () => $client->captureMessage('in a fiber')))->start();
        $client->flush();
        $this->assertSame(['id' => 'alice'], $this->events[0]['user']);
    }

    public function testStartScopeKeepsOnlyTheStartupTagsAndContext(): void
    {
        $client = $this->client();
        $client->setTag('service', 'worker');
        $client->setContext('region', 'eu');
        foreach (['alice', null] as $user) {
            $client->startScope();
            if ($user !== null) {
                $client->setUser(['id' => $user]);
                $client->setTag('tenant', $user);
                $client->setContext('cart', $user);
                $client->addBreadcrumb($user);
            }
            $client->captureMessage((string) $user);
        }
        $client->flush();
        $this->assertSame(['id' => 'alice'], $this->events[0]['user']);
        $this->assertArrayNotHasKey('user', $this->events[1]);
        $this->assertSame(['service' => 'worker'], $this->events[1]['tags']);
        $this->assertSame(['region' => 'eu'], $this->events[1]['context']);
        $this->assertNull($this->events[1]['breadcrumbs']);
    }

    public function testStartScopeInAReusedFiberLeavesOthersAlone(): void
    {
        $client = $this->client();
        $client->setUser(['id' => 'main']);
        $fiber = new \Fiber(static function () use ($client): void {
            $client->setUser(['id' => 'alice']);
            $client->startScope();
            $client->captureMessage('second');
        });
        $fiber->start();
        $client->captureMessage('main');
        $client->flush();
        $this->assertArrayNotHasKey('user', $this->events[0]);
        $this->assertSame(['id' => 'main'], $this->events[1]['user']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testACoroutineStartsWithTheScopeOfTheOneThatStartedIt(): void
    {
        $this->fakeSwoole();
        \Swoole\Coroutine::$contexts = [1 => new \ArrayObject(), 2 => new \ArrayObject(), 3 => new \ArrayObject(), 4 => new \ArrayObject()];
        \Swoole\Coroutine::$parents = [1 => -1, 2 => 1, 3 => 1, 4 => 2];
        $client = $this->client();
        foreach ([1, 2, 3] as $id) {
            \Swoole\Coroutine::$id = $id;
            if ($id === 1) {
                $client->setTag('service', 'shop');
            } else {
                $client->setUser(['id' => "user $id"]);
            }
        }
        foreach ([2, 3, 4, 1, 0] as $id) {
            \Swoole\Coroutine::$id = $id;
            $client->captureMessage((string) $id);
        }
        $client->flush();
        $this->assertSame(
            ['user 2', 'user 3', 'user 2', null, null],
            array_map(static fn (array $event): ?string => $event['user']['id'] ?? null, $this->events),
        );
        $this->assertSame(
            ['shop', 'shop', 'shop', 'shop', null],
            array_map(static fn (array $event): ?string => $event['tags']['service'] ?? null, $this->events),
        );
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    #[\PHPUnit\Framework\Attributes\TestWith([1])]
    public function testACoroutineThatOutlivesItsJobDoesNotGetTheNextJobsUser(int $loop): void
    {
        $this->fakeSwoole();
        \Swoole\Coroutine::$contexts = [1 => new \ArrayObject()];
        \Swoole\Coroutine::$parents = [1 => -1];
        \Swoole\Coroutine::$last = 1;
        $client = $this->client();
        \Swoole\Coroutine::$id = $loop;
        $client->setTag('service', 'shop');
        foreach ([2 => 'alice', 4 => 'bob'] as $id => $user) {
            $client->startScope();
            $client->setUser(['id' => $user]);
            $client->setTag('tenant', $user);
            \Swoole\Coroutine::$contexts += [$id => new \ArrayObject(), $id + 1 => new \ArrayObject()];
            \Swoole\Coroutine::$parents += [$id => $loop === 0 ? -1 : $loop, $id + 1 => $id];
            \Swoole\Coroutine::$last = $id + 1;
        }
        foreach ([3, 2, 5, 4] as $id) {
            \Swoole\Coroutine::$id = $id;
            $client->captureMessage((string) $id);
        }
        $client->flush();
        $this->assertSame(
            [null, null, 'bob', 'bob'],
            array_map(static fn (array $event): ?string => $event['user']['id'] ?? null, $this->events),
        );
        $this->assertSame(['service' => 'shop'], $this->events[0]['tags']);
        $this->assertSame(['service' => 'shop', 'tenant' => 'bob'], $this->events[2]['tags']);
    }

    private function fakeSwoole(): void
    {
        if (class_exists('Swoole\Coroutine', false)) {
            $this->markTestSkipped('the real Swoole is loaded');
        }
        eval('namespace Swoole; final class Coroutine {
            public static int $id = 0;
            public static int $last = 0;
            public static array $contexts = [];
            public static array $parents = [];
            public static function getCid(): int { return self::$id; }
            public static function stats(): array { return ["coroutine_last_cid" => self::$last]; }
            public static function getContext(?int $id = null): ?object { return self::$contexts[$id ?? self::$id] ?? null; }
            public static function getPcid(?int $id = null): int|false { return self::$parents[$id ?? self::$id] ?? false; }
        }');
    }
}
