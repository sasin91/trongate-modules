<?php
/**
 * Path and query parameters, refused as axum's `Path` and `Query` extractors
 * refuse them: a 400 with a plain-text body naming what failed.
 *
 * Parsing follows uuid's `Uuid::parse_str` (hyphenated, simple, braced and URN
 * forms, any case) and serde_urlencoded over form_urlencoded (`+` is a space,
 * unknown keys are ignored, a repeated known key is an error).
 */
final class Api_params {

    /**
     * A path parameter that must be a UUID, as `Path<Uuid>` reads it,
     * returned in canonical form (lowercase, hyphenated).
     */
    public static function uuid(string $name, string $segment): string {
        $value = rawurldecode($segment);
        $error = self::uuid_error($value);
        if ($error !== null) {
            throw Api_problem::plain(400, "Invalid URL: Cannot parse `{$name}` with value `{$value}`: UUID parsing failed: {$error}");
        }
        return self::canonical_uuid($value);
    }

    /**
     * A path parameter read as a `String`: anything goes once it is valid
     * UTF-8 after percent-decoding.
     */
    public static function text(string $name, string $segment): string {
        $value = rawurldecode($segment);
        if (!mb_check_encoding($value, 'UTF-8')) {
            throw Api_problem::plain(400, "Invalid URL: Invalid UTF-8 in `{$name}`");
        }
        return $value;
    }

    /**
     * An `i32` path parameter at $index of a tuple (`Path<(Uuid, i32)>`),
     * as `i32::from_str` reads it: an optional sign and decimal digits.
     */
    public static function i32_at(int $index, string $segment): int {
        $value = rawurldecode($segment);
        if (preg_match('/^[+-]?[0-9]+$/D', $value)) {
            $negative = $value[0] === '-';
            $digits = ltrim(ltrim($value, '+-'), '0');
            $limit = $negative ? '2147483648' : '2147483647';
            if (strlen($digits) < 10 || (strlen($digits) === 10 && strcmp($digits, $limit) <= 0)) {
                return (int) $value;
            }
        }
        throw Api_problem::plain(400, "Invalid URL: Cannot parse value at index {$index} with value `{$value}` to a `i32`");
    }

    /**
     * The query string's known fields, as serde_urlencoded fills a struct of
     * `Option`s: each is null when absent.
     *
     * @param array<string, 'string'|'u32'|'uuid'> $fields
     * @return array<string, mixed>
     */
    public static function query(array $fields): array {
        $values = array_fill_keys(array_keys($fields), null);
        $seen = [];
        $query = (string) ($_SERVER['QUERY_STRING'] ?? '');

        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = str_contains($pair, '=') ? explode('=', $pair, 2) : [$pair, ''];
            $key = self::form_decode($key);
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            if (isset($seen[$key])) {
                throw self::query_problem("duplicate field `{$key}`");
            }
            $seen[$key] = true;
            $value = self::form_decode($value);

            // A value's error carries the field's path (serde_path_to_error),
            // a duplicate does not: it is the struct's own error.
            $values[$key] = match ($fields[$key]) {
                'string' => $value,
                'u32' => self::u32($value) ?? throw self::query_problem("{$key}: " . self::u32_error($value)),
                'uuid' => self::uuid_error($value) === null
                    ? self::canonical_uuid($value)
                    : throw self::query_problem("{$key}: UUID parsing failed: " . self::uuid_error($value)),
            };
        }
        return $values;
    }

    /**
     * uuid's `Display` for why $text is not a UUID, or null when it is one.
     * A port of `uuid::parser::try_parse` and `InvalidUuid::into_err`.
     */
    public static function uuid_error(string $text): ?string {
        $length = strlen($text);
        if (self::well_formed($text)) {
            return null;
        }

        // The inner slice the failed parse reports on, and what it was asked
        // to be: a 38-byte braced or 45-byte URN form is judged without its
        // wrapper, as a hyphenated UUID.
        $requested = 'any';
        if ($length === 38 && $text[0] === '{' && $text[37] === '}') {
            [$text, $requested] = [substr($text, 1, 36), 'hyphenated'];
        } elseif ($length === 45 && str_starts_with($text, 'urn:uuid:')) {
            [$text, $requested] = [substr($text, 9), 'hyphenated'];
        } elseif ($length === 36) {
            $requested = 'hyphenated';
        }
        $length = strlen($text);

        if ($length === 0 || $length > 45) {
            return "invalid length: found {$length}";
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            return 'non-UTF8 input';
        }

        $start = 0;
        $end = $length;
        $format = $requested;
        if ($requested === 'any' && $length >= 2 && $text[0] === '{' && $text[$length - 1] === '}') {
            [$start, $end, $format] = [1, $length - 1, 'braced'];
        } elseif ($requested === 'any' && str_starts_with($text, 'urn:uuid:')) {
            [$start, $format] = [9, 'urn'];
        }

        $hyphens = 0;
        $group_bounds = [0, 0, 0, 0];
        $body = substr($text, $start, $end - $start);
        $offset = 0;
        foreach (mb_str_split($body, 1, 'UTF-8') as $character) {
            $index = $offset;
            $offset += strlen($character);
            if (strlen($character) === 1 && ctype_xdigit($character)) {
                continue;
            }
            if ($character === '-') {
                if ($format === 'any') {
                    $format = 'hyphenated';
                }
                if ($hyphens < 4) {
                    $group_bounds[$hyphens] = $index;
                }
                $hyphens++;
                continue;
            }
            return "invalid character: found `{$character}` at " . ($index + $start);
        }

        if ($format === 'any') {
            return "invalid length: found {$length}";
        }
        if ($hyphens !== 4) {
            return 'invalid group count: expected 5, found ' . ($hyphens + 1);
        }

        $block_starts = [0, 9, 14, 19, 24];
        $expected = [8, 4, 4, 4, 12];
        for ($i = 0; $i < 4; $i++) {
            if ($group_bounds[$i] !== $block_starts[$i + 1] - 1) {
                $found = $group_bounds[$i] - $block_starts[$i];
                return "invalid group length in group {$i}: expected {$expected[$i]}, found {$found}";
            }
        }
        $found = $length - $block_starts[4];
        return "invalid group length in group 4: expected 12, found {$found}";
    }

    /**
     * A valid UUID in any of uuid's accepted forms, written in canonical form:
     * lowercase and hyphenated.
     */
    public static function canonical_uuid(string $text): string {
        $hex = strtolower(str_replace('-', '', match (strlen($text)) {
            38 => substr($text, 1, 36),
            45 => substr($text, 9),
            default => $text,
        }));
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }

    private static function well_formed(string $text): bool {
        $hyphenated = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
        return (bool) preg_match("/^(?:[0-9a-fA-F]{32}|{$hyphenated}|\\{{$hyphenated}\\}|urn:uuid:{$hyphenated})$/D", $text);
    }

    /**
     * `u32::from_str`, or null when it fails.
     */
    private static function u32(string $value): ?int {
        return self::u32_error($value) === null ? (int) ltrim(ltrim($value, '+'), '0') : null;
    }

    /**
     * `ParseIntError`'s words for why $value is not a u32, or null when it is one.
     */
    private static function u32_error(string $value): ?string {
        $digits = str_starts_with($value, '+') ? substr($value, 1) : $value;
        if ($value === '') {
            return 'cannot parse integer from empty string';
        }
        if ($digits === '' || !ctype_digit($digits)) {
            return 'invalid digit found in string';
        }
        $digits = ltrim($digits, '0');
        if (strlen($digits) > 10 || ($digits !== '' && (int) $digits > 4294967295)) {
            return 'number too large to fit in target type';
        }
        return null;
    }

    /**
     * application/x-www-form-urlencoded decoding, invalid UTF-8 replaced as
     * form_urlencoded's lossy decoder does.
     */
    private static function form_decode(string $part): string {
        $decoded = rawurldecode(str_replace('+', ' ', $part));
        if (mb_check_encoding($decoded, 'UTF-8')) {
            return $decoded;
        }
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        $scrubbed = mb_scrub($decoded, 'UTF-8');
        mb_substitute_character($previous);
        return $scrubbed;
    }

    private static function query_problem(string $error): Api_problem {
        return Api_problem::plain(400, "Failed to deserialize query string: {$error}");
    }
}
