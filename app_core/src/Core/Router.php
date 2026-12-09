<?php

declare(strict_types=1);

namespace App\Core;

use Throwable;

final class Router
{
    /** @var list<array{method: string, regex: string, handler: callable, middlewares: list<callable>}> */
    private array $routes = [];

    private string $corsOrigin;
    private Logger $logger;
    private bool $debug;

    public function __construct(string $corsOrigin = '', ?Logger $logger = null, bool $debug = false)
    {
        $this->corsOrigin = $corsOrigin;
        $this->logger = $logger ?? new Logger();
        $this->debug = $debug;
    }

    /**
     * @param list<callable> $middlewares
     */
    public function add(string $method, string $pattern, callable $handler, array $middlewares = []): void
    {
        $regex = preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'middlewares' => $middlewares,
        ];
    }

    /**
     * @param list<callable> $middlewares
     */
    public function get(string $pattern, callable $handler, array $middlewares = []): void
    {
        $this->add('GET', $pattern, $handler, $middlewares);
    }

    /**
     * @param list<callable> $middlewares
     */
    public function post(string $pattern, callable $handler, array $middlewares = []): void
    {
        $this->add('POST', $pattern, $handler, $middlewares);
    }

    /**
     * @param list<callable> $middlewares
     */
    public function patch(string $pattern, callable $handler, array $middlewares = []): void
    {
        $this->add('PATCH', $pattern, $handler, $middlewares);
    }

    /**
     * @param list<callable> $middlewares
     */
    public function delete(string $pattern, callable $handler, array $middlewares = []): void
    {
        $this->add('DELETE', $pattern, $handler, $middlewares);
    }

    public function dispatch(Request $request): Response
    {
        if ($request->method() === 'OPTIONS') {
            return $this->applyCors(new Response(204, []));
        }

        try {
            $pathMatches = false;
            foreach ($this->routes as $route) {
                if (!preg_match($route['regex'], $request->path(), $matches)) {
                    continue;
                }
                $pathMatches = true;
                if ($route['method'] !== $request->method()) {
                    continue;
                }

                $params = [];
                foreach ($matches as $key => $val) {
                    if (is_string($key)) {
                        $params[$key] = $val;
                    }
                }

                $context = null;
                foreach ($route['middlewares'] as $middleware) {
                    $result = $middleware($request, $params, $context);
                    if ($result instanceof Response) {
                        return $this->applyCors($result);
                    }
                    if ($result !== null) {
                        $context = $result;
                    }
                }

                $response = ($route['handler'])($request, $params, $context);
                if (!$response instanceof Response) {
                    $response = Response::ok($response);
                }
                return $this->applyCors($response);
            }

            if ($pathMatches) {
                return $this->applyCors(Response::error('method_not_allowed', 'HTTP method not allowed for this route.', 405));
            }

            return $this->applyCors(Response::error('not_found', 'Endpoint not found.', 404));
        } catch (HttpException $e) {
            return $this->applyCors(Response::error($e->errorCode(), $e->getMessage(), $e->status(), $e->details()));
        } catch (Throwable $e) {
            $this->logger->error('Unhandled API exception', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $msg = $this->debug ? $e->getMessage() : 'An unexpected server error occurred.';
            return $this->applyCors(Response::error('internal_error', $msg, 500));
        }
    }

    private function applyCors(Response $response): Response
    {
        if ($this->corsOrigin === '') {
            return $response;
        }
        return $response
            ->withHeader('Access-Control-Allow-Origin', $this->corsOrigin)
            ->withHeader('Access-Control-Allow-Credentials', 'true')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, Authorization')
            ->withHeader('Access-Control-Allow-Methods', 'GET, POST, PATCH, PUT, DELETE, OPTIONS');
    }
}
