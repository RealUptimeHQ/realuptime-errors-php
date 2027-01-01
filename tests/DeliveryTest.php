<?php

declare(strict_types=1);

namespace RealUptime\Errors\Tests;

use PHPUnit\Framework\TestCase;

/** When a report is sent, and how long the app waits for it. */
final class DeliveryTest extends TestCase
{
    private const EVENTS = '/api/errors/v1/ingest/rue_test';

    /** @var resource a service that accepts and never answers */
    private $silent;
    private string $dsn;
    /** @var list<string> */
    private array $files = [];
    /** @var list<resource> */
    private array $processes = [];

    protected function setUp(): void
    {
        $this->silent = stream_socket_server('tcp://127.0.0.1:0');
        $this->dsn = 'http://' . stream_socket_get_name($this->silent, false) . self::EVENTS;
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        array_map('unlink', $this->files);
        fclose($this->silent);
    }

    private function program(string $body): string
    {
        $file = tempnam(sys_get_temp_dir(), 'realuptime');
        file_put_contents($file, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n{$body}");
        return $this->files[] = $file;
    }

    /** @return array{0: string, 1: float} output and seconds */
    private function runScript(string $body): array
    {
        $started = microtime(true);
        $process = proc_open([PHP_BINARY, $this->program($body)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['no_proxy' => '127.0.0.1'] + getenv());
        $output = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);
        return [$output, microtime(true) - $started];
    }

    /** @return array{0: string, 1: float} status line and seconds of one request to PHP's own web server */
    private function request(string $body): array
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $this->processes[] = proc_open([PHP_BINARY, '-S', $address, $this->program($body)], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, ['no_proxy' => '127.0.0.1'] + getenv());
        for ($i = 0; $i < 200 && ($connection = @stream_socket_client('tcp://' . $address)) === false; $i++) {
            usleep(20_000);
        }
        $started = microtime(true);
        fwrite($connection, "GET / HTTP/1.0\r\n\r\n");
        $answer = (string) stream_get_contents($connection);
        return [strtok($answer, "\r"), microtime(true) - $started];
    }

    public function testBehindAWebServerTheVisitorHasTheWholeResponseBeforeAReportIsSent(): void
    {
        [$output, $seconds] = $this->runScript(<<<PHP
            function fastcgi_finish_request() { echo 'finished ', session_status() === PHP_SESSION_ACTIVE ? 'locked' : 'unlocked', ';'; return true; }
            ob_start();
            session_start(['save_path' => sys_get_temp_dir()]);
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}', deferDelivery: true);
            \$started = microtime(true);
            \RealUptime\Errors\Client::instance()->captureMessage('one');
            register_shutdown_function(function () { echo 'app;'; });
            echo microtime(true) - \$started < 0.5 ? 'fast;' : 'slow;';
            PHP);

        $this->assertSame('fast;app;finished unlocked;', $output);
        $this->assertGreaterThan(2.5, $seconds);
        $this->assertLessThan(6.0, $seconds);
    }

    public function testASessionHandlerThatFailsDoesNotHoldTheResponse(): void
    {
        [$output] = $this->runScript(<<<PHP
            function fastcgi_finish_request() { echo 'finished;'; return true; }
            class Broken extends SessionHandler { public function write(string \$id, string \$data): bool { throw new RuntimeException('no store'); } }
            ob_start();
            session_set_save_handler(new Broken(), false);
            session_start(['save_path' => sys_get_temp_dir()]);
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}', deferDelivery: true);
            \RealUptime\Errors\Client::instance()->captureMessage('one');
            PHP);

        $this->assertStringStartsWith('finished;', $output);
    }

    /** @return iterable<string, array{0: string}> */
    public static function waysToEnd(): iterable
    {
        yield 'normally' => [''];
        yield 'with exit' => ['exit;'];
        yield 'with a fatal error' => ["ini_set('memory_limit', '8M'); str_repeat('x', 90_000_000);"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('waysToEnd')]
    public function testAReportIsSentAfterAShutdownFunctionThatExits(string $end): void
    {
        [$output] = $this->runScript(<<<PHP
            function fastcgi_finish_request() { fwrite(STDOUT, 'finished;'); return true; }
            ini_set('display_errors', '0');
            register_shutdown_function(function () { fwrite(STDOUT, 'app;'); exit; });
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}', deferDelivery: true);
            \RealUptime\Errors\Client::instance()->captureMessage('one');
            {$end}
            PHP);

        $this->assertSame('app;finished;', $output);
        $this->assertNotFalse(@stream_socket_accept($this->silent, 0), 'the report was not sent');
    }

    /** @return iterable<string, array{0: string}> */
    public static function platformsThatStopAfterTheResponse(): iterable
    {
        yield 'AWS Lambda' => ['AWS_LAMBDA_FUNCTION_NAME'];
        yield 'Google Cloud Run' => ['K_SERVICE'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('platformsThatStopAfterTheResponse')]
    public function testWhereNothingRunsAfterTheResponseACaptureSendsAtOnce(string $variable): void
    {
        [$output] = $this->runScript(<<<PHP
            putenv('{$variable}=app');
            function fastcgi_finish_request() { echo 'finished;'; return true; }
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}', deferDelivery: true);
            \RealUptime\Errors\Client::instance()->deferDelivery();
            \$started = microtime(true);
            \RealUptime\Errors\Client::instance()->captureMessage('one');
            echo round(microtime(true) - \$started);
            PHP);

        $this->assertSame('3', $output);
    }

    public function testNothingIsFinishedEarlyWithoutAReport(): void
    {
        [$output] = $this->runScript(<<<PHP
            function fastcgi_finish_request() { echo 'finished;'; return true; }
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}', deferDelivery: true);
            echo 'app;';
            PHP);

        $this->assertSame('app;', $output);
    }

    public function testWhereTheResponseCannotBeFinishedTheVisitorWaitsASecondAtMost(): void
    {
        [$status, $seconds] = $this->request(<<<PHP
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}');
            \RealUptime\Errors\install_exception_handler();
            throw new RuntimeException('boom');
            PHP);

        $this->assertStringContainsString('500', $status);
        $this->assertGreaterThan(0.5, $seconds);
        $this->assertLessThan(3.0, $seconds);
    }

    public function testAMissingDsnDoesNotBreakAWebPage(): void
    {
        [$status] = $this->request("\\RealUptime\\Errors\\Client::init(dsn: ''); echo 'page';");

        $this->assertStringContainsString('200', $status);
    }

    public function testOnTheCommandLineOneCaptureWaitsThreeSecondsAndTheNextNone(): void
    {
        [$output] = $this->runScript(<<<PHP
            \RealUptime\Errors\Client::init(dsn: '{$this->dsn}');
            foreach ([1, 2] as \$i) {
                \$started = microtime(true);
                \RealUptime\Errors\Client::instance()->captureMessage('one');
                echo round(microtime(true) - \$started), ' ';
            }
            PHP);

        $this->assertSame('3 0 ', $output);
    }
}
