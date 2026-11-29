<?php
/**
 * Documents one property of an `Api_schema` class.
 *
 * Only what a PHP type cannot say lives here. `items` names an array's element
 * type, since `array` alone does not. `format` and `minimum` carry numeric
 * constraints a PHP `int` cannot express on its own.
 */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class Api_field {

    /**
     * @param class-string|string|null $items Element type of an array: a schema
     *     class, a backed enum, or one of 'string', 'int', 'float', 'bool'.
     * @param class-string|string|null $values Value type of a string-keyed map,
     *     as for `items`. The property is typed `object` (a stdClass, so an
     *     empty map is still written as `{}`), and documented as a string map.
     * @param bool $flatten The property is a schema class whose fields sit
     *     beside this class's own, as `#[serde(flatten)]` writes them. The
     *     schema becomes an `allOf` of the two, as utoipa documents it; the
     *     class still has to write itself flat (JsonSerializable).
     * @param bool $optional Left out of `required` though not nullable: a
     *     field with a default, which a request may omit.
     * @param class-string|null $value_type The schema to document instead of
     *     the PHP type, as utoipa's `value_type`: for a property typed `object`
     *     that holds already-serialized JSON.
     */
    public function __construct(
        public readonly string $description = '',
        public readonly mixed $example = null,
        public readonly ?string $items = null,
        public readonly ?string $values = null,
        public readonly ?string $format = null,
        public readonly int|float|null $minimum = null,
        public readonly bool $flatten = false,
        public readonly bool $optional = false,
        public readonly ?string $value_type = null,
    ) {
    }
}
