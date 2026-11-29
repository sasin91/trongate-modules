<?php
/**
 * The type a request body is deserialized into, described for
 * `Json_deserializer`: the shape serde's derived `Deserialize` impls give a
 * type, which decides both what is accepted and the exact error text for
 * what is not.
 *
 *     Json_type::struct('CreateItem', [
 *         'created_at' => Json_type::datetime(),
 *         'notes' => Json_type::option(Json_type::string()),      // Option<String>
 *         'lines' => Json_type::vec(Json_type::struct('Line', [   // Vec<Line>
 *             'qty' => Json_type::u16(),
 *             'status' => Json_type::enum('LineStatus', ['open', 'closed']),
 *         ])),
 *         'tags' => Json_type::vec(Json_type::string())->default([]), // #[serde(default)]
 *     ])
 *
 * Field names are the names on the wire (after any `rename`), in
 * declaration order: serde reports the first missing field in that order and
 * reads a JSON array positionally in it.
 *
 * What each kind deserializes to in PHP:
 * - struct: an associative array, field => value, in declaration order
 * - string: string; bool: bool; f64: float
 * - i8 .. i64, u8 .. u32: int; u64: int, or a decimal string above PHP_INT_MAX
 * - uuid: the canonical lowercase hyphenated string
 * - datetime (`DateTime<Utc>`): DateTimeImmutable in UTC, cut to the
 *   microsecond the way sqlx binds it to Postgres (microseconds since
 *   2000-01-01, truncated toward zero: digits dropped after 2000, rounded up
 *   toward 2000 before it)
 * - option(T): null or T; vec(T): a list; map(T) (`BTreeMap<String, T>`): an
 *   array keyed by the strings in byte order (PHP turns decimal-integer keys
 *   into ints), a repeated key keeping its last value
 * - enum (unit variants only): the variant's name
 * - value (`serde_json::Value`): a Json_value-style node (see
 *   `Json_deserializer::from_value`): null, bool, int, float, string, list
 *   array, stdClass with its properties in key order, or Json_u64
 */
final class Json_type {

    /** @param array<string, mixed> $args */
    private function __construct(
        public readonly string $kind,
        public readonly array $args = [],
        public readonly bool $has_default = false,
        public readonly mixed $default = null,
    ) {}

    public static function string(): self { return new self('string'); }
    public static function bool(): self { return new self('bool'); }
    public static function f64(): self { return new self('f64'); }
    public static function f32(): self { return new self('f32'); }
    public static function i8(): self { return new self('i8'); }
    public static function i16(): self { return new self('i16'); }
    public static function i32(): self { return new self('i32'); }
    public static function i64(): self { return new self('i64'); }
    public static function u8(): self { return new self('u8'); }
    public static function u16(): self { return new self('u16'); }
    public static function u32(): self { return new self('u32'); }
    public static function u64(): self { return new self('u64'); }
    /** `uuid::Uuid` */
    public static function uuid(): self { return new self('uuid'); }
    /** `chrono::DateTime<Utc>` */
    public static function datetime(): self { return new self('datetime'); }
    /** `serde_json::Value` */
    public static function value(): self { return new self('value'); }

    /** `Option<T>`; as a struct field, a missing key is None. */
    public static function option(self $inner): self {
        return new self('option', ['inner' => $inner]);
    }

    /** `Vec<T>` */
    public static function vec(self $inner): self {
        return new self('vec', ['inner' => $inner]);
    }

    /** `BTreeMap<String, T>` */
    public static function map(self $inner): self {
        return new self('map', ['inner' => $inner]);
    }

    /**
     * A `#[derive(Deserialize)]` struct with named fields.
     *
     * One entry may instead be `Json_type::flatten(Json_type::struct(...))`
     * under an integer key, for a `#[serde(flatten)]` field holding a struct:
     *
     *     Json_type::struct('UpdateItem', [
     *         'expected_revision' => Json_type::i32(),
     *         Json_type::flatten($item_content),
     *     ])
     *
     * The flattened struct's fields then come back in the same array,
     * where the flatten entry stands. Such a struct is deserialized as serde
     * derives it: as a map only, the other keys buffered and handed to the
     * flattened struct afterwards.
     *
     * @param array<string|int, self> $fields wire name => type, in declaration order
     */
    public static function struct(string $name, array $fields): self {
        $named = [];
        $layout = [];
        $flatten = null;
        foreach ($fields as $field => $type) {
            if (!$type instanceof self) {
                throw new LogicException("field {$field} of {$name} needs a Json_type");
            }
            if (is_int($field)) {
                if ($type->kind !== 'flatten' || $flatten !== null) {
                    throw new LogicException("{$name}: an unnamed entry must be the one Json_type::flatten(...)");
                }
                $flatten = $type->args['inner'];
                $layout[] = null;
                continue;
            }
            if ($type->kind === 'flatten') {
                throw new LogicException("{$name}: put Json_type::flatten(...) under an integer key");
            }
            $named[$field] = $type;
            $layout[] = $field;
        }
        return new self('struct', ['name' => $name, 'fields' => $named, 'flatten' => $flatten, 'layout' => $layout]);
    }

    /**
     * `#[serde(flatten)]` on a field whose type is a (non-flattening) struct.
     * Only meaningful as an entry of `struct()`.
     */
    public static function flatten(self $struct): self {
        if ($struct->kind !== 'struct' || $struct->args['flatten'] !== null) {
            throw new LogicException('only a plain struct can be flattened');
        }
        return new self('flatten', ['inner' => $struct]);
    }

    /** serde's private `Content`: any JSON, buffered in document order. */
    public static function content(): self {
        return new self('content');
    }

    /**
     * A `#[derive(Deserialize)]` enum of unit variants.
     *
     * @param list<string> $variants wire names, in declaration order
     */
    public static function enum(string $name, array $variants): self {
        return new self('enum', ['name' => $name, 'variants' => array_values($variants)]);
    }

    /**
     * The same type as a struct field marked `#[serde(default)]` (or
     * `default = "..."`): a missing key, or a missing element of the array
     * form, takes `$value` instead of failing.
     */
    public function default(mixed $value): self {
        return new self($this->kind, $this->args, true, $value);
    }

    /**
     * The `expecting` text of the type's visitor, as serde words it.
     */
    public function expecting(): string {
        return match ($this->kind) {
            'string' => 'a string',
            'bool' => 'a boolean',
            'f64', 'f32', 'i8', 'i16', 'i32', 'i64', 'u8', 'u16', 'u32', 'u64' => $this->kind,
            'uuid' => 'a formatted UUID string',
            'datetime' => 'an RFC 3339 formatted date and time string',
            'value', 'content' => 'any valid JSON value',
            'option' => 'option',
            'vec' => 'a sequence',
            'map' => 'a map',
            'struct' => 'struct ' . $this->args['name'],
            'enum' => 'enum ' . $this->args['name'],
        };
    }
}

/**
 * An object as serde's private `Content` buffers it for a flattened field:
 * its [key, value] pairs in document order, repeated keys included.
 */
final class Json_content_map {
    /** @param list<array{0: string, 1: mixed}> $entries */
    public function __construct(public readonly array $entries) {}
}

/**
 * A JSON integer above PHP_INT_MAX that still fits serde_json's u64, kept as
 * its decimal digits inside a `serde_json::Value` node.
 */
final class Json_u64 {
    public function __construct(public readonly string $digits) {}
}

/**
 * A serde_json error: the message, its position (line 0 when it has none,
 * as for every `from_value` error), and serde_json's category for it.
 * getMessage() is the error's Display text, position included.
 */
final class Json_error extends Exception {

    /** @var list<array{0: string, 1?: int|string}>|null the serde_path_to_error path, once known */
    public ?array $path = null;

    public function __construct(
        public readonly string $reason,
        public readonly string $category,
        public readonly int $json_line = 0,
        public readonly int $json_column = 0,
    ) {
        parent::__construct($json_line === 0 ? $reason : "{$reason} at line {$json_line} column {$json_column}");
    }

    /** `Category::Data`: the JSON was fine, the type refused it. */
    public function is_data(): bool {
        return $this->category === 'data';
    }

    /**
     * The serde_path_to_error Display: `path: message`, without the path
     * when it is empty or made only of non-string-key segments.
     */
    public function with_path(): string {
        $segments = $this->path ?? [];
        $only_unknown = true;
        foreach ($segments as $segment) {
            if ($segment[0] !== '?') {
                $only_unknown = false;
            }
        }
        if ($only_unknown) {
            return $this->getMessage();
        }

        $path = '';
        $separator = '';
        foreach ($segments as $segment) {
            if ($segment[0] !== 'seq') {
                $path .= $separator;
            }
            $path .= match ($segment[0]) {
                'seq' => '[' . $segment[1] . ']',
                'map', 'enum' => $segment[1],
                '?' => '?',
            };
            $separator = '.';
        }
        return $path . ': ' . $this->getMessage();
    }
}
