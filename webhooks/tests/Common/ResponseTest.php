<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests\Common;

use Nomba\WebhooksExample\Common\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testSuccessWrapsDataWithEnvelope(): void
    {
        $result = Response::success(['x' => 1]);
        $this->assertSame(200, $result['status']);
        $this->assertSame('success', $result['body']['status']);
        $this->assertSame('Request successful', $result['body']['message']);
        $this->assertSame(['x' => 1], $result['body']['data']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $result['body']['timestamp']);
    }

    public function testErrorIncludesReasonPhrase(): void
    {
        $result = Response::error(404, 'not found');
        $this->assertSame(404, $result['status']);
        $this->assertSame(404, $result['body']['statusCode']);
        $this->assertSame('not found', $result['body']['message']);
        $this->assertSame('Not Found', $result['body']['error']);
    }
}
