<?php
/**
 * Builds the OpenAPI 3.1 document from the route registry and config.
 */
final class Spec_builder {

    /**
     * @param array<string, mixed> $config `$config['openapi']`.
     */
    public function __construct(
        private readonly Route_registry $registry,
        private readonly array $config,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array {
        $schemas = new Schema_builder();
        $problem = $this->config['problem_schema'] ?? null;
        $scheme = $this->config['security_scheme'] ?? null;
        $paths = [];
        $used_tags = [];
        $secured = false;

        foreach ($this->registry->routes() as $route) {
            $operation = $route->operation;
            $tag = $operation->tag ?? $route->module;
            $used_tags[$tag] = true;
            $operation_secured = $operation->secured ?? $operation->required_user_level !== null;
            $secured = $secured || $operation_secured;

            $document = ['tags' => [$tag]];
            [$summary, $description] = self::split_description($operation->description);
            if ($summary !== '') {
                $document['summary'] = $summary;
            }
            if ($description !== '') {
                $document['description'] = $description;
            }
            $document['operationId'] = $operation->operation_id ?? $route->method;

            $parameters = $this->parameters($route);
            if ($parameters !== []) {
                $document['parameters'] = $parameters;
            }

            if ($operation->request !== null) {
                $document['requestBody'] = [
                    'content' => ['application/json' => ['schema' => $schemas->ref($operation->request)]],
                    'required' => true,
                ];
            }

            $responses = $operation->responses;
            if ($operation->required_user_level !== null && !array_key_exists(401, $responses)) {
                $responses[401] = 'Missing or invalid access token';
            }
            // `401 => null` leaves the automatic 401 out of the document.
            $responses = array_filter($responses, static fn ($response) => $response !== null);
            ksort($responses);
            $document['responses'] = [];
            foreach ($responses as $status => $response) {
                [$text, $class] = is_array($response) ? [$response[0], $response[1] ?? null] : [$response, null];
                $entry = ['description' => $text];
                $schema = $class !== null ? $schemas->ref($class) : null;
                if ($schema === null && $status >= 400 && $problem !== null) {
                    $schema = $schemas->ref($problem);
                }
                if ($schema !== null) {
                    $entry['content'] = ['application/json' => ['schema' => $schema]];
                }
                $document['responses'][(string) $status] = $entry;
            }

            if ($operation_secured && $scheme !== null) {
                $document['security'] = [[$scheme['name'] => []]];
            }

            foreach ($operation->methods as $method) {
                $paths[$operation->path][strtolower($method)] = $document;
            }
        }

        ksort($paths);

        $spec = [
            'openapi' => '3.1.0',
            'info' => $this->config['info'] ?? ['title' => 'API', 'version' => '0.0.0'],
            'paths' => $paths,
            'components' => ['schemas' => $schemas->components()],
        ];
        if ($secured && $scheme !== null) {
            $spec['components']['securitySchemes'] = [$scheme['name'] => $scheme['definition']];
        }

        $tags = [];
        foreach ($this->config['tags'] ?? [] as $name => $description) {
            if (isset($used_tags[$name])) {
                $tags[] = ['name' => $name, 'description' => $description];
            }
        }
        if ($tags !== []) {
            $spec['tags'] = $tags;
        }

        return $spec;
    }

    /**
     * Path parameters in template order, then query parameters in declared
     * order, the way utoipa lists `params(...)`.
     *
     * A declaration is a description, `[description, example]`, or an array
     * with any of `description`, `example`, `in` (`path` or `query`), `type`
     * (`string` or `integer`), `format` and `minimum`.
     *
     * @return list<array<string, mixed>>
     */
    private function parameters(Api_route $route): array {
        $declared = [];
        foreach ($route->operation->params as $name => $declaration) {
            $declared[$name] = match (true) {
                is_string($declaration) => ['description' => $declaration],
                array_is_list($declaration) => ['description' => $declaration[0], 'example' => $declaration[1] ?? null],
                default => $declaration,
            };
        }

        $parameters = [];
        foreach ($route->param_names as $name) {
            $parameters[] = self::parameter($name, 'path', $declared[$name] ?? []);
        }
        foreach ($declared as $name => $declaration) {
            if (($declaration['in'] ?? 'path') === 'query') {
                $parameters[] = self::parameter($name, 'query', $declaration);
            } elseif (!in_array($name, $route->param_names, true)) {
                throw new LogicException("{$route->class}::{$route->method}: {$name} is not a parameter of {$route->operation->path}");
            }
        }
        return $parameters;
    }

    /**
     * @param array<string, mixed> $declaration
     * @return array<string, mixed>
     */
    private static function parameter(string $name, string $in, array $declaration): array {
        $parameter = ['name' => $name, 'in' => $in];
        if (($declaration['description'] ?? '') !== '') {
            $parameter['description'] = $declaration['description'];
        }
        // A path parameter is always required; a query parameter is optional.
        $parameter['required'] = $in === 'path';
        $type = $declaration['type'] ?? 'string';
        $schema = ['type' => $type];
        if (isset($declaration['format'])) {
            $schema['format'] = $declaration['format'];
        } elseif ($type === 'integer') {
            $schema['format'] = 'int32';
        }
        if (isset($declaration['minimum'])) {
            $schema['minimum'] = $declaration['minimum'];
        }
        $parameter['schema'] = $schema;
        if (($declaration['example'] ?? null) !== null) {
            $parameter['example'] = $declaration['example'];
        }
        return $parameter;
    }

    /**
     * The first paragraph, and the rest, the way utoipa reads a doc comment.
     *
     * @return array{0: string, 1: string}
     */
    private static function split_description(string $text): array {
        $parts = preg_split('/\R\s*\R/', trim($text), 2);
        return [trim($parts[0] ?? ''), trim($parts[1] ?? '')];
    }
}
