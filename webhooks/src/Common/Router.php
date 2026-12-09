<?php

declare(strict_types=1);

namespace Nomba\WebhooksExample\Common;

/**
 * Hand-rolled method+path dispatcher. No regex-building library: `{name}`
 * path segments become named PCRE capture groups at registration time.
 */
final class Router
{
    /** @var array<string, list<array{pattern: string, handler: \Closure}>> */
    private array $routes = [];

    public function get(string $path, \Closure $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, \Closure $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    private function add(string $method, string $path, \Closure $handler): void
    {
        $pattern = implode('/', array_map(
            static function (string $segment): string {
                if (preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/', $segment, $m) === 1) {
                    return '(?P<' . $m[1] . '>[^/]+)';
                }

                return preg_quote($segment, '#');
            },
            explode('/', $path)
        ));

        $this->routes[$method][] = [
            'pattern' => '#^' . $pattern . '$#',
            'handler' => $handler,
        ];
    }

    /**
     * @return array{0: \Closure, 1: array<string,string>}
     */
    public function match(string $method, string $path): array
    {
        foreach ($this->routes[$method] ?? [] as $route) {
            if (preg_match($route['pattern'], $path, $matches) === 1) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = $value;
                    }
                }

                return [$route['handler'], $params];
            }
        }

        throw new RouteNotFoundException("No route matches {$method} {$path}");
    }
}
