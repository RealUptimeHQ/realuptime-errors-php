<?php

declare(strict_types=1);

namespace RealUptime\Errors\Tests;

use PHPUnit\Framework\TestCase;
use RealUptime\Errors\Client;
use RealUptime\Errors\Transport;
use RealUptime\Errors\WireContract;

final class TransportTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $batches = [];
    /** @var array<int, string> */
    private array $logs = [];
    private int $calls = 0;
    private int $status = 0;
    private float $now = 0.0;

    /** An intake that refuses any batch holding an event named "big". */
    private function transport(): Transport
    {
        return new Transport(
            'https://example.test/ingest',
            httpPost: function (string $url, string $body): array {
                $this->calls++;
                if ($this->status !== 0) {
                    return ['status' => $this->status, 'body' => '{}'];
                }
                $batch = json_decode($body, true);
                if (in_array('big', array_column($batch['events'], 'message'), true)) {
                    return ['status' => 413, 'body' => '{"reason":"oversize_body"}'];
                }
                $this->batches[] = $batch;
                return ['status' => 200, 'body' => '{}'];
            },
            now: fn (): float => $this->now,
            log: function (string $message): void {
                $this->logs[] = $message;
            },
        );
    }

    /** @return array<int, string> */
    private function accepted(): array
    {
        return array_column(array_merge(...array_column($this->batches, 'events')), 'message');
    }

    public function testOnlyTheEventThatIsTooLargeIsDropped(): void
    {
        $transport = $this->transport();
        $this->status = 503;
        $names = array_map(static fn (int $i): string => $i === 17 ? 'big' : "e{$i}", range(0, 59));
        foreach ($names as $name) {
            $transport->enqueue(['message' => $name]);
        }
        $this->status = 0;
        $this->now = 6.0;
        $transport->flush();

        $this->assertSame(array_values(array_diff($names, ['big'])), $this->accepted());
        $this->assertSame(1, array_sum(array_column($this->batches, 'droppedClient')));
        $this->assertCount(1, array_filter($this->logs, static fn (string $l): bool => str_contains($l, 'too large')));
        $calls = $this->calls;
        $this->now = 1000.0;
        $transport->flush();
        $this->assertSame($calls, $this->calls);
    }

    public function testABodyOverTheLimitIsNeverSent(): void
    {
        $transport = $this->transport();
        $transport->enqueue(['message' => str_repeat('x', WireContract::MAX_BATCH_BYTES)]);
        $transport->enqueue(['message' => 'small']);
        $this->assertSame(['small'], $this->accepted());
        $this->assertSame(1, $this->calls);
    }

    public function testAnEventKeepsItsIdWhenItIsSentAgain(): void
    {
        $seen = [];
        $transport = new Transport(
            'https://example.test/ingest',
            httpPost: function (string $url, string $body) use (&$seen): array {
                $seen[] = array_column(json_decode($body, true)['events'], 'eventId');
                if (count($seen) === 1) {
                    throw new \RuntimeException('the answer was lost');
                }
                return ['status' => 200, 'body' => '{}'];
            },
            now: fn (): float => $this->now,
            log: static function (string $message): void {
            },
        );
        $client = new Client(dsn: 'https://example.test/ingest', transport: $transport);
        $client->captureMessage('a');
        $this->now = 6.0;
        $client->captureMessage('b');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $seen[0][0]);
        $this->assertSame($seen[0][0], $seen[1][0]);
        $this->assertNotSame($seen[0][0], $seen[1][1]);
    }
}
