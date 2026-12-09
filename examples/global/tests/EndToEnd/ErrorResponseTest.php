<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\EndToEnd;

use PHPUnit\Framework\TestCase;

/**
 * Regression test for the Important finding from the whole-branch review: the generic
 * \Throwable catch in public/index.php used to send the raw exception message straight back
 * to the caller, which is reachable by any unauthenticated caller (e.g. a malformed
 * /v1/webhooks/global-collections body with a numeric transactionId trips a TypeError in
 * CollectionsService::getInflowTransaction(string $transactionId)). This boots the real app
 * through PHP's built-in server -- the same way `composer start` runs it -- and asserts the
 * response body carries a generic message while the real detail still reaches the log.
 */
final class ErrorResponseTest extends TestCase
{
    private \Closure|null $process = null;
    private string $errorLogFile;
    private int $port;

    protected function tearDown(): void
    {
        if ($this->process !== null) {
            ($this->process)();
        }
        if (isset($this->errorLogFile) && is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }
    }

    public function testUnexpectedTypeErrorReturnsGenericBodyButLogsRealDetail(): void
    {
        $this->port = random_int(20000, 60000);
        $this->errorLogFile = sys_get_temp_dir() . '/global-example-e2e-' . bin2hex(random_bytes(6)) . '.log';

        $docroot = dirname(__DIR__, 2) . '/public';
        $cmd = sprintf(
            'php -d error_log=%s -S 127.0.0.1:%d -t %s %s/index.php',
            escapeshellarg($this->errorLogFile),
            $this->port,
            escapeshellarg($docroot),
            escapeshellarg($docroot),
        );

        $handle = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, [
            'NOMBA_ACCOUNT_ID' => 'acc',
            'NOMBA_CLIENT_ID' => 'cid',
            'NOMBA_CLIENT_SECRET' => 'secret',
            'NOMBA_WEBHOOK_SECRET' => 'whsec',
            'DATABASE_PATH' => ':memory:',
            'PATH' => getenv('PATH') ?: '',
        ]);
        self::assertIsResource($handle);
        $this->process = static function () use ($handle, $pipes): void {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($handle);
            proc_close($handle);
        };

        $this->waitForServer($this->port);

        $body = json_encode(['transactionId' => 12345]);
        $response = @file_get_contents("http://127.0.0.1:{$this->port}/v1/webhooks/global-collections", false, stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $body,
                'ignore_errors' => true,
            ],
        ]));

        self::assertNotFalse($response, 'Expected a response from the dev server');
        $decoded = json_decode((string) $response, true);

        self::assertIsArray($decoded);
        self::assertSame(500, $decoded['statusCode']);
        self::assertSame('Internal Server Error', $decoded['message']);
        self::assertStringNotContainsString('TypeError', (string) $response);
        self::assertStringNotContainsString('getInflowTransaction', (string) $response);

        $logged = (string) file_get_contents($this->errorLogFile);
        self::assertStringContainsString('getInflowTransaction', $logged);
    }

    private function waitForServer(int $port): void
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }

        self::fail('Dev server did not start in time');
    }
}
