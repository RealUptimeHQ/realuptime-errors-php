<?php

declare(strict_types=1);

namespace RealUptime\Errors\Tests;

use PHPUnit\Framework\TestCase;

/** install_exception_handler() reports a crash and leaves it a crash. */
final class ExceptionHandlerTest extends TestCase
{
    private const CRASH = 'function risky() { throw new RuntimeException("boom", 3, new LogicException("inner")); } risky();';

    /** @return array{0: int, 1: string, 2: list<string>} exit code, output, messages that arrived */
    private function runProgram(string $before, bool $install = true): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $dsn = 'http://' . stream_socket_get_name($server, false) . '/api/errors/v1/ingest/rue_test';
        $file = tempnam(sys_get_temp_dir(), 'realuptime');
        file_put_contents($file, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n{$before}\n"
            . ($install ? "\\RealUptime\\Errors\\Client::init(dsn: '{$dsn}'); \\RealUptime\\Errors\\install_exception_handler();" : '')
            . "\n" . self::CRASH);
        $command = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', $file];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['no_proxy' => '127.0.0.1'] + getenv());
        try {
            $messages = [];
            if ($install && ($connection = @stream_socket_accept($server, 20)) !== false) {
                $length = 0;
                while (($line = fgets($connection)) !== false && trim($line) !== '') {
                    if (stripos($line, 'content-length:') === 0) {
                        $length = (int) trim(substr($line, 15));
                    }
                    if (stripos($line, 'expect:') === 0) {
                        fwrite($connection, "HTTP/1.1 100 Continue\r\n\r\n");
                    }
                }
                $messages = array_column(json_decode((string) stream_get_contents($connection, $length), true)['events'], 'message');
                fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
                fclose($connection);
            }
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            return [proc_close($process), str_replace($file, 'program.php', $output), $messages];
        } finally {
            unlink($file);
        }
    }

    public function testACrashIsReportedAndEndsAsItDoesWithoutTheHandler(): void
    {
        [$plainCode, $plainOutput] = $this->runProgram('', false);
        [$code, $output, $messages] = $this->runProgram('');

        $this->assertSame(['boom'], $messages);
        $this->assertSame(255, $code);
        $this->assertSame($plainCode, $code);
        $this->assertStringContainsString('Uncaught LogicException: inner', $output);
        $this->assertSame($plainOutput, $output);
    }

    public function testAnEarlierHandlerStillDecidesHowTheProgramEnds(): void
    {
        [$code, $output, $messages] = $this->runProgram('set_exception_handler(function ($e) { echo "earlier: ", $e->getMessage(); exit(7); });');

        $this->assertSame(['boom'], $messages);
        $this->assertSame(7, $code);
        $this->assertSame('earlier: boom', $output);
    }

    public function testAnEarlierHandlerThatReturnsKeepsItsResult(): void
    {
        $earlier = 'set_exception_handler(function ($e) { echo "earlier: ", $e->getMessage(); });';
        [$plainCode, $plainOutput] = $this->runProgram($earlier, false);
        [$code, $output, $messages] = $this->runProgram($earlier);

        $this->assertSame(['boom'], $messages);
        $this->assertSame([$plainCode, $plainOutput], [$code, $output]);
    }

    public function testAnEarlierHandlerThatThrowsStillCrashesTheProgram(): void
    {
        [$code, $output, $messages] = $this->runProgram('set_exception_handler(function ($e) { throw new DomainException("from the earlier handler", 0, $e); });');

        $this->assertSame(['boom'], $messages);
        $this->assertSame(255, $code);
        $this->assertStringContainsString('DomainException: from the earlier handler', $output);
    }
}
