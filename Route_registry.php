<?php
/**
 * Every `#[OpenAPI]` operation in the application, found by reflection.
 *
 * Built by the generator, which loads each module's controller and reads its
 * public methods' attributes. Nothing reflects at request time: the generator
 * writes what the request path needs into the manifest.
 */
final class Route_registry {

    /** @var list<Api_route> */
    private array $routes = [];

    /**
     * @param string $modules_dir Absolute path of the `modules/` directory.
     */
    public function __construct(string $modules_dir) {
        foreach (glob($modules_dir . '/*', GLOB_ONLYDIR) ?: [] as $module_dir) {
            $module = basename($module_dir);
            $class = ucfirst($module);
            $file = $module_dir . '/' . $class . '.php';

            // Only controllers that declare operations are loaded. Trongate's
            // own modules (url, utilities) refuse to load outside a request.
            if (!is_file($file) || !str_contains(file_get_contents($file), '#[OpenAPI(')) {
                continue;
            }

            require_once $file;
            if (!class_exists($class, false)) {
                continue;
            }

            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                foreach ($method->getAttributes(OpenAPI::class) as $attribute) {
                    if (str_starts_with($method->getName(), '_')) {
                        throw new LogicException("{$class}::{$method->getName()}: Trongate never dispatches a method whose name starts with _");
                    }
                    $this->routes[] = new Api_route($attribute->newInstance(), $module, $class, $method->getName());
                }
            }
        }

        usort($this->routes, static fn (Api_route $a, Api_route $b) => $a->specificity() <=> $b->specificity());
        $this->assert_unique();
    }

    /**
     * Most specific first.
     *
     * @return list<Api_route>
     */
    public function routes(): array {
        return $this->routes;
    }

    /**
     * Two methods claiming the same path and HTTP method, or the same
     * operation id, is a programming error. Refuse to generate rather than let
     * declaration order decide which one answers.
     */
    private function assert_unique(): void {
        $seen_routes = [];
        $seen_ids = [];

        foreach ($this->routes as $route) {
            $operation_id = $route->operation->operation_id ?? $route->method;
            $owner = "{$route->class}::{$route->method}";

            if (isset($seen_ids[$operation_id])) {
                throw new LogicException("operation id {$operation_id} is declared by both {$seen_ids[$operation_id]} and {$owner}");
            }
            $seen_ids[$operation_id] = $owner;

            $shape = preg_replace('/\{[^}]+\}/', '{}', $route->operation->path);
            foreach ($route->answered_methods() as $http_method) {
                $key = "{$http_method} {$shape}";
                if (isset($seen_routes[$key])) {
                    throw new LogicException("{$key} is declared by both {$seen_routes[$key]} and {$owner}");
                }
                $seen_routes[$key] = $owner;
            }
        }
    }
}
