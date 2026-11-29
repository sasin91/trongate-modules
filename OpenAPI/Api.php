<?php
require_once __DIR__ . '/OpenAPI.php';
require_once __DIR__ . '/Api_schema.php';
require_once __DIR__ . '/Api_field.php';
require_once __DIR__ . '/Api_variant.php';
require_once __DIR__ . '/Api_problem.php';
require_once __DIR__ . '/Api_request.php';
require_once __DIR__ . '/Api_params.php';
require_once __DIR__ . '/Problem_details.php';

/**
 * The JSON API's guard and response writer.
 *
 * Routes are declared with `#[OpenAPI]` on the controller methods that answer
 * them and compiled by `php modules/api/generate.php` into `routes.php`
 * (Trongate custom routes, plus what this guard checks) and `openapi.json`
 * (the document Swagger UI and SDK generators read). Nothing is reflected at
 * request time.
 *
 * `_guard` runs as an interceptor, before Trongate's dispatcher:
 *  - every other path is the app's, routed by Trongate as usual, so the API can
 *    live beside HTML pages. The exceptions are empty 404s: an undeclared path
 *    under `/api/` (which also hides this controller's own public methods),
 *    and the `/module/method` URL of an operation, which would reach its
 *    handler around the declared path and user level;
 *  - a declared path asked for with another method is an empty 405 with Allow;
 *  - an operation with a `required_user_level` runs that level's
 *    authenticator from config/auth.php, and 401s when it returns null.
 * Whatever passes is dispatched by Trongate through config/custom_routing.php.
 *
 * Handlers answer with `$this->api->respond($body)`, read path parameters with
 * `segment()`, and refuse with `throw new Api_problem(...)`.
 */
class Api extends Trongate {

    /** HTTP reason phrases, for the `title` of a problem response. */
    private const REASONS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        413 => 'Payload Too Large',
        415 => 'Unsupported Media Type',
        422 => 'Unprocessable Entity',
        426 => 'Upgrade Required',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    /** Whatever the authenticator returned for this request, or null. */
    private static mixed $principal = null;

    /**
     * Interceptor entry point. Returns only for a request Trongate should
     * dispatch.
     */
    public function _guard(): void {
        $method = strtoupper(REQUEST_TYPE);
        $path = self::request_path();
        $config = self::config();
        $spec_path = array_key_exists('spec_path', $config) ? $config['spec_path'] : '/api-docs/openapi.json';
        $docs_path = array_key_exists('docs_path', $config) ? $config['docs_path'] : '/swagger-ui';

        if (($spec_path !== null && $path === $spec_path) || ($docs_path !== null && $path === $docs_path)) {
            if ($method !== 'GET' && $method !== 'HEAD') {
                self::send(null, 405, ['Allow' => 'GET,HEAD']);
            }
            return;
        }

        $operations = self::manifest()['operations'];

        // The most specific declared path decides: the manifest is sorted so
        // static segments beat `{param}` segments (e.g. `/v1/items/summary`
        // before `/v1/items/{id}`).
        $declared = null;
        foreach ($operations as $operation) {
            if (preg_match($operation['regex'], $path)) {
                $declared = $operation['path'];
                break;
            }
        }
        if ($declared === null) {
            $segments = explode('/', strtolower($path));
            $route = $segments[1] . '/' . ($segments[2] ?? '') . '/';
            $hidden = $segments[1] === 'api';
            foreach ($operations as $operation) {
                $hidden = $hidden || str_starts_with($operation['target'] . '/', $route);
            }
            if ($hidden) {
                self::send(null, 404);
            }
            return;
        }

        set_exception_handler(self::on_exception(...));
        $allowed = [];
        foreach ($operations as $operation) {
            if ($operation['path'] !== $declared) {
                continue;
            }
            if (in_array($method, $operation['methods'], true)) {
                $this->authenticate($operation['user_level_id']);
                return;
            }
            array_push($allowed, ...$operation['methods']);
        }
        self::send(null, 405, ['Allow' => implode(',', array_unique($allowed))]);
    }

    /**
     * Sends $body as JSON and ends the request.
     *
     * @param array<string, string> $headers
     */
    public function respond(mixed $body, int $status = 200, array $headers = []): never {
        self::send($body, $status, $headers);
    }

    /**
     * Whatever the user level's authenticator returned for this request, or
     * null on a public operation.
     */
    public function principal(): mixed {
        return self::$principal;
    }

    /**
     * Serves the generated OpenAPI document, byte for byte.
     */
    public function spec(): never {
        $document = file_get_contents(self::manifest_dir() . '/openapi.json');
        self::write(200, ['Content-Type' => 'application/json'], $document);
    }

    /**
     * Serves Swagger UI pointed at the generated OpenAPI document.
     */
    public function docs(): never {
        $config = self::config();
        $spec_path = $config['spec_path'] ?? '/api-docs/openapi.json';
        $page = $this->view('swagger', [
            'spec_url' => rtrim(BASE_URL, '/') . $spec_path,
            'title' => $config['info']['title'] ?? 'API',
        ], true);
        self::write(200, ['Content-Type' => 'text/html; charset=utf-8'], $page);
    }

    /**
     * Trongate's ERROR_404 handler. The guard answers unknown paths before
     * Trongate could, so this only runs if a declared route's target is
     * missing; it still answers the way the guard does.
     */
    public function not_found(): never {
        self::send(null, 404);
    }

    /**
     * Encodes $value as JSON without escaped slashes or non-ASCII, keeping
     * zero fractions on floats so 100.0 is written as 100.0 rather than 100.
     */
    public static function encode(mixed $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * A UTC instant as RFC 3339 with a `Z`, using the shortest of no, 3 or 6
     * fractional digits that is exact (matching chrono's `DateTime<Utc>`).
     * Accepts a DateTimeInterface or a UTC datetime string.
     */
    public static function timestamp(DateTimeInterface|string $instant): string {
        if (is_string($instant)) {
            $instant = new DateTimeImmutable($instant, new DateTimeZone('UTC'));
        }
        $utc = DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone('UTC'));
        $micros = (int) $utc->format('u');
        $fraction = match (true) {
            $micros === 0 => '',
            $micros % 1000 === 0 => '.' . sprintf('%03d', intdiv($micros, 1000)),
            default => '.' . sprintf('%06d', $micros),
        };
        return $utc->format('Y-m-d\TH:i:s') . $fraction . 'Z';
    }

    private function authenticate(?int $user_level_id): void {
        if ($user_level_id === null) {
            return;
        }

        $config = [];
        if (is_file(APPPATH . 'config/auth.php')) {
            require APPPATH . 'config/auth.php';
        }
        $authenticator = $config['auth']['user_levels'][$user_level_id]['authenticator']
            ?? throw new LogicException("user level {$user_level_id} has no authenticator in config/auth.php; regenerate the manifest");

        self::$principal = Modules::run($authenticator, $user_level_id) ?? throw new Api_problem(401, 'authentication required');
    }

    /**
     * The uncaught-exception handler for every request: an `Api_problem` is
     * sent as RFC 9457 problem details, anything else as a bare 500 whose cause
     * goes to the log and never to the client.
     */
    private static function on_exception(Throwable $e): void {
        if (!$e instanceof Api_problem) {
            error_log('unhandled ' . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            $e = new Api_problem(500, 'An internal error occurred.');
        }

        if ($e->plain) {
            self::write($e->status, $e->headers + ['Content-Type' => 'text/plain; charset=utf-8'], $e->detail);
        }

        self::send([
            'title' => self::REASONS[$e->status] ?? 'Error',
            'status' => $e->status,
            'detail' => $e->detail,
        ], $e->status, $e->headers);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function send(mixed $body, int $status, array $headers = []): never {
        if ($body === null) {
            self::write($status, $headers, '');
        }
        self::write($status, $headers + ['Content-Type' => 'application/json'], self::encode($body));
    }

    /**
     * @param array<string, string> $headers
     */
    private static function write(int $status, array $headers, string $body): never {
        http_response_code($status);
        foreach ($headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if (!isset($headers['Content-Type'])) {
            // Otherwise PHP labels the empty body text/html.
            ini_set('default_mimetype', '');
        }
        header('Content-Length: ' . strlen($body));

        if (REQUEST_TYPE !== 'HEAD') {
            echo $body;
        }
        exit;
    }

    /**
     * The request path, relative to BASE_URL's path, without a query string.
     */
    private static function request_path(): string {
        // Not parse_url(): it reads a leading `//x` as a host, which would make
        // `//x/v1/items` an alias of `/v1/items`.
        $path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
        $base = rtrim(parse_url(BASE_URL, PHP_URL_PATH) ?: '', '/');
        if ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        return $path;
    }

    /**
     * @return array{operations: list<array{path: string, methods: list<string>, regex: string, user_level_id: int|null}>, custom_routes: array<string, array<string, string>>}
     */
    private static function manifest(): array {
        return require self::manifest_dir() . '/routes.php';
    }

    private static function manifest_dir(): string {
        $dir = self::config()['manifest_dir'] ?? null;
        return is_string($dir) && $dir !== '' ? rtrim($dir, '/\\') : __DIR__ . '/manifest';
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(): array {
        static $openapi = null;
        if ($openapi === null) {
            $config = [];
            require APPPATH . 'config/openapi.php';
            $openapi = $config['openapi'];
        }
        return $openapi;
    }
}
