<?php
/**
 * One `#[OpenAPI]` attribute, resolved to the controller method that carries
 * it. Used by the generator only.
 */
final class Api_route {

    /** @var list<string> Path parameter names, in template order. */
    public readonly array $param_names;

    /** Anchored regex the api guard matches the raw request path against. */
    public readonly string $regex;

    public function __construct(
        public readonly OpenAPI $operation,
        public readonly string $module,
        public readonly string $class,
        public readonly string $method,
    ) {
        if (!preg_match('#^(/[A-Za-z0-9_.\-]+|/\{[A-Za-z_][A-Za-z0-9_]*\})+$#', $operation->path)) {
            // Trongate's custom routes are regexes with only `(:any)`-style
            // wildcards and no escaping, so a literal segment is kept to
            // characters that mean nothing to a regex (a dot matches more than
            // itself there, but the guard's own regex is exact).
            throw new LogicException("{$class}::{$method}: path {$operation->path} must be /-separated segments of [A-Za-z0-9_.-] or {name}");
        }

        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $operation->path, $matches);
        $this->param_names = $matches[1];

        // Each `{name}` matches exactly one non-empty segment; everything else
        // in the template is literal. Anchored at both ends, so a trailing
        // slash is a different path, as it is in axum.
        $pattern = '';
        foreach (self::literal_parts($operation->path) as $i => $literal) {
            $pattern .= preg_quote($literal, '#');
            if ($i < count($this->param_names)) {
                $pattern .= '[^/]+';
            }
        }
        $this->regex = '#^' . $pattern . '$#';
    }

    /**
     * The Trongate custom-route pattern: the path with each parameter as
     * `(:any)` and no leading slash.
     */
    public function custom_route(): string {
        return ltrim(implode('(:any)', self::literal_parts($this->operation->path)), '/');
    }

    /**
     * Where Trongate dispatches it: `module/method`, then one segment per path
     * parameter, so they arrive as `segment(3)` onwards.
     */
    public function target(): string {
        $target = "{$this->module}/{$this->method}";
        foreach (array_keys($this->param_names) as $i) {
            $target .= '/$' . ($i + 1);
        }
        return $target;
    }

    /**
     * The methods this operation answers. HEAD is answered wherever GET is.
     *
     * @return list<string>
     */
    public function answered_methods(): array {
        $methods = $this->operation->methods;
        if (in_array('GET', $methods, true) && !in_array('HEAD', $methods, true)) {
            $methods[] = 'HEAD';
        }
        return $methods;
    }

    /**
     * Sort key: a route with fewer parameters is more specific, so
     * `/v1/items/summary` wins over `/v1/items/{id}`.
     */
    public function specificity(): array {
        return [count($this->param_names), -strlen($this->operation->path), $this->operation->path];
    }

    /**
     * @return list<string>
     */
    private static function literal_parts(string $path): array {
        return preg_split('/\{[A-Za-z_][A-Za-z0-9_]*\}/', $path);
    }
}
