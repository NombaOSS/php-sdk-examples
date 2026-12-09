<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests\Common;

use Nomba\WebhooksExample\Common\Logger;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    private string $originalErrorLog;
    private string $errorLogFile;

    protected function setUp(): void
    {
        $this->originalErrorLog = (string) ini_get('error_log');
        $this->errorLogFile = sys_get_temp_dir() . '/logger-test-' . bin2hex(random_bytes(6)) . '.log';
        ini_set('error_log', $this->errorLogFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->originalErrorLog);
        if (is_file($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }
    }

    public function testLogWritesContextAndMessageViaErrorLog(): void
    {
        $logger = new Logger('Test');
        $logger->log('hello');

        $contents = (string) file_get_contents($this->errorLogFile);
        $this->assertMatchesRegularExpression(
            '/\[ExampleServer\] \d+  - \d{2}\/\d{2}\/\d{4}, \d{2}:\d{2}:\d{2} [AP]M {5}LOG {5}\[Test\] hello/',
            $contents,
        );
    }

    public function testWarnWritesLevelViaErrorLog(): void
    {
        $logger = new Logger('Test');
        $logger->warn('careful');

        $contents = (string) file_get_contents($this->errorLogFile);
        $this->assertMatchesRegularExpression('/WARN    \[Test\] careful/', $contents);
    }

    /**
     * Regression test for the Critical finding from the whole-branch review: log()/warn() used
     * to `echo`, which under PHP's built-in `php -S` dev server writes straight into the current
     * request's HTTP response body (there is no separate stdout per request). That made every
     * response invalid JSON, including real webhook deliveries. This asserts nothing lands on
     * the output buffer/stdout stream, which is what a response body is actually built from.
     */
    public function testLogAndWarnProduceNoOutputThatWouldLeakIntoAResponseBody(): void
    {
        $logger = new Logger('Test');

        ob_start();
        $logger->log('hello');
        $logger->warn('careful');
        $output = ob_get_clean();

        $this->assertSame('', $output);
    }
}
