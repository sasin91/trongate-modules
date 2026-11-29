<?php
require_once __DIR__ . '/Json_type.php';
require_once __DIR__ . '/Json_deserializer.php';

/**
 * Read access to the current request, for handlers and authenticators.
 *
 * Static because PHP serves one request per process; there is no second
 * request for an instance to be confused with.
 */
final class Api_request {

    /**
     * The value of a request header, by case-insensitive name.
     */
    public static function header(string $name): ?string {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$key])) {
            return $_SERVER[$key];
        }

        // Apache without the .htaccess rewrite, or a CGI host, may only
        // expose the Authorization header here.
        if (strcasecmp($name, 'Authorization') === 0 && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            return $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        return null;
    }

    /**
     * The credential from `Authorization: Bearer <token>`.
     *
     * The scheme is case-insensitive (RFC 7235); the token is not.
     */
    public static function bearer_token(): ?string {
        $value = self::header('Authorization');
        if ($value === null) {
            return null;
        }

        $parts = explode(' ', $value, 2);
        if (count($parts) !== 2 || strcasecmp($parts[0], 'Bearer') !== 0) {
            return null;
        }

        $token = trim($parts[1]);
        return $token === '' ? null : $token;
    }

    /** axum's DefaultBodyLimit. */
    private const BODY_LIMIT = 2_097_152;

    /**
     * axum's `Json<T>` extractor: the body deserialized into the type `$type`
     * describes, refused as axum refuses it, as text/plain:
     * 415 without a JSON content type, 400 when the body is not JSON (or has
     * trailing characters), 422 when it is JSON of the wrong shape, each with
     * serde_json's message, position and serde_path_to_error's path.
     *
     *     $body = Api_request::body(Json_type::struct('LoginRequest', [
     *         'email' => Json_type::string(),
     *         'password' => Json_type::string(),
     *     ]));
     *     $body['email'];
     *
     * See Json_type for what each type comes back as.
     */
    public static function body(Json_type $type): mixed {
        $bytes = self::json_bytes();
        try {
            return Json_deserializer::from_slice($bytes, $type);
        } catch (Json_error $e) {
            throw $e->is_data()
                ? Api_problem::plain(422, 'Failed to deserialize the JSON body into the target type: ' . $e->with_path())
                : Api_problem::plain(400, 'Failed to parse the request body as JSON: ' . $e->with_path());
        }
    }

    /**
     * `Json<serde_json::Value>`: any JSON at all, refused only when it is not
     * JSON. The result is meant for `from_value`.
     */
    public static function value(): mixed {
        return self::body(Json_type::value());
    }

    /**
     * `serde_json::from_value::<T>(value)`. Throws Json_error, whose
     * getMessage() is serde's message (no position, no path).
     */
    public static function from_value(mixed $value, Json_type $type): mixed {
        return Json_deserializer::from_value($value, $type);
    }

    /**
     * The decoded body as an anonymous struct, `$fields` as `name => type`
     * with type 'string', '?string', 'int' (i64), 'float' (f64), 'bool',
     * 'array' (Vec<Value>) or 'object' (BTreeMap<String, Value>); a `?type`
     * field is Option. Prefer `body()` with a named struct, which also appears
     * in some messages.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    public static function fields(array $fields, string $struct = 'Body'): array {
        $types = [];
        foreach ($fields as $name => $spec) {
            $type = match (ltrim($spec, '?')) {
                'string' => Json_type::string(),
                'int' => Json_type::i64(),
                'float' => Json_type::f64(),
                'bool' => Json_type::bool(),
                'array' => Json_type::vec(Json_type::value()),
                'object' => Json_type::map(Json_type::value()),
                default => throw new LogicException("unknown field type {$spec}"),
            };
            $types[$name] = str_starts_with($spec, '?') ? Json_type::option($type) : $type;
        }
        return self::body(Json_type::struct($struct, $types));
    }

    /**
     * The raw body, once axum's checks before deserializing have passed: the
     * content type (`json_content_type`) and the body limit.
     */
    private static function json_bytes(): string {
        $type = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null;
        if ($type === null || !self::is_json_content_type($type)) {
            throw Api_problem::plain(415, 'Expected request with `Content-Type: application/json`');
        }
        $body = file_get_contents('php://input');
        $body = $body === false ? '' : $body;
        if (strlen($body) > self::BODY_LIMIT) {
            throw Api_problem::plain(413, 'Failed to buffer the request body: length limit exceeded');
        }
        return $body;
    }

    /**
     * axum's `json_content_type`: the header parses as a mime type (mime
     * 0.3's parser) of type `application` with subtype `json` or a `+json`
     * suffix.
     */
    public static function is_json_content_type(string $value): bool {
        // HeaderValue::to_str: visible ASCII and tabs only
        if (preg_match('/[^\x20-\x7E\t]/', $value)) {
            return false;
        }
        $mime = self::parse_mime($value);
        if ($mime === null) {
            return false;
        }
        [$type, $subtype, $suffix] = $mime;
        return $type === 'application' && ($subtype === 'json' || $suffix === 'json');
    }

    /** @return array{0: string, 1: string, 2: ?string}|null */
    private static function parse_mime(string $s): ?array {
        if ($s === '*/*') {
            return ['*', '*', null];
        }
        $token = static fn (string $c): bool => (bool) preg_match('/[!#$%&\'*+\-.^_`|~0-9A-Za-z]/', $c);
        $n = strlen($s);
        $i = 0;
        $slash = null;
        for (; $i < $n; $i++) {
            if ($s[$i] === '/' && $i > 0) {
                $slash = $i;
                break;
            }
            if (!$token($s[$i])) {
                return null;
            }
        }
        if ($slash === null) {
            return null;
        }
        $start = $slash + 1;
        $plus = null;
        $semicolon = null;
        for ($i = $start; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === '+' && $i > $start) {
                $plus = $i;
            } elseif ($c === ';' && $i > $start) {
                $semicolon = $i;
                break;
            } elseif (!$token($c)) {
                return null;
            }
        }
        if ($semicolon !== null && !self::mime_params($s, $semicolon, $token)) {
            return null;
        }
        $end = $semicolon ?? $n;
        $lower = strtolower($s);
        $subtype_end = $plus ?? $end;
        return [
            substr($lower, 0, $slash),
            substr($lower, $start, $subtype_end - $start),
            $plus === null ? null : substr($lower, $plus + 1, $end - $plus - 1),
        ];
    }

    /** mime 0.3's params_from_str, for whether the parameters parse at all. */
    private static function mime_params(string $s, int $semicolon, Closure $token): bool {
        $n = strlen($s);
        $i = $semicolon + 1;
        $start = $i;
        while ($start < $n) {
            // name
            while (true) {
                if ($i >= $n) {
                    return false;
                }
                $c = $s[$i];
                if ($c === ' ' && $i === $start) {
                    $i++;
                    $start = $i;
                    continue 2;
                }
                if ($c === '=' && $i > $start) {
                    $i++;
                    $start = $i;
                    break;
                }
                if (!$token($c)) {
                    return false;
                }
                $i++;
            }
            // value
            $quoted = false;
            while (true) {
                if ($quoted) {
                    if ($i >= $n) {
                        return false;
                    }
                    $c = $s[$i];
                    if ($c === '"' && $i > $start) {
                        $i++;
                        break;
                    }
                    if (!(ord($c) > 31 && ord($c) !== 127)) {
                        return false;
                    }
                    $i++;
                    continue;
                }
                if ($i >= $n) {
                    $start = $n;
                    break;
                }
                $c = $s[$i];
                if ($c === '"' && $i === $start) {
                    $quoted = true;
                    $i++;
                    $start = $i;
                } elseif ($c === ';' && $i > $start) {
                    $i++;
                    $start = $i;
                    break;
                } elseif ($token($c)) {
                    $i++;
                } else {
                    return false;
                }
            }
            if ($quoted) {
                while (true) {
                    if ($i >= $n) {
                        $start = $n;
                        break;
                    }
                    $c = $s[$i];
                    $i++;
                    if ($c === ';') {
                        $start = $i;
                        break;
                    }
                    if ($c !== ' ') {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * Best-effort device fingerprint for audit logs and session lists:
     * the user agent (at most 512 characters) and the first
     * `X-Forwarded-For` address, if it is one. Never used for an access
     * decision; both are attacker-controlled.
     *
     * @return array{user_agent: string|null, ip_address: string|null}
     */
    public static function device(): array {
        $agent = self::header('User-Agent');
        $forwarded = self::header('X-Forwarded-For');
        $ip = $forwarded === null ? null : trim(explode(',', $forwarded, 2)[0]);

        return [
            'user_agent' => $agent === null ? null : mb_substr($agent, 0, 512),
            'ip_address' => $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
        ];
    }
}
