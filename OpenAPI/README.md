# OpenAPI

Version 1.0.0

Attribute-driven OpenAPI 3.1 routing, request guard, typed JSON deserialization,
RFC 9457 problem responses, and Swagger UI for Trongate apps.

One `#[OpenAPI]` attribute on a controller method declares the route, HTTP
methods, access level, parameters, request body, and responses:

```php
#[OpenAPI(
    path: '/v1/items/{id}',
    methods: ['GET'],
    description: "One item's summary.",
    required_user_level: 2,
    responses: [200 => ['The item', Item_summary::class], 404 => 'No item has that id'],
    params: ['id' => ['Item identifier', 'item-1']],
)]
public function show_item(): void {
    $id = Api_params::text('id', segment(3));
    $item = $this->items_model->find($id) ?? throw Api_problem::not_found();
    $this->api->respond($item);
}
```

`php modules/api/generate.php` scans module controllers and writes two manifest
files (`routes.php` and `openapi.json`), so nothing is reflected at request
time. At runtime the `api/_guard` interceptor enforces declared paths, methods
(405 with `Allow`), and user-level authenticators (401), while converting
uncaught `Api_problem` exceptions into RFC 9457 `{title, status, detail}` JSON
responses. Undeclared paths under `/api/` and the `/module/method` URLs of
declared operations are empty 404s; every other path is routed by Trongate as
usual, so an app can serve HTML pages beside its API.

## Wiring

Because PHP class names are case-insensitive, the `#[OpenAPI]` attribute and a
controller class cannot both be named `OpenAPI`/`Openapi`. Vendor the `OpenAPI`
branch into `modules/api`:

```sh
git subtree add --prefix=modules/api https://github.com/sasin91/trongate-modules.git OpenAPI --squash
```

`config/config.php` (the first three lines only for an app that is all API, so
unknown URLs get the same empty 404):

```php
define('DEFAULT_MODULE', 'api');
define('DEFAULT_METHOD', 'not_found');
define('ERROR_404', 'api/not_found');
define('INTERCEPTORS', [
    'api' => '_guard',
]);
```

`config/openapi.php`:

```php
<?php
$config['openapi'] = [
    'info' => [
        'title' => 'My API',
        'version' => '0.1.0',
    ],
    'tags' => [
        'items' => 'Item catalogue',
    ],
    'security_scheme' => [
        'name' => 'bearer_token',
        'definition' => [
            'type' => 'http',
            'scheme' => 'bearer',
            'bearerFormat' => 'JWT',
        ],
    ],
    'problem_schema' => 'Problem_details',
    'spec_path' => '/api-docs/openapi.json',
    'docs_path' => '/swagger-ui',
    // Optional: where generate.php writes routes.php and openapi.json.
    // Defaults to modules/api/manifest.
    // 'manifest_dir' => APPPATH . 'manifest',
];
```

`config/custom_routing.php`:

```php
<?php
$api_manifest = require __DIR__ . '/../modules/api/manifest/routes.php';
$api_method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

define('CUSTOM_ROUTES', [
    'api-docs/openapi.json' => 'api/spec',
    'swagger-ui' => 'api/docs',
] + ($api_manifest['custom_routes'][$api_method === 'HEAD' ? 'GET' : $api_method] ?? []));

unset($api_manifest, $api_method);
```

Operations with `required_user_level` look up their authenticator in
`config/auth.php`:

```php
<?php
$config['auth'] = [
    'user_levels' => [
        2 => [
            'authenticator' => 'auth/_authenticate',
        ],
    ],
];
```

Compile the manifest whenever an `#[OpenAPI]` attribute or `#[Api_schema]`
class changes, and check it in CI:

```sh
php modules/api/generate.php
php modules/api/generate.php --check
```

## Sharing between apps

This folder lives in [sasin91/trongate-modules](https://github.com/sasin91/trongate-modules);
see its README for how an app pulls it in and sends changes back.

## Tests

`tests/*.phpt`, run with php-src's `run-tests.php`:

```sh
php bin/run-tests.php -q modules/api
```
