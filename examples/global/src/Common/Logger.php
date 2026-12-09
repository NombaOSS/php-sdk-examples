<?php

declare(strict_types=1);

namespace Nomba\GlobalExample\Common;

final class Logger
{
    public function __construct(private readonly string $context)
    {
    }

    public function log(string $message): void
    {
        echo $this->format('LOG', $message) . PHP_EOL;
    }

    public function warn(string $message): void
    {
        echo $this->format('WARN', $message) . PHP_EOL;
    }

    // error_log() keeps error output separate from request/log output, and unlike STDERR
    // works under every SAPI (STDERR is undefined under PHP's built-in cli-server workers).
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
