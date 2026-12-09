<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Tests\Common;

use Nomba\WebhooksExample\Common\Router;
use Nomba\WebhooksExample\Common\RouteNotFoundException;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesStaticRoute(): void
    {
        $router = new Router();
        $router->get('/health', fn () => ['ok' => true]);
        [$handler, $params] = $router->match('GET', '/health');
        $this->assertSame(['ok' => true], $handler());
        $this->assertSame([], $params);
    }

    public function testMatchesRouteWithPathParam(): void
    {
        $router = new Router();
        $router->get('/accounts/{account_id}', fn () => null);
        [, $params] = $router->match('GET', '/accounts/abc-123');
        $this->assertSame(['account_id' => 'abc-123'], $params);
    }

    public function testThrowsRouteNotFoundForUnknownPath(): void
    {
        $router = new Router();
        $router->get('/health', fn () => null);
        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/nope');
    }

    public function testMethodIsPartOfTheMatch(): void
    {
        $router = new Router();
        $router->get('/health', fn () => null);
        $this->expectException(RouteNotFoundException::class);
        $router->match('POST', '/health');
    }

    public function testLiteralDotInPathSegmentIsNotTreatedAsRegexMetacharacter(): void
    {
        $router = new Router();
        $router->get('/files/a.txt', fn () => 'exact');

        // Same segment count and slash position as the registered route; only
        // the literal "." is swapped for a literal "X". This only fails to
        // match if "." is actually escaped (not left as a regex wildcard).
        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/files/aXtxt');
    }

    public function testLiteralDotInPathSegmentStillMatchesTheLegitimatePath(): void
    {
        $router = new Router();
        $router->get('/files/a.txt', fn () => 'exact');
        [$handler, $params] = $router->match('GET', '/files/a.txt');
        $this->assertSame('exact', $handler());
        $this->assertSame([], $params);
    }

    public function testPostRouteDoesNotMatchGet(): void
    {
        $router = new Router();
        $router->post('/accounts', fn () => 'created');
        [$handler] = $router->match('POST', '/accounts');
        $this->assertSame('created', $handler());
        $this->expectException(RouteNotFoundException::class);
        $router->match('GET', '/accounts');
    }
}
