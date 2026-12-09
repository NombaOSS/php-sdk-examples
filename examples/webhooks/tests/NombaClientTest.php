<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests;

use Nomba\WebhooksExample\Config\Env;
use Nomba\WebhooksExample\NombaClient;
use PHPUnit\Framework\TestCase;

final class NombaClientTest extends TestCase
{
    public function testMakeBuildsAClientForTheConfiguredEnvironment(): void
    {
        $env = Env::fromArray(['NOMBA_ACCOUNT_ID' => 'acc', 'NOMBA_CLIENT_ID' => 'cid', 'NOMBA_CLIENT_SECRET' => 'secret', 'NOMBA_WEBHOOK_SECRET' => 'whsec', 'NOMBA_ENVIRONMENT' => 'sandbox']);
        $client = NombaClient::make($env);
        $this->assertSame('sandbox', $client->environment);
    }
}
