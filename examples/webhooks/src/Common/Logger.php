<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Common;

final class Logger
{
    public function __construct(private readonly string $context)
    {
    }

    // All three levels go through error_log(): echo would write into the HTTP response body
    // under PHP's built-in `php -S` server (there is no separate stdout per request), and
    // STDERR is undefined under that SAPI, so error_log() is the one mechanism that reliably
    // reaches the console/log destination under every PHP SAPI.
    public function log(string $message): void
    {
        error_log($this->format('LOG', $message));
    }

    public function warn(string $message): void
    {
        error_log($this->format('WARN', $message));
    }

    public function error(string $message): void
    {
        error_log($this->format('ERROR', $message));
    }

    private function format(string $level, string $message): string
    {
        return sprintf(
            '[ExampleServer] %d  - %s     %s [%s] %s',
            getmypid(),
            date('m/d/Y, h:i:s A'),
            str_pad($level, 7),
            $this->context,
            $message,
        );
    }
}
