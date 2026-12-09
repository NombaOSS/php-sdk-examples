<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Tests\Common;

use Nomba\GlobalExample\Common\Logger;
use PHPUnit\Framework\TestCase;

final class LoggerTest extends TestCase
{
    public function testLogWritesContextAndMessage(): void
    {
        $logger = new Logger('Test');
        $this->expectOutputRegex('/\[ExampleServer\] \d+  - \d{2}\/\d{2}\/\d{4}, \d{2}:\d{2}:\d{2} [AP]M {5}LOG {5}\[Test\] hello\n/');
        $logger->log('hello');
    }

    public function testWarnWritesLevel(): void
    {
        $logger = new Logger('Test');
        $this->expectOutputRegex('/WARN    \[Test\] careful\n/');
        $logger->warn('careful');
    }
}
