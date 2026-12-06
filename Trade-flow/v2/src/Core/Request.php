<?php
declare(strict_types=1);

namespace TradeFlow\Core;

/**
 * HTTP Request parser supporting JSON bodies, headers (including Apache CGI Authorization),
 * query parameters, and Host resolution.
 */
final class Request
{
    private string $method;
    private string $path;
    private array $headers;
    private array $query;
    private array $body;
    private string $rawBody;

    public function __construct(
        string $method,
        string $path,
        array $headers,
        array $query,
        array $body,
        string $rawBody = ''
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->headers = $headers;
        $this->query = $query;
        $this->body = $body;
        $this->rawBody = $rawBody;
    }

    public static function capture(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Determine path relative to script directory (works under /tradeflow-api/v2/v1/... or /v1/...)
        $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
        $uriPath = parse_url($requestUri, PHP_URL_PATH) ?: '/';
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');

        if ($scriptDir !== '' && $scriptDir !== '/' && str_starts_with($uriPath, $scriptDir)) {
            $uriPath = substr($uriPath, strlen($scriptDir));
        }

        $path = '/' . ltrim($uriPath, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }

        $headers = self::extractHeaders();
        $rawBody = file_get_contents('php://input') ?: '';
        $body = [];

        if ($rawBody !== '') {
            $decoded = json_decode($rawBody, true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }
        if (empty($body) && !empty($_POST)) {
            $body = $_POST;
        }

        return new self($method, $path, $headers, $_GET ?? [], $body, $rawBody);
    }

    private static function extractHeaders(): array
    {
        $headers = [];
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $k => $v) {
                $headers[strtolower((string) $k)] = (string) $v;
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = (string) $value;
            }
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        return $headers;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function bearerToken(): ?string
    {
        $auth = $this->header('authorization');
        if ($auth && preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
            return trim($m[1]);
        }
        return null;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function allQuery(): array
    {
        return $this->query;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function allInput(): array
    {
        return $this->body;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    public function host(): string
    {
        $host = $this->header('x-forwarded-host') ?: $this->header('host') ?: ($_SERVER['HTTP_HOST'] ?? '');
        $host = strtolower(trim(explode(':', $host)[0]));
        return $host;
    }

    public function ip(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    }
}
