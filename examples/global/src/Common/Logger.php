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

    // Written to STDERR so error output stays separate from request/log output.
    public function error(string $message): void
    {
        fwrite(STDERR, $this->format('ERROR', $message) . PHP_EOL);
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
