<?php
/**
 * Declares a controller method as an HTTP API operation.
 *
 * One attribute is the whole contract. `php modules/api/generate.php` reads it
 * into the route manifest (Trongate custom routes and the api guard's checks)
 * and into the OpenAPI document, so the route, the access rule and the
 * documentation cannot drift apart.
 *
 *     #[OpenAPI(
 *         path: '/v1/items/{id}',
 *         methods: ['GET'],
 *         description: "One item's summary.",
 *         required_user_level: 2,
 *         responses: [200 => ['The item', Item_summary::class], 404 => 'No item has that id'],
 *         params: ['id' => ['Item identifier', 'item-1']],
 *     )]
 *     public function show_item(): void {
 *         $id = segment(3);
 *         ...
 *         $this->api->respond($summary);
 *     }
 *
 * The route dispatches to `module/method/{params...}`, so the first path
 * parameter is `segment(3)`, the second `segment(4)`, and so on.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class OpenAPI {

    /** @var list<string> */
    public readonly array $methods;

    /**
     * @param string $path Path template, `{name}` for a parameter.
     * @param list<string>|string $methods HTTP methods this operation answers.
     * @param string $description Prose for the document. The first paragraph
     *     becomes the summary and the rest the description, the way utoipa
     *     splits a doc comment.
     * @param int|null $required_user_level A `trongate_user_levels.id` that
     *     config/auth.php configures, or null for a public operation. The
     *     level's authenticator runs before the handler, and the operation is
     *     documented with the configured security scheme and a 401.
     * @param array<int, string|array{0: string, 1?: class-string|null}|null> $responses
     *     Status => description, or status => [description, schema class]. An
     *     error status without a class is given the configured problem schema.
     *     `401 => null` keeps a guarded operation's automatic 401 out of the
     *     document.
     * @param array<string, string|array{0: string, 1?: mixed}> $params
     *     Path parameter => description, or => [description, example], or an
     *     associative array with `in`, `description`, `type`, `format`,
     *     `minimum`, `example`.
     * @param class-string|null $request Schema class of the JSON request body.
     * @param bool|null $secured Whether the document lists the security scheme.
     *     Defaults to whether a user level is required; true without a level
     *     documents an operation that reads a bearer token if one is sent
     *     without the guard demanding it, and adds no automatic 401.
     */
    public function __construct(
        public readonly string $path,
        array|string $methods = ['GET'],
        public readonly string $description = '',
        public readonly ?int $required_user_level = null,
        public readonly ?string $operation_id = null,
        public readonly ?string $tag = null,
        public readonly array $responses = [],
        public readonly array $params = [],
        public readonly ?string $request = null,
        public readonly ?bool $secured = null,
    ) {
        $this->methods = array_map('strtoupper', (array) $methods);
    }
}
