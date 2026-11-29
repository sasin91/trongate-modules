<?php
/**
 * serde_json 1.0.151's `Deserializer::from_slice`, run under
 * serde_path_to_error 0.1.20 the way axum 0.8's `Json<T>` runs it, and
 * `serde_json::from_value`, ported closely enough that every error carries
 * the same text, the same position and the same path as in the Rust API.
 *
 * The Rust type is described by a `Json_type`; the parse is streaming, so
 * which error wins is decided by the same order of events as in Rust (a type
 * error in the first field beats a syntax error further on; trailing
 * characters are noticed only after a successful deserialization).
 *
 * Function names follow serde_json's `de.rs` and `read.rs` (SliceRead), so
 * the two can be read side by side. serde_json is built here without
 * `float_roundtrip` and `arbitrary_precision`, as in the Rust API.
 */
final class Json_deserializer {

    private const MESSAGES = [
        'EofWhileParsingList' => ['EOF while parsing a list', 'eof'],
        'EofWhileParsingObject' => ['EOF while parsing an object', 'eof'],
        'EofWhileParsingString' => ['EOF while parsing a string', 'eof'],
        'EofWhileParsingValue' => ['EOF while parsing a value', 'eof'],
        'ExpectedColon' => ['expected `:`', 'syntax'],
        'ExpectedListCommaOrEnd' => ['expected `,` or `]`', 'syntax'],
        'ExpectedObjectCommaOrEnd' => ['expected `,` or `}`', 'syntax'],
        'ExpectedSomeIdent' => ['expected ident', 'syntax'],
        'ExpectedSomeValue' => ['expected value', 'syntax'],
        'InvalidEscape' => ['invalid escape', 'syntax'],
        'InvalidNumber' => ['invalid number', 'syntax'],
        'NumberOutOfRange' => ['number out of range', 'syntax'],
        'InvalidUnicodeCodePoint' => ['invalid unicode code point', 'syntax'],
        'ControlCharacterWhileParsingString' => ['control character (\u0000-\u001F) found while parsing a string', 'syntax'],
        'KeyMustBeAString' => ['key must be a string', 'syntax'],
        'LoneLeadingSurrogateInHexEscape' => ['lone leading surrogate in hex escape', 'syntax'],
        'TrailingComma' => ['trailing comma', 'syntax'],
        'TrailingCharacters' => ['trailing characters', 'syntax'],
        'UnexpectedEndOfHexEscape' => ['unexpected end of hex escape', 'syntax'],
        'RecursionLimitExceeded' => ['recursion limit exceeded', 'syntax'],
    ];

    private const U64_MAX = '18446744073709551615';

    private int $index = 0;
    private int $length;
    private int $remaining_depth = 128;
    /** serde_path_to_error's Track: the chain where the first error was seen. */
    private ?array $track = null;

    private function __construct(private readonly string $slice) {
        $this->length = strlen($slice);
    }

    /**
     * What axum's `Json::<T>::from_bytes` does: deserialize through
     * serde_path_to_error, then `Deserializer::end()`.
     *
     * Throws Json_error. Its `path` is set for an error from deserializing
     * (render it with `with_path()`); an error from `end()` has an empty path.
     */
    public static function from_slice(string $bytes, Json_type $type): mixed {
        $de = new self($bytes);
        try {
            $value = $de->deserialize($type, []);
        } catch (Json_error $e) {
            $e->path = $de->track ?? [];
            throw $e;
        }

        if ($de->parse_whitespace() !== null) {
            $e = $de->peek_error('TrailingCharacters');
            $e->path = [];
            throw $e;
        }
        return $value;
    }

    /**
     * `serde_json::from_value::<T>(value)`: no positions, no path, objects
     * visited in key order. Throws Json_error.
     */
    public static function from_value(mixed $value, Json_type $type): mixed {
        return Json_value_deserializer::deserialize($value, $type);
    }

    // ---------------------------------------------------------------------
    // Errors and positions

    private function position_of_index(int $i): array {
        $start_of_line = 0;
        if ($i > 0) {
            $newline = strrpos(substr($this->slice, 0, $i), "\n");
            if ($newline !== false) {
                $start_of_line = $newline + 1;
            }
        }
        return [1 + substr_count($this->slice, "\n", 0, $start_of_line), $i - $start_of_line];
    }

    private function make(string $code, int $i): Json_error {
        [$line, $column] = $this->position_of_index($i);
        [$message, $category] = self::MESSAGES[$code];
        return new Json_error($message, $category, $line, $column);
    }

    /** Error caused by a byte from next_char(). */
    private function error(string $code): Json_error {
        return $this->make($code, $this->index);
    }

    /** Error caused by a byte from peek(). */
    private function peek_error(string $code): Json_error {
        return $this->make($code, min($this->length, $this->index + 1));
    }

    /** `Error::fix_position`: a positionless (custom) error gets the current position. */
    private function fix_position(Json_error $e): Json_error {
        if ($e->json_line !== 0) {
            return $e;
        }
        [$line, $column] = $this->position_of_index($this->index);
        return new Json_error($e->reason, $e->category, $line, $column);
    }

    private function trigger(array $chain): void {
        $this->track ??= $chain;
    }

    // ---------------------------------------------------------------------
    // Reading

    private function peek(): ?int {
        return $this->index < $this->length ? ord($this->slice[$this->index]) : null;
    }

    private function peek_or_null(): int {
        return $this->peek() ?? 0;
    }

    private function next_char(): ?int {
        if ($this->index < $this->length) {
            return ord($this->slice[$this->index++]);
        }
        return null;
    }

    private function next_char_or_null(): int {
        return $this->next_char() ?? 0;
    }

    private function eat_char(): void {
        $this->index++;
    }

    private function parse_whitespace(): ?int {
        while (true) {
            $c = $this->peek();
            if ($c === 0x20 || $c === 0x0A || $c === 0x09 || $c === 0x0D) {
                $this->index++;
                continue;
            }
            return $c;
        }
    }

    private function parse_ident(string $ident): void {
        for ($k = 0, $n = strlen($ident); $k < $n; $k++) {
            $next = $this->next_char();
            if ($next === null) {
                throw $this->error('EofWhileParsingValue');
            }
            if ($next !== ord($ident[$k])) {
                throw $this->error('ExpectedSomeIdent');
            }
        }
    }

    private static function is_escape(int $c): bool {
        return $c === 0x22 || $c === 0x5C || $c < 0x20;
    }

    private function skip_to_escape(): void {
        while ($this->index < $this->length && !self::is_escape(ord($this->slice[$this->index]))) {
            $this->index++;
        }
    }

    /** SliceRead::parse_str_bytes with validation; the opening quote is already eaten. */
    private function parse_str(): string {
        $scratch = '';
        $start = $this->index;
        while (true) {
            $this->skip_to_escape();
            if ($this->index === $this->length) {
                throw $this->error('EofWhileParsingString');
            }
            $c = ord($this->slice[$this->index]);
            if ($c === 0x22) {
                $scratch .= substr($this->slice, $start, $this->index - $start);
                $this->index++;
                if (!self::is_utf8($scratch)) {
                    throw $this->error('InvalidUnicodeCodePoint');
                }
                return $scratch;
            }
            if ($c === 0x5C) {
                $scratch .= substr($this->slice, $start, $this->index - $start);
                $this->index++;
                $this->parse_escape($scratch);
                $start = $this->index;
                continue;
            }
            $this->index++;
            throw $this->error('ControlCharacterWhileParsingString');
        }
    }

    private static function is_utf8(string $s): bool {
        return preg_match('//u', $s) === 1;
    }

    private function next_or_eof(): int {
        return $this->next_char() ?? throw $this->error('EofWhileParsingString');
    }

    private function peek_or_eof(): int {
        return $this->peek() ?? throw $this->error('EofWhileParsingString');
    }

    private function parse_escape(string &$scratch): void {
        $ch = $this->next_or_eof();
        switch ($ch) {
            case 0x22: $scratch .= '"'; return;
            case 0x5C: $scratch .= '\\'; return;
            case 0x2F: $scratch .= '/'; return;
            case 0x62: $scratch .= "\x08"; return;
            case 0x66: $scratch .= "\x0C"; return;
            case 0x6E: $scratch .= "\n"; return;
            case 0x72: $scratch .= "\r"; return;
            case 0x74: $scratch .= "\t"; return;
            case 0x75: $this->parse_unicode_escape($scratch); return;
            default: throw $this->error('InvalidEscape');
        }
    }

    private function decode_hex_escape(): int {
        if ($this->length - $this->index >= 4) {
            $digits = substr($this->slice, $this->index, 4);
            $this->index += 4;
            if (!ctype_xdigit($digits)) {
                throw $this->error('InvalidEscape');
            }
            return hexdec($digits);
        }
        $this->index = $this->length;
        throw $this->error('EofWhileParsingString');
    }

    private function parse_unicode_escape(string &$scratch): void {
        $n = $this->decode_hex_escape();
        if ($n >= 0xDC00 && $n <= 0xDFFF) {
            throw $this->error('LoneLeadingSurrogateInHexEscape');
        }
        if ($n < 0xD800 || $n > 0xDBFF) {
            $scratch .= mb_chr($n, 'UTF-8');
            return;
        }
        $n1 = $n;
        if ($this->peek_or_eof() === 0x5C) {
            $this->eat_char();
        } else {
            $this->eat_char();
            throw $this->error('UnexpectedEndOfHexEscape');
        }
        if ($this->peek_or_eof() === 0x75) {
            $this->eat_char();
        } else {
            $this->eat_char();
            throw $this->error('UnexpectedEndOfHexEscape');
        }
        $n2 = $this->decode_hex_escape();
        if ($n2 < 0xDC00 || $n2 > 0xDFFF) {
            throw $this->error('LoneLeadingSurrogateInHexEscape');
        }
        $scratch .= mb_chr(((($n1 - 0xD800) << 10) | ($n2 - 0xDC00)) + 0x10000, 'UTF-8');
    }

    private function ignore_str(): void {
        while (true) {
            $this->skip_to_escape();
            if ($this->index === $this->length) {
                throw $this->error('EofWhileParsingString');
            }
            $c = ord($this->slice[$this->index]);
            if ($c === 0x22) {
                $this->index++;
                return;
            }
            if ($c === 0x5C) {
                $this->index++;
                $this->ignore_escape();
                continue;
            }
            throw $this->error('ControlCharacterWhileParsingString');
        }
    }

    private function ignore_escape(): void {
        $ch = $this->next_or_eof();
        if (in_array($ch, [0x22, 0x5C, 0x2F, 0x62, 0x66, 0x6E, 0x72, 0x74], true)) {
            return;
        }
        if ($ch === 0x75) {
            $this->decode_hex_escape();
            return;
        }
        throw $this->error('InvalidEscape');
    }

    // ---------------------------------------------------------------------
    // Numbers. A number is ['u', int|string] (u64; a string above
    // PHP_INT_MAX), ['i', int] (negative i64) or ['f', float].

    private static function u64_append(string $significand, int $digit): ?string {
        $next = $significand === '0' ? (string) $digit : $significand . $digit;
        if (strlen($next) > 20 || (strlen($next) === 20 && strcmp($next, self::U64_MAX) > 0)) {
            return null;
        }
        return $next;
    }

    private static function u64_value(string $digits): int|string {
        return strlen($digits) < 19 || (strlen($digits) === 19 && strcmp($digits, (string) PHP_INT_MAX) <= 0) ? (int) $digits : $digits;
    }

    private function parse_integer(bool $positive): array {
        $next = $this->next_char();
        if ($next === null) {
            throw $this->error('EofWhileParsingValue');
        }
        if ($next === 0x30) {
            $peek = $this->peek_or_null();
            if ($peek >= 0x30 && $peek <= 0x39) {
                throw $this->peek_error('InvalidNumber');
            }
            return $this->parse_number($positive, '0');
        }
        if ($next >= 0x31 && $next <= 0x39) {
            $significand = chr($next);
            while (true) {
                $c = $this->peek_or_null();
                if ($c >= 0x30 && $c <= 0x39) {
                    $grown = self::u64_append($significand, $c - 0x30);
                    if ($grown === null) {
                        return ['f', $this->parse_long_integer($positive, $significand)];
                    }
                    $this->eat_char();
                    $significand = $grown;
                    continue;
                }
                return $this->parse_number($positive, $significand);
            }
        }
        throw $this->error('InvalidNumber');
    }

    private function parse_number(bool $positive, string $significand): array {
        $c = $this->peek_or_null();
        if ($c === 0x2E) {
            return ['f', $this->parse_decimal($positive, $significand, 0)];
        }
        if ($c === 0x65 || $c === 0x45) {
            return ['f', $this->parse_exponent($positive, $significand, 0)];
        }
        if ($positive) {
            return ['u', self::u64_value($significand)];
        }
        // (significand as i64).wrapping_neg(), a float on underflow or `-0`.
        if ($significand === '0') {
            return ['f', -0.0];
        }
        if ($significand === '9223372036854775808') {
            return ['i', PHP_INT_MIN];
        }
        $value = self::u64_value($significand);
        if (is_int($value)) {
            return ['i', -$value];
        }
        return ['f', -((float) $significand)];
    }

    private static function overflow_i32(int $a, int $b): bool {
        return $a * 10 + $b > 2147483647;
    }

    private function parse_decimal(bool $positive, string $significand, int $exponent_before_decimal_point): float {
        $this->eat_char();
        $exponent_after_decimal_point = 0;
        while (true) {
            $c = $this->peek_or_null();
            if ($c < 0x30 || $c > 0x39) {
                break;
            }
            $grown = self::u64_append($significand, $c - 0x30);
            if ($grown === null) {
                return $this->parse_decimal_overflow($positive, $significand, $exponent_before_decimal_point + $exponent_after_decimal_point);
            }
            $this->eat_char();
            $significand = $grown;
            $exponent_after_decimal_point--;
        }

        if ($exponent_after_decimal_point === 0) {
            throw $this->peek() !== null ? $this->peek_error('InvalidNumber') : $this->peek_error('EofWhileParsingValue');
        }

        $exponent = $exponent_before_decimal_point + $exponent_after_decimal_point;
        $c = $this->peek_or_null();
        if ($c === 0x65 || $c === 0x45) {
            return $this->parse_exponent($positive, $significand, $exponent);
        }
        return $this->f64_from_parts($positive, $significand, $exponent);
    }

    private function parse_exponent(bool $positive, string $significand, int $starting_exp): float {
        $this->eat_char();
        $c = $this->peek_or_null();
        $positive_exp = true;
        if ($c === 0x2B) {
            $this->eat_char();
        } elseif ($c === 0x2D) {
            $this->eat_char();
            $positive_exp = false;
        }

        $next = $this->next_char();
        if ($next === null) {
            throw $this->error('EofWhileParsingValue');
        }
        if ($next < 0x30 || $next > 0x39) {
            throw $this->error('InvalidNumber');
        }
        $exp = $next - 0x30;

        while (true) {
            $c = $this->peek_or_null();
            if ($c < 0x30 || $c > 0x39) {
                break;
            }
            $this->eat_char();
            $digit = $c - 0x30;
            if (self::overflow_i32($exp, $digit)) {
                return $this->parse_exponent_overflow($positive, $significand === '0', $positive_exp);
            }
            $exp = $exp * 10 + $digit;
        }

        // i32 saturating arithmetic
        $final_exp = $positive_exp ? $starting_exp + $exp : $starting_exp - $exp;
        $final_exp = max(-2147483648, min(2147483647, $final_exp));
        return $this->f64_from_parts($positive, $significand, $final_exp);
    }

    private function parse_decimal_overflow(bool $positive, string $significand, int $exponent): float {
        while (true) {
            $c = $this->peek_or_null();
            if ($c < 0x30 || $c > 0x39) {
                break;
            }
            $this->eat_char();
        }
        $c = $this->peek_or_null();
        if ($c === 0x65 || $c === 0x45) {
            return $this->parse_exponent($positive, $significand, $exponent);
        }
        return $this->f64_from_parts($positive, $significand, $exponent);
    }

    private function parse_exponent_overflow(bool $positive, bool $zero_significand, bool $positive_exp): float {
        if (!$zero_significand && $positive_exp) {
            throw $this->error('NumberOutOfRange');
        }
        while (true) {
            $c = $this->peek_or_null();
            if ($c < 0x30 || $c > 0x39) {
                break;
            }
            $this->eat_char();
        }
        return $positive ? 0.0 : -0.0;
    }

    private function parse_long_integer(bool $positive, string $significand): float {
        $exponent = 0;
        while (true) {
            $c = $this->peek_or_null();
            if ($c >= 0x30 && $c <= 0x39) {
                $this->eat_char();
                $exponent++;
                continue;
            }
            if ($c === 0x2E) {
                return $this->parse_decimal($positive, $significand, $exponent);
            }
            if ($c === 0x65 || $c === 0x45) {
                return $this->parse_exponent($positive, $significand, $exponent);
            }
            return $this->f64_from_parts($positive, $significand, $exponent);
        }
    }

    private static function pow10(int $n): float {
        static $table = [];
        return $table[$n] ??= (float) ('1e' . $n);
    }

    private function f64_from_parts(bool $positive, string $significand, int $exponent): float {
        $f = (float) $significand;
        while (true) {
            $abs = abs($exponent);
            if ($abs <= 308) {
                $pow = self::pow10($abs);
                if ($exponent >= 0) {
                    $f *= $pow;
                    if (is_infinite($f)) {
                        throw $this->error('NumberOutOfRange');
                    }
                } else {
                    $f /= $pow;
                }
                break;
            }
            if ($f == 0.0) {
                break;
            }
            if ($exponent >= 0) {
                throw $this->error('NumberOutOfRange');
            }
            $f /= 1e308;
            $exponent += 308;
        }
        return $positive ? $f : -$f;
    }

    private function parse_any_number(bool $positive): array {
        return $this->parse_integer($positive);
    }

    private function ignore_integer(): void {
        $c = $this->next_char_or_null();
        if ($c === 0x30) {
            $p = $this->peek_or_null();
            if ($p >= 0x30 && $p <= 0x39) {
                throw $this->peek_error('InvalidNumber');
            }
        } elseif ($c >= 0x31 && $c <= 0x39) {
            while (($p = $this->peek_or_null()) >= 0x30 && $p <= 0x39) {
                $this->eat_char();
            }
        } else {
            throw $this->error('InvalidNumber');
        }

        $p = $this->peek_or_null();
        if ($p === 0x2E) {
            $this->ignore_decimal();
        } elseif ($p === 0x65 || $p === 0x45) {
            $this->ignore_exponent();
        }
    }

    private function ignore_decimal(): void {
        $this->eat_char();
        $any = false;
        while (($p = $this->peek_or_null()) >= 0x30 && $p <= 0x39) {
            $this->eat_char();
            $any = true;
        }
        if (!$any) {
            throw $this->peek_error('InvalidNumber');
        }
        $p = $this->peek_or_null();
        if ($p === 0x65 || $p === 0x45) {
            $this->ignore_exponent();
        }
    }

    private function ignore_exponent(): void {
        $this->eat_char();
        $p = $this->peek_or_null();
        if ($p === 0x2B || $p === 0x2D) {
            $this->eat_char();
        }
        $c = $this->next_char_or_null();
        if ($c < 0x30 || $c > 0x39) {
            throw $this->error('InvalidNumber');
        }
        while (($p = $this->peek_or_null()) >= 0x30 && $p <= 0x39) {
            $this->eat_char();
        }
    }

    // ---------------------------------------------------------------------
    // Structure

    private function parse_object_colon(): void {
        $c = $this->parse_whitespace();
        if ($c === 0x3A) {
            $this->eat_char();
            return;
        }
        throw $c !== null ? $this->peek_error('ExpectedColon') : $this->peek_error('EofWhileParsingObject');
    }

    private function end_seq(): void {
        $c = $this->parse_whitespace();
        if ($c === 0x5D) {
            $this->eat_char();
            return;
        }
        if ($c === 0x2C) {
            $this->eat_char();
            throw $this->parse_whitespace() === 0x5D ? $this->peek_error('TrailingComma') : $this->peek_error('TrailingCharacters');
        }
        throw $c !== null ? $this->peek_error('TrailingCharacters') : $this->peek_error('EofWhileParsingList');
    }

    private function end_map(): void {
        $c = $this->parse_whitespace();
        if ($c === 0x7D) {
            $this->eat_char();
            return;
        }
        if ($c === 0x2C) {
            throw $this->peek_error('TrailingComma');
        }
        throw $c !== null ? $this->peek_error('TrailingCharacters') : $this->peek_error('EofWhileParsingObject');
    }

    private function ignore_value(): void {
        $stack = [];
        $enclosing = null;

        while (true) {
            $peek = $this->parse_whitespace();
            if ($peek === null) {
                throw $this->peek_error('EofWhileParsingValue');
            }

            $frame = null;
            switch ($peek) {
                case 0x6E: $this->eat_char(); $this->parse_ident('ull'); break;
                case 0x74: $this->eat_char(); $this->parse_ident('rue'); break;
                case 0x66: $this->eat_char(); $this->parse_ident('alse'); break;
                case 0x2D: $this->eat_char(); $this->ignore_integer(); break;
                case 0x22: $this->eat_char(); $this->ignore_str(); break;
                case 0x5B:
                case 0x7B:
                    if ($enclosing !== null) {
                        $stack[] = $enclosing;
                        $enclosing = null;
                    }
                    $this->eat_char();
                    $frame = $peek;
                    break;
                default:
                    if ($peek >= 0x30 && $peek <= 0x39) {
                        $this->ignore_integer();
                        break;
                    }
                    throw $this->peek_error('ExpectedSomeValue');
            }

            if ($frame !== null) {
                $accept_comma = false;
            } elseif ($enclosing !== null) {
                $frame = $enclosing;
                $enclosing = null;
                $accept_comma = true;
            } elseif ($stack !== []) {
                $frame = array_pop($stack);
                $accept_comma = true;
            } else {
                return;
            }

            while (true) {
                $c = $this->parse_whitespace();
                if ($c === 0x2C && $accept_comma) {
                    $this->eat_char();
                    break;
                } elseif (($c === 0x5D && $frame === 0x5B) || ($c === 0x7D && $frame === 0x7B)) {
                    // closes the frame, below
                } elseif ($c !== null) {
                    if ($accept_comma) {
                        throw $this->peek_error($frame === 0x5B ? 'ExpectedListCommaOrEnd' : 'ExpectedObjectCommaOrEnd');
                    }
                    break;
                } else {
                    throw $this->peek_error($frame === 0x5B ? 'EofWhileParsingList' : 'EofWhileParsingObject');
                }

                $this->eat_char();
                if ($stack === []) {
                    return;
                }
                $frame = array_pop($stack);
                $accept_comma = true;
            }

            if ($frame === 0x7B) {
                $c = $this->parse_whitespace();
                if ($c === 0x22) {
                    $this->eat_char();
                } elseif ($c !== null) {
                    throw $this->peek_error('KeyMustBeAString');
                } else {
                    throw $this->peek_error('EofWhileParsingObject');
                }
                $this->ignore_str();
                $c = $this->parse_whitespace();
                if ($c === 0x3A) {
                    $this->eat_char();
                } elseif ($c !== null) {
                    throw $this->peek_error('ExpectedColon');
                } else {
                    throw $this->peek_error('EofWhileParsingObject');
                }
            }

            $enclosing = $frame;
        }
    }

    /**
     * Deserializer::peek_invalid_type: parse the offending value and report
     * it as unexpected, positioned after it.
     */
    private function peek_invalid_type(string $expected): Json_error {
        $c = $this->peek_or_null();
        switch ($c) {
            case 0x6E:
                $this->eat_char();
                $this->parse_ident('ull');
                $err = Json_value_deserializer::invalid_type(['null'], $expected);
                break;
            case 0x74:
                $this->eat_char();
                $this->parse_ident('rue');
                $err = Json_value_deserializer::invalid_type(['bool', true], $expected);
                break;
            case 0x66:
                $this->eat_char();
                $this->parse_ident('alse');
                $err = Json_value_deserializer::invalid_type(['bool', false], $expected);
                break;
            case 0x2D:
                $this->eat_char();
                $err = Json_value_deserializer::invalid_type(self::unexpected_number($this->parse_any_number(false)), $expected);
                break;
            case 0x22:
                $this->eat_char();
                $err = Json_value_deserializer::invalid_type(['str', $this->parse_str()], $expected);
                break;
            case 0x5B:
                $err = Json_value_deserializer::invalid_type(['seq'], $expected);
                break;
            case 0x7B:
                $err = Json_value_deserializer::invalid_type(['map'], $expected);
                break;
            default:
                if ($c >= 0x30 && $c <= 0x39) {
                    $err = Json_value_deserializer::invalid_type(self::unexpected_number($this->parse_any_number(true)), $expected);
                    break;
                }
                return $this->peek_error('ExpectedSomeValue');
        }
        return $this->fix_position($err);
    }

    private static function unexpected_number(array $number): array {
        return match ($number[0]) {
            'u' => ['unsigned', $number[1]],
            'i' => ['signed', $number[1]],
            'f' => ['float', $number[1]],
        };
    }

    // ---------------------------------------------------------------------
    // Types

    /**
     * serde_path_to_error's Deserializer wrapper around one value: whatever
     * fails inside it is attributed to `$chain`, unless something deeper
     * already claimed the error.
     */
    private function deserialize(Json_type $type, array $chain): mixed {
        try {
            return $this->deserialize_type($type, $chain);
        } catch (Json_error $e) {
            $this->trigger($chain);
            throw $e;
        }
    }

    private function deserialize_type(Json_type $type, array $chain): mixed {
        switch ($type->kind) {
            case 'string':
            case 'uuid':
            case 'datetime':
                return $this->deserialize_str($type);
            case 'bool':
                return $this->deserialize_bool($type);
            case 'f64': case 'f32':
            case 'i8': case 'i16': case 'i32': case 'i64':
            case 'u8': case 'u16': case 'u32': case 'u64':
                return $this->deserialize_number($type);
            case 'option':
                if ($this->parse_whitespace() === 0x6E) {
                    $this->eat_char();
                    $this->parse_ident('ull');
                    return null;
                }
                return $this->deserialize($type->args['inner'], $chain);
            case 'vec':
                return $this->deserialize_compound($type, $chain, 0x5B);
            case 'map':
                return $this->deserialize_compound($type, $chain, 0x7B);
            case 'struct':
                // A struct with a flattened field is deserialized as a map.
                return $this->deserialize_compound($type, $chain, $type->args['flatten'] === null ? null : 0x7B);
            case 'enum':
                return $this->deserialize_enum($type, $chain);
            case 'value':
                return $this->deserialize_any($chain, false);
            case 'content':
                return $this->deserialize_any($chain, true);
        }
        throw new LogicException("unknown type {$type->kind}");
    }

    private function deserialize_str(Json_type $type): mixed {
        $peek = $this->parse_whitespace();
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingValue');
        }
        try {
            if ($peek !== 0x22) {
                throw $this->peek_invalid_type($type->expecting());
            }
            $this->eat_char();
            return Json_value_deserializer::visit_str($type, $this->parse_str());
        } catch (Json_error $e) {
            throw $this->fix_position($e);
        }
    }

    private function deserialize_bool(Json_type $type): bool {
        $peek = $this->parse_whitespace();
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingValue');
        }
        try {
            if ($peek === 0x74) {
                $this->eat_char();
                $this->parse_ident('rue');
                return true;
            }
            if ($peek === 0x66) {
                $this->eat_char();
                $this->parse_ident('alse');
                return false;
            }
            throw $this->peek_invalid_type($type->expecting());
        } catch (Json_error $e) {
            throw $this->fix_position($e);
        }
    }

    private function deserialize_number(Json_type $type): mixed {
        $peek = $this->parse_whitespace();
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingValue');
        }
        try {
            if ($peek === 0x2D) {
                $this->eat_char();
                return Json_value_deserializer::visit_number($type, $this->parse_integer(false));
            }
            if ($peek >= 0x30 && $peek <= 0x39) {
                return Json_value_deserializer::visit_number($type, $this->parse_integer(true));
            }
            throw $this->peek_invalid_type($type->expecting());
        } catch (Json_error $e) {
            throw $this->fix_position($e);
        }
    }

    private function enter(): void {
        $this->remaining_depth--;
        if ($this->remaining_depth === 0) {
            throw $this->peek_error('RecursionLimitExceeded');
        }
    }

    /**
     * deserialize_seq / deserialize_map / deserialize_struct: `$open` is the
     * one bracket accepted, or null for a struct, which takes either.
     */
    private function deserialize_compound(Json_type $type, array $chain, ?int $open): mixed {
        $peek = $this->parse_whitespace();
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingValue');
        }
        if (($peek !== 0x5B && $peek !== 0x7B) || ($open !== null && $peek !== $open)) {
            throw $this->fix_position($this->peek_invalid_type($type->expecting()));
        }

        $this->enter();
        $this->eat_char();
        $error = null;
        $value = null;
        try {
            $value = $peek === 0x5B ? $this->visit_seq($type, $chain) : $this->visit_map($type, $chain);
        } catch (Json_error $e) {
            $error = $e;
        }
        $this->remaining_depth++;

        try {
            $peek === 0x5B ? $this->end_seq() : $this->end_map();
        } catch (Json_error $e) {
            $error ??= $e;
        }
        if ($error !== null) {
            throw $this->fix_position($error);
        }
        return $value;
    }

    /** SeqAccess::has_next_element */
    private function has_next_element(bool &$first): bool {
        $peek = $this->parse_whitespace();
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingList');
        }
        if ($peek === 0x5D) {
            return false;
        }
        if ($first) {
            $first = false;
            return true;
        }
        if ($peek === 0x2C) {
            $this->eat_char();
            $c = $this->parse_whitespace();
            if ($c === 0x5D) {
                throw $this->peek_error('TrailingComma');
            }
            if ($c === null) {
                throw $this->peek_error('EofWhileParsingValue');
            }
            return true;
        }
        throw $this->peek_error('ExpectedListCommaOrEnd');
    }

    /**
     * MapAccess::next_key_seed for a string key, under serde_path_to_error's
     * MapAccess: a failure before the key is read is attributed to a
     * non-string key below `$chain`. Returns null at the end of the map.
     */
    private function next_key(bool &$first, array $chain): ?string {
        try {
            $peek = $this->parse_whitespace();
            if ($peek === null) {
                throw $this->peek_error('EofWhileParsingObject');
            }
            if ($peek === 0x7D) {
                return null;
            }
            if ($first) {
                $first = false;
                if ($peek !== 0x22) {
                    throw $this->peek_error('KeyMustBeAString');
                }
            } elseif ($peek === 0x2C) {
                $this->eat_char();
                $c = $this->parse_whitespace();
                if ($c === 0x7D) {
                    throw $this->peek_error('TrailingComma');
                }
                if ($c === null) {
                    throw $this->peek_error('EofWhileParsingValue');
                }
                if ($c !== 0x22) {
                    throw $this->peek_error('KeyMustBeAString');
                }
            } else {
                throw $this->peek_error('ExpectedObjectCommaOrEnd');
            }
            // MapKey::deserialize_any
            $this->eat_char();
            return $this->parse_str();
        } catch (Json_error $e) {
            $this->trigger([...$chain, ['?']]);
            throw $e;
        }
    }

    private function visit_seq(Json_type $type, array $chain): mixed {
        $first = true;
        if ($type->kind === 'struct') {
            $fields = $type->args['fields'];
            $values = [];
            $index = 0;
            foreach ($fields as $name => $field) {
                if ($this->has_next_element($first)) {
                    $values[$name] = $this->deserialize($field, [...$chain, ['seq', $index]]);
                } elseif ($field->has_default) {
                    $values[$name] = $field->default;
                } else {
                    throw Json_value_deserializer::invalid_length($index, self::struct_seq_expecting($type));
                }
                $index++;
            }
            return $values;
        }

        // Vec<T> (deserialize_struct never gets here for map types)
        $values = [];
        $index = 0;
        while ($this->has_next_element($first)) {
            $values[] = $this->deserialize($type->args['inner'], [...$chain, ['seq', $index]]);
            $index++;
        }
        return $values;
    }

    public static function struct_seq_expecting(Json_type $type): string {
        $count = count($type->args['fields']);
        return 'struct ' . $type->args['name'] . ($count === 1 ? ' with 1 element' : " with {$count} elements");
    }

    private function visit_map(Json_type $type, array $chain): mixed {
        $first = true;
        if ($type->kind === 'struct') {
            $fields = $type->args['fields'];
            $flatten = $type->args['flatten'];
            $seen = [];
            $collect = [];
            while (($key = $this->next_key($first, $chain)) !== null) {
                if (array_key_exists($key, $fields)) {
                    if (array_key_exists($key, $seen)) {
                        throw Json_value_deserializer::custom("duplicate field `{$key}`");
                    }
                    $this->parse_object_colon();
                    $seen[$key] = $this->deserialize($fields[$key], [...$chain, ['map', $key]]);
                } elseif ($flatten !== null) {
                    // __Field::__other: buffered as Content for the flattened field
                    $this->parse_object_colon();
                    $collect[] = [$key, $this->deserialize(Json_type::content(), [...$chain, ['map', $key]])];
                } else {
                    $this->parse_object_colon();
                    try {
                        $this->ignore_value();
                    } catch (Json_error $e) {
                        $this->trigger([...$chain, ['map', $key]]);
                        throw $e;
                    }
                }
            }
            return Json_value_deserializer::finish_struct($type, $seen, $collect);
        }

        // BTreeMap<String, T>
        $entries = [];
        while (($key = $this->next_key($first, $chain)) !== null) {
            $this->parse_object_colon();
            $entries[$key] = $this->deserialize($type->args['inner'], [...$chain, ['map', $key]]);
        }
        uksort($entries, static fn ($a, $b) => strcmp((string) $a, (string) $b));
        return $entries;
    }

    private function deserialize_enum(Json_type $type, array $chain): string {
        $peek = $this->parse_whitespace();
        if ($peek === 0x22) {
            // UnitVariantAccess: the variant is read with deserialize_str
            return $this->deserialize_str($type);
        }
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingValue');
        }
        if ($peek !== 0x7B) {
            throw $this->peek_error('ExpectedSomeValue');
        }

        $this->enter();
        $this->eat_char();
        // VariantAccess::variant_seed
        $c = $this->parse_whitespace();
        if ($c !== 0x22) {
            throw match ($c) {
                0x7D => $this->peek_error('ExpectedSomeValue'),
                null => $this->peek_error('EofWhileParsingObject'),
                default => $this->peek_error('KeyMustBeAString'),
            };
        }
        try {
            $this->eat_char();
            $variant = Json_value_deserializer::visit_str($type, $this->parse_str());
        } catch (Json_error $e) {
            throw $this->fix_position($e);
        }
        $this->parse_object_colon();

        // unit_variant: `()` from the value, attributed to the variant
        try {
            $peek = $this->parse_whitespace();
            if ($peek === null) {
                throw $this->peek_error('EofWhileParsingValue');
            }
            try {
                if ($peek !== 0x6E) {
                    throw $this->peek_invalid_type('unit');
                }
                $this->eat_char();
                $this->parse_ident('ull');
            } catch (Json_error $e) {
                throw $this->fix_position($e);
            }
        } catch (Json_error $e) {
            $this->trigger([...$chain, ['enum', $variant]]);
            throw $e;
        }
        $this->remaining_depth++;

        $c = $this->parse_whitespace();
        if ($c === 0x7D) {
            $this->eat_char();
            return $variant;
        }
        throw $c !== null ? $this->error('ExpectedSomeValue') : $this->error('EofWhileParsingObject');
    }

    /** deserialize_any into serde_json::Value */
    /**
     * deserialize_any into serde_json::Value, or (`$content`) into serde's
     * Content, which keeps an object's keys in document order, repeats
     * included (Json_content_map).
     */
    private function deserialize_any(array $chain, bool $content): mixed {
        $peek = $this->parse_whitespace();
        if ($peek === null) {
            throw $this->peek_error('EofWhileParsingValue');
        }

        switch ($peek) {
            case 0x6E: $this->eat_char(); $this->parse_ident('ull'); return null;
            case 0x74: $this->eat_char(); $this->parse_ident('rue'); return true;
            case 0x66: $this->eat_char(); $this->parse_ident('alse'); return false;
            case 0x2D: $this->eat_char(); return self::value_number($this->parse_any_number(false));
            case 0x22: $this->eat_char(); return $this->parse_str();
            case 0x5B:
            case 0x7B:
                $this->enter();
                $this->eat_char();
                $error = null;
                $value = null;
                try {
                    $first = true;
                    if ($peek === 0x5B) {
                        $value = [];
                        $index = 0;
                        while ($this->has_next_element($first)) {
                            $value[] = $this->deserialize($content ? Json_type::content() : Json_type::value(), [...$chain, ['seq', $index]]);
                            $index++;
                        }
                    } else {
                        $entries = [];
                        $pairs = [];
                        while (($key = $this->next_key($first, $chain)) !== null) {
                            $this->parse_object_colon();
                            $item = $this->deserialize($content ? Json_type::content() : Json_type::value(), [...$chain, ['map', $key]]);
                            $entries[$key] = $item;
                            $pairs[] = [$key, $item];
                        }
                        if ($content) {
                            $value = new Json_content_map($pairs);
                        } else {
                            uksort($entries, static fn ($a, $b) => strcmp((string) $a, (string) $b));
                            $value = (object) $entries;
                        }
                    }
                } catch (Json_error $e) {
                    $error = $e;
                }
                $this->remaining_depth++;
                try {
                    $peek === 0x5B ? $this->end_seq() : $this->end_map();
                } catch (Json_error $e) {
                    $error ??= $e;
                }
                if ($error !== null) {
                    throw $this->fix_position($error);
                }
                return $value;
        }
        if ($peek >= 0x30 && $peek <= 0x39) {
            return self::value_number($this->parse_any_number(true));
        }
        throw $this->peek_error('ExpectedSomeValue');
    }

    private static function value_number(array $number): int|float|Json_u64 {
        if ($number[0] === 'u' && is_string($number[1])) {
            return new Json_u64($number[1]);
        }
        return $number[1];
    }
}

/**
 * serde_json's `Value` deserializer (what `from_value` runs), and the visitor
 * logic and error texts shared with the streaming deserializer: serde's
 * primitive visitors, derived struct and enum visitors, uuid's and chrono's.
 */
final class Json_value_deserializer {

    public static function custom(string $message): Json_error {
        // serde_json's make_error: a trailing " at line L column C" is read
        // back as the position.
        $at = strrpos($message, ' at line ');
        if ($at !== false && preg_match('/\A at line (\d+) column (\d+)\z/', substr($message, $at), $found)
            && strlen($found[1]) < 19 && strlen($found[2]) < 19) {
            return new Json_error(substr($message, 0, $at), 'data', (int) $found[1], (int) $found[2]);
        }
        return new Json_error($message, 'data');
    }

    /** @param array{0: string, 1?: mixed} $unexpected */
    public static function invalid_type(array $unexpected, string $expected): Json_error {
        return self::custom('invalid type: ' . self::unexpected($unexpected) . ', expected ' . $expected);
    }

    public static function invalid_value(array $unexpected, string $expected): Json_error {
        return self::custom('invalid value: ' . self::unexpected($unexpected) . ', expected ' . $expected);
    }

    public static function invalid_length(int $length, string $expected): Json_error {
        return self::custom("invalid length {$length}, expected {$expected}");
    }

    /** serde_json's JsonUnexpected Display */
    public static function unexpected(array $unexpected): string {
        return match ($unexpected[0]) {
            'null' => 'null',
            'bool' => 'boolean `' . ($unexpected[1] ? 'true' : 'false') . '`',
            'unsigned', 'signed' => 'integer `' . $unexpected[1] . '`',
            'float' => 'floating point `' . self::format_float($unexpected[1]) . '`',
            'str' => 'string ' . self::debug_str($unexpected[1]),
            'seq' => 'sequence',
            'map' => 'map',
            'unit_variant' => 'unit variant',
        };
    }

    /**
     * `zmij::Buffer::format`: shortest round-trip digits, fixed notation for
     * decimal exponents -5..=15 (always with a fractional part), otherwise
     * `d.ddde+N`.
     */
    public static function format_float(float $f): string {
        if (is_nan($f)) {
            return 'NaN';
        }
        if (is_infinite($f)) {
            return $f > 0 ? 'inf' : '-inf';
        }
        $sign = ($f < 0 || ($f == 0.0 && fdiv(1, $f) < 0)) ? '-' : '';
        if ($f == 0.0) {
            return $sign . '0.0';
        }

        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        $repr = var_export(abs($f), true);
        ini_set('serialize_precision', $previous);

        $exponent = 0;
        if (preg_match('/^(.*)E([+-]\d+)$/', $repr, $found)) {
            $repr = $found[1];
            $exponent = (int) $found[2];
        }
        [$int, $frac] = array_pad(explode('.', $repr, 2), 2, '');
        $digits = ltrim($int . $frac, '0');
        $leading_zeros = strlen($int . $frac) - strlen($digits);
        // scientific exponent of the first significant digit
        $exp = $exponent + strlen($int) - 1 - $leading_zeros;
        $digits = rtrim($digits, '0');
        $n = strlen($digits);

        if ($exp >= -5 && $exp <= 15) {
            if ($n - 1 <= $exp) {
                return $sign . $digits . str_repeat('0', $exp - $n + 1) . '.0';
            }
            if ($exp >= 0) {
                return $sign . substr($digits, 0, $exp + 1) . '.' . substr($digits, $exp + 1);
            }
            return $sign . '0.' . str_repeat('0', -$exp - 1) . $digits;
        }
        $mantissa = $n > 1 ? $digits[0] . '.' . substr($digits, 1) : $digits;
        return $sign . $mantissa . 'e' . ($exp >= 0 ? '+' : '-') . abs($exp);
    }

    /** Rust's `<str as Debug>::fmt` */
    public static function debug_str(string $s): string {
        $out = '"';
        foreach (mb_str_split($s, 1, 'UTF-8') as $char) {
            $cp = mb_ord($char, 'UTF-8');
            $out .= match (true) {
                $cp === 0 => '\0',
                $cp === 0x09 => '\t',
                $cp === 0x0D => '\r',
                $cp === 0x0A => '\n',
                $cp === 0x5C => '\\\\',
                $cp === 0x22 => '\"',
                $cp >= 0x20 && $cp < 0x7F => $char,
                self::is_grapheme_extended($cp) || !self::is_printable($cp) => sprintf('\u{%x}', $cp),
                default => $char,
            };
        }
        return $out . '"';
    }

    private static function is_grapheme_extended(int $cp): bool {
        return $cp >= 0x300 && IntlChar::hasBinaryProperty($cp, IntlChar::PROPERTY_GRAPHEME_EXTEND);
    }

    private static function is_printable(int $cp): bool {
        if ($cp < 0x20 || ($cp >= 0x7F && $cp < 0xA0)) {
            return false;
        }
        $type = IntlChar::charType($cp);
        return !in_array($type, [
            IntlChar::CHAR_CATEGORY_CONTROL_CHAR,
            IntlChar::CHAR_CATEGORY_FORMAT_CHAR,
            IntlChar::CHAR_CATEGORY_SURROGATE,
            IntlChar::CHAR_CATEGORY_PRIVATE_USE_CHAR,
            IntlChar::CHAR_CATEGORY_UNASSIGNED,
            IntlChar::CHAR_CATEGORY_LINE_SEPARATOR,
            IntlChar::CHAR_CATEGORY_PARAGRAPH_SEPARATOR,
            IntlChar::CHAR_CATEGORY_SPACE_SEPARATOR,
        ], true);
    }

    // ---------------------------------------------------------------------
    // Visitors

    /** A string handed to the type's visitor (visit_str). */
    public static function visit_str(Json_type $type, string $value): mixed {
        switch ($type->kind) {
            case 'string':
                return $value;
            case 'uuid':
                $error = self::uuid_error($value);
                if ($error !== null) {
                    throw self::custom('UUID parsing failed: ' . $error);
                }
                return self::canonical_uuid($value);
            case 'datetime':
                return Json_chrono::parse_utc($value);
            case 'enum':
                if (in_array($value, $type->args['variants'], true)) {
                    return $value;
                }
                $variants = $type->args['variants'];
                if ($variants === []) {
                    throw self::custom("unknown variant `{$value}`, there are no variants");
                }
                throw self::custom("unknown variant `{$value}`, expected " . self::one_of($variants));
        }
        throw self::invalid_type(['str', $value], $type->expecting());
    }

    /** @param list<string> $names */
    private static function one_of(array $names): string {
        return match (count($names)) {
            1 => "`{$names[0]}`",
            2 => "`{$names[0]}` or `{$names[1]}`",
            default => 'one of ' . implode(', ', array_map(static fn ($n) => "`{$n}`", $names)),
        };
    }

    /**
     * A number handed to a numeric type's visitor: visit_u64 / visit_i64 /
     * visit_f64 of serde's primitive visitors.
     *
     * @param array{0: string, 1: int|string|float} $number
     */
    public static function visit_number(Json_type $type, array $number): mixed {
        [$kind, $value] = $number;
        $expecting = $type->expecting();
        if ($type->kind === 'f64') {
            return (float) $value;
        }
        if ($type->kind === 'f32') {
            return unpack('g', pack('g', (float) $value))[1];
        }
        if ($kind === 'f') {
            throw self::invalid_type(['float', $value], $expecting);
        }
        [$min, $max] = match ($type->kind) {
            'i8' => [-128, 127],
            'i16' => [-32768, 32767],
            'i32' => [-2147483648, 2147483647],
            'i64' => [PHP_INT_MIN, PHP_INT_MAX],
            'u8' => [0, 255],
            'u16' => [0, 65535],
            'u32' => [0, 4294967295],
            'u64' => [0, null],
        };
        if ($kind === 'u') {
            if ($max === null) {
                return $value; // u64: int, or digits above PHP_INT_MAX
            }
            if (is_int($value) && $value <= $max) {
                return $value;
            }
            throw self::invalid_value(['unsigned', $value], $expecting);
        }
        // negative i64
        if ($value >= $min) {
            return $value;
        }
        throw self::invalid_value(['signed', $value], $expecting);
    }

    /**
     * The end of a derived struct's visit_map: absent fields are None, their
     * default, or `missing field`, checked in declaration order; then a
     * flattened struct is deserialized from the buffered other entries
     * (`$collect`, [key, Content] in document order) through serde's
     * FlatMapDeserializer, whose errors carry no position of their own.
     *
     * @param array<string, mixed> $seen
     * @param list<array{0: string, 1: mixed}> $collect
     * @return array<string, mixed>
     */
    public static function finish_struct(Json_type $type, array $seen, array $collect = []): array {
        $named = [];
        foreach ($type->args['fields'] as $name => $field) {
            if (array_key_exists($name, $seen)) {
                $named[$name] = $seen[$name];
            } elseif ($field->has_default) {
                $named[$name] = $field->default;
            } elseif ($field->kind === 'option') {
                $named[$name] = null;
            } else {
                throw self::custom("missing field `{$name}`");
            }
        }

        $flatten = $type->args['flatten'] ?? null;
        if ($flatten === null) {
            return $named;
        }

        // FlatStructAccess: the entries whose key is one of the flattened
        // struct's fields, in document order, into its derived visit_map.
        $flat_seen = [];
        $flat_fields = $flatten->args['fields'];
        foreach ($collect as [$key, $content]) {
            $key = (string) $key;
            if (!array_key_exists($key, $flat_fields)) {
                continue;
            }
            if (array_key_exists($key, $flat_seen)) {
                throw self::custom("duplicate field `{$key}`");
            }
            $flat_seen[$key] = self::from_content($content, $flat_fields[$key]);
        }
        $flat = self::finish_struct($flatten, $flat_seen);

        $values = [];
        foreach ($type->args['layout'] as $name) {
            if ($name === null) {
                foreach ($flat as $flat_name => $flat_value) {
                    $values[$flat_name] = $flat_value;
                }
            } else {
                $values[$name] = $named[$name];
            }
        }
        return $values;
    }

    // ---------------------------------------------------------------------
    // serde's private ContentDeserializer, for flattened fields

    private static function content_unexpected(mixed $content): array {
        if ($content instanceof Json_content_map) {
            return ['map'];
        }
        return self::unexpected_value($content);
    }

    /** Content (buffered) to serde_json::Value: objects keyed in order, the last repeat winning. */
    private static function content_to_value(mixed $content): mixed {
        if ($content instanceof Json_content_map) {
            $entries = [];
            foreach ($content->entries as [$key, $item]) {
                $entries[$key] = self::content_to_value($item);
            }
            uksort($entries, static fn ($a, $b) => strcmp((string) $a, (string) $b));
            return (object) $entries;
        }
        if (is_array($content)) {
            return array_map(self::content_to_value(...), $content);
        }
        return $content;
    }

    /** serde_json::Value to Content, as ContentVisitor sees it through Value::deserialize_any. */
    private static function value_to_content(mixed $value): mixed {
        if (self::is_object_value($value)) {
            $pairs = [];
            foreach (self::object_entries($value) as $key => $item) {
                $pairs[] = [(string) $key, self::value_to_content($item)];
            }
            return new Json_content_map($pairs);
        }
        if (is_array($value)) {
            return array_map(self::value_to_content(...), $value);
        }
        return $value;
    }

    /** `T::deserialize(ContentDeserializer::new(content))` */
    public static function from_content(mixed $content, Json_type $type): mixed {
        $expecting = $type->expecting();
        $map = $content instanceof Json_content_map;
        $seq = is_array($content);
        switch ($type->kind) {
            case 'string':
            case 'uuid':
            case 'datetime':
                if (is_string($content)) {
                    return self::visit_str($type, $content);
                }
                throw self::invalid_type(self::content_unexpected($content), $expecting);

            case 'bool':
                if (is_bool($content)) {
                    return $content;
                }
                throw self::invalid_type(self::content_unexpected($content), $expecting);

            case 'f64': case 'f32':
            case 'i8': case 'i16': case 'i32': case 'i64':
            case 'u8': case 'u16': case 'u32': case 'u64':
                $number = match (true) {
                    is_int($content) => [$content < 0 ? 'i' : 'u', $content],
                    $content instanceof Json_u64 => ['u', $content->digits],
                    is_float($content) => ['f', $content],
                    default => throw self::invalid_type(self::content_unexpected($content), $expecting),
                };
                return self::visit_number($type, $number);

            case 'option':
                return $content === null ? null : self::from_content($content, $type->args['inner']);

            case 'value':
                return self::content_to_value($content);

            case 'content':
                return $content;

            case 'vec':
                if ($seq) {
                    return array_map(static fn ($item) => self::from_content($item, $type->args['inner']), $content);
                }
                throw self::invalid_type(self::content_unexpected($content), $expecting);

            case 'map':
                if ($map) {
                    $out = [];
                    foreach ($content->entries as [$key, $item]) {
                        $out[$key] = self::from_content($item, $type->args['inner']);
                    }
                    uksort($out, static fn ($a, $b) => strcmp((string) $a, (string) $b));
                    return $out;
                }
                throw self::invalid_type(self::content_unexpected($content), $expecting);

            case 'struct':
                $flattens = $type->args['flatten'] !== null;
                if ($seq && !$flattens) {
                    // visit_content_seq: the derived visit_seq, then SeqDeserializer::end
                    $values = [];
                    $index = 0;
                    foreach ($type->args['fields'] as $name => $field) {
                        if ($index < count($content)) {
                            $values[$name] = self::from_content($content[$index], $field);
                        } elseif ($field->has_default) {
                            $values[$name] = $field->default;
                        } else {
                            throw self::invalid_length($index, Json_deserializer::struct_seq_expecting($type));
                        }
                        $index++;
                    }
                    $consumed = min($index, count($content));
                    if (count($content) > $consumed) {
                        throw self::invalid_length(count($content), $consumed === 1 ? '1 element in sequence' : "{$consumed} elements in sequence");
                    }
                    return $values;
                }
                if ($map) {
                    $seen = [];
                    $collect = [];
                    $fields = $type->args['fields'];
                    foreach ($content->entries as [$key, $item]) {
                        $key = (string) $key;
                        if (array_key_exists($key, $fields)) {
                            if (array_key_exists($key, $seen)) {
                                throw self::custom("duplicate field `{$key}`");
                            }
                            $seen[$key] = self::from_content($item, $fields[$key]);
                        } elseif ($flattens) {
                            $collect[] = [$key, $item];
                        }
                    }
                    return self::finish_struct($type, $seen, $collect);
                }
                throw self::invalid_type(self::content_unexpected($content), $expecting);

            case 'enum':
                if (is_string($content)) {
                    return self::visit_str($type, $content);
                }
                if ($map) {
                    if (count($content->entries) !== 1) {
                        throw self::invalid_value(['map'], 'map with a single key');
                    }
                    [$key, $inner] = $content->entries[0];
                    $variant = self::visit_str($type, (string) $key);
                    $empty_map = $inner instanceof Json_content_map && $inner->entries === [];
                    if ($inner !== null && !$empty_map) {
                        throw self::invalid_type(self::content_unexpected($inner), 'unit');
                    }
                    return $variant;
                }
                throw self::invalid_type(self::content_unexpected($content), 'string or map');
        }
        throw new LogicException("unknown type {$type->kind}");
    }

    // ---------------------------------------------------------------------
    // from_value

    /** Value::unexpected */
    private static function unexpected_value(mixed $value): array {
        return match (true) {
            $value === null => ['null'],
            is_bool($value) => ['bool', $value],
            is_int($value) => [$value < 0 ? 'signed' : 'unsigned', $value],
            $value instanceof Json_u64 => ['unsigned', $value->digits],
            is_float($value) => ['float', $value],
            is_string($value) => ['str', $value],
            is_array($value) && array_is_list($value) => ['seq'],
            default => ['map'],
        };
    }

    private static function is_object_value(mixed $value): bool {
        return $value instanceof stdClass || (is_array($value) && !array_is_list($value));
    }

    /** @return array<string, mixed> in key order */
    private static function object_entries(mixed $value): array {
        $entries = $value instanceof stdClass ? get_object_vars($value) : $value;
        uksort($entries, static fn ($a, $b) => strcmp((string) $a, (string) $b));
        return $entries;
    }

    public static function deserialize(mixed $value, Json_type $type): mixed {
        $expecting = $type->expecting();
        switch ($type->kind) {
            case 'string':
            case 'uuid':
            case 'datetime':
                if (is_string($value)) {
                    return self::visit_str($type, $value);
                }
                throw self::invalid_type(self::unexpected_value($value), $expecting);

            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                throw self::invalid_type(self::unexpected_value($value), $expecting);

            case 'f64': case 'f32':
            case 'i8': case 'i16': case 'i32': case 'i64':
            case 'u8': case 'u16': case 'u32': case 'u64':
                $number = match (true) {
                    is_int($value) => [$value < 0 ? 'i' : 'u', $value],
                    $value instanceof Json_u64 => ['u', $value->digits],
                    is_float($value) => ['f', $value],
                    default => throw self::invalid_type(self::unexpected_value($value), $expecting),
                };
                return self::visit_number($type, $number);

            case 'option':
                return $value === null ? null : self::deserialize($value, $type->args['inner']);

            case 'value':
                return $value;

            case 'content':
                return self::value_to_content($value);

            case 'vec':
                if (is_array($value) && array_is_list($value)) {
                    return array_map(static fn ($item) => self::deserialize($item, $type->args['inner']), $value);
                }
                throw self::invalid_type(self::unexpected_value($value), $expecting);

            case 'map':
                if (self::is_object_value($value)) {
                    $out = [];
                    foreach (self::object_entries($value) as $key => $item) {
                        $out[$key] = self::deserialize($item, $type->args['inner']);
                    }
                    return $out;
                }
                throw self::invalid_type(self::unexpected_value($value), $expecting);

            case 'struct':
                if ($type->args['flatten'] !== null) {
                    // Value::deserialize_map: objects only, visited in key order
                    if (!self::is_object_value($value)) {
                        throw self::invalid_type(self::unexpected_value($value), $expecting);
                    }
                    $seen = [];
                    $collect = [];
                    $fields = $type->args['fields'];
                    foreach (self::object_entries($value) as $key => $item) {
                        $key = (string) $key;
                        if (array_key_exists($key, $fields)) {
                            $seen[$key] = self::deserialize($item, $fields[$key]);
                        } else {
                            $collect[] = [$key, self::value_to_content($item)];
                        }
                    }
                    return self::finish_struct($type, $seen, $collect);
                }
                if (is_array($value) && array_is_list($value)) {
                    $values = [];
                    $index = 0;
                    foreach ($type->args['fields'] as $name => $field) {
                        if ($index < count($value)) {
                            $values[$name] = self::deserialize($value[$index], $field);
                        } elseif ($field->has_default) {
                            $values[$name] = $field->default;
                        } else {
                            throw self::invalid_length($index, Json_deserializer::struct_seq_expecting($type));
                        }
                        $index++;
                    }
                    if (count($value) > $index) {
                        throw self::invalid_length(count($value), 'fewer elements in array');
                    }
                    return $values;
                }
                if (self::is_object_value($value)) {
                    $seen = [];
                    $fields = $type->args['fields'];
                    foreach (self::object_entries($value) as $key => $item) {
                        $key = (string) $key;
                        if (array_key_exists($key, $fields)) {
                            $seen[$key] = self::deserialize($item, $fields[$key]);
                        }
                    }
                    return self::finish_struct($type, $seen);
                }
                throw self::invalid_type(self::unexpected_value($value), $expecting);

            case 'enum':
                if (is_string($value)) {
                    return self::visit_str($type, $value);
                }
                if (self::is_object_value($value)) {
                    $entries = self::object_entries($value);
                    if (count($entries) !== 1) {
                        throw self::invalid_value(['map'], 'map with a single key');
                    }
                    $variant = self::visit_str($type, (string) array_key_first($entries));
                    $inner = $entries[array_key_first($entries)];
                    if ($inner !== null) {
                        throw self::invalid_type(self::unexpected_value($inner), 'unit');
                    }
                    return $variant;
                }
                throw self::invalid_type(self::unexpected_value($value), 'string or map');
        }
        throw new LogicException("unknown type {$type->kind}");
    }

    // ---------------------------------------------------------------------
    // uuid 1.x

    /** uuid's Display text for why `$text` is not a UUID, or null when it is one. */
    public static function uuid_error(string $text): ?string {
        if (class_exists('Api_params', false) && method_exists('Api_params', 'uuid_error')) {
            return Api_params::uuid_error($text);
        }
        return Json_uuid::error($text);
    }

    public static function canonical_uuid(string $text): string {
        if (class_exists('Api_params', false) && method_exists('Api_params', 'canonical_uuid')) {
            return Api_params::canonical_uuid($text);
        }
        return Json_uuid::canonical($text);
    }
}

/**
 * `Uuid::parse_str` and its error texts (uuid 1.26, parser.rs and error.rs).
 */
final class Json_uuid {

    private static function parse(string $s): ?string {
        $len = strlen($s);
        if ($len === 32) {
            return ctype_xdigit($s) ? strtolower($s) : null;
        }
        $inner = match (true) {
            $len === 36 => $s,
            $len === 38 && $s[0] === '{' && $s[37] === '}' => substr($s, 1, 36),
            $len === 45 && str_starts_with($s, 'urn:uuid:') => substr($s, 9),
            default => null,
        };
        if ($inner === null || $inner[8] !== '-' || $inner[13] !== '-' || $inner[18] !== '-' || $inner[23] !== '-') {
            return null;
        }
        $hex = str_replace('-', '', $inner);
        if (strlen($hex) !== 32 || !ctype_xdigit($hex)) {
            return null;
        }
        return strtolower($hex);
    }

    public static function canonical(string $s): string {
        $hex = self::parse($s) ?? throw new InvalidArgumentException('not a UUID');
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function error(string $s): ?string {
        if (self::parse($s) !== null) {
            return null;
        }
        // try_parse hands InvalidUuid the inner slice when the length matched
        // a hyphenated shape, the whole input otherwise.
        $len = strlen($s);
        $requested = 'any';
        $input = $s;
        if ($len === 36) {
            $requested = 'hyphenated';
        } elseif ($len === 38 && $s[0] === '{' && $s[37] === '}') {
            $requested = 'hyphenated';
            $input = substr($s, 1, 36);
        } elseif ($len === 45 && str_starts_with($s, 'urn:uuid:')) {
            $requested = 'hyphenated';
            $input = substr($s, 9);
        }
        return self::into_err($input, $requested);
    }

    private static function into_err(string $input, string $format): string {
        $len = strlen($input);
        if ($len === 0 || $len > 45) {
            return "invalid length: found {$len}";
        }
        if (preg_match('//u', $input) !== 1) {
            return 'non-UTF8 input';
        }

        $start = 0;
        $end = $len;
        if ($format === 'any' && $len >= 2 && $input[0] === '{' && $input[$len - 1] === '}') {
            $start = 1;
            $end = $len - 1;
            $format = 'braced';
        } elseif ($format === 'any' && str_starts_with($input, 'urn:uuid:')) {
            $start = 9;
            $format = 'urn';
        }

        $hyphen_count = 0;
        $group_bounds = [0, 0, 0, 0];
        $offset = 0;
        foreach (mb_str_split(substr($input, $start, $end - $start), 1, 'UTF-8') as $character) {
            $index = $offset;
            $offset += strlen($character);
            if (strlen($character) === 1 && ctype_xdigit($character)) {
                continue;
            }
            if ($character === '-') {
                if ($format === 'any') {
                    $format = 'hyphenated';
                }
                if ($hyphen_count < 4) {
                    $group_bounds[$hyphen_count] = $index;
                }
                $hyphen_count++;
                continue;
            }
            return 'invalid character: found `' . $character . '` at ' . ($index + $start);
        }

        if ($format === 'any') {
            return "invalid length: found {$len}";
        }
        if ($hyphen_count !== 4) {
            return 'invalid group count: expected 5, found ' . ($hyphen_count + 1);
        }
        $block_starts = [0, 9, 14, 19, 24];
        $expected = [8, 4, 4, 4, 12];
        for ($i = 0; $i < 4; $i++) {
            if ($group_bounds[$i] !== $block_starts[$i + 1] - 1) {
                return "invalid group length in group {$i}: expected {$expected[$i]}, found " . ($group_bounds[$i] - $block_starts[$i]);
            }
        }
        return 'invalid group length in group 4: expected 12, found ' . ($len - $block_starts[4]);
    }
}

/**
 * chrono 0.4's `DateTime<Utc>: FromStr` (`parse_rfc3339_relaxed`), with its
 * ParseError texts.
 */
final class Json_chrono {

    private const OUT_OF_RANGE = 'input is out of range';
    private const IMPOSSIBLE = 'no possible date and time matching input';
    private const INVALID = 'input contains invalid characters';
    private const TOO_SHORT = 'premature end of input';
    private const TOO_LONG = 'trailing input';

    private const WHITESPACE = '\x{9}-\x{D}\x{20}\x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    public static function parse_utc(string $text): DateTimeImmutable {
        try {
            return self::parse($text);
        } catch (UnexpectedValueException $e) {
            throw Json_value_deserializer::custom($e->getMessage());
        }
    }

    private static function fail(string $kind): never {
        throw new UnexpectedValueException($kind);
    }

    private static function trim_start(string $s): string {
        return preg_replace('/\A[' . self::WHITESPACE . ']+/u', '', $s);
    }

    /** scan::number */
    private static function number(string &$s, int $min, int $max): int {
        $len = strlen($s);
        if ($len < $min) {
            self::fail(self::TOO_SHORT);
        }
        $n = 0;
        $limit = min($max, $len);
        for ($i = 0; $i < $limit; $i++) {
            $c = ord($s[$i]);
            if ($c < 0x30 || $c > 0x39) {
                if ($i < $min) {
                    self::fail(self::INVALID);
                }
                $s = substr($s, $i);
                return $n;
            }
            $d = $c - 0x30;
            if ($n > intdiv(PHP_INT_MAX - $d, 10)) {
                self::fail(self::OUT_OF_RANGE);
            }
            $n = $n * 10 + $d;
        }
        $s = substr($s, $limit);
        return $n;
    }

    private static function literal(string &$s, string $prefix): void {
        if (strlen($s) < strlen($prefix)) {
            self::fail(self::TOO_SHORT);
        }
        if (!str_starts_with($s, $prefix)) {
            self::fail(self::INVALID);
        }
        $s = substr($s, strlen($prefix));
    }

    private static function ranged(int $value, int $min, int $max): int {
        if ($value < $min || $value > $max) {
            self::fail(self::OUT_OF_RANGE);
        }
        return $value;
    }

    private static function parse(string $s): DateTimeImmutable {
        // DATE_ITEMS
        $s = self::trim_start($s);
        if (str_starts_with($s, '-')) {
            $s = substr($s, 1);
            $year = -self::number($s, 1, PHP_INT_MAX);
        } elseif (str_starts_with($s, '+')) {
            $s = substr($s, 1);
            $year = self::number($s, 1, PHP_INT_MAX);
        } else {
            $year = self::number($s, 1, 4);
        }
        $year = self::ranged($year, -2147483648, 2147483647);
        $s = self::trim_start($s);
        self::literal($s, '-');
        $s = self::trim_start($s);
        $month = self::ranged(self::number($s, 1, 2), 1, 12);
        $s = self::trim_start($s);
        self::literal($s, '-');
        $s = self::trim_start($s);
        $day = self::ranged(self::number($s, 1, 2), 1, 31);

        if ($s === '') {
            self::fail(self::TOO_SHORT);
        }
        if ($s[0] !== 't' && $s[0] !== 'T' && $s[0] !== ' ') {
            self::fail(self::INVALID);
        }
        $s = substr($s, 1);

        // TIME_ITEMS
        $s = self::trim_start($s);
        $hour = self::ranged(self::number($s, 1, 2), 0, 23);
        $s = self::trim_start($s);
        self::literal($s, ':');
        $s = self::trim_start($s);
        $minute = self::ranged(self::number($s, 1, 2), 0, 59);
        $s = self::trim_start($s);
        self::literal($s, ':');
        $s = self::trim_start($s);
        $second = self::ranged(self::number($s, 1, 2), 0, 60);
        $nano = 0;
        if (str_starts_with($s, '.')) {
            $s = substr($s, 1);
            $before = strlen($s);
            $v = self::number($s, 1, 9);
            $consumed = $before - strlen($s);
            $nano = $v * [0, 100_000_000, 10_000_000, 1_000_000, 100_000, 10_000, 1_000, 100, 10, 1][$consumed];
            $s = ltrim($s, '0123456789');
        }
        $s = self::trim_start($s);

        if (strlen($s) >= 3 && strcasecmp(substr($s, 0, 3), 'UTC') === 0) {
            $s = substr($s, 3);
            $offset = 0;
        } else {
            $offset = self::timezone_offset($s);
        }

        if (self::trim_start($s) !== '') {
            self::fail(self::TOO_LONG);
        }

        // Parsed::to_datetime
        if ($year < -262143 || $year > 262142 || $day > self::days_in_month($year, $month)) {
            self::fail(self::OUT_OF_RANGE);
        }
        if ($second === 60) {
            $second = 59;
            $nano += 1_000_000_000;
        }
        if ($offset <= -86400 || $offset >= 86400) {
            self::fail(self::OUT_OF_RANGE);
        }

        // To UTC, then to microseconds the way sqlx binds a DateTime<Utc>:
        // num_microseconds since 2000-01-01, truncated toward zero.
        $base = (new DateTimeImmutable('@0'))
            ->setDate($year, $month, $day)
            ->setTime($hour, $minute, $second);
        $since_2000 = $base->getTimestamp() - $offset - 946684800;
        $micros = intdiv($nano, 1000);
        if ($since_2000 < 0 && $nano % 1000 !== 0 && $since_2000 * 1_000_000_000 + $nano < 0) {
            $micros++;
        }
        $seconds = $since_2000 + 946684800 + intdiv($micros, 1_000_000);
        $micro = $micros % 1_000_000;
        $utc = (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone('UTC'));
        $utc_year = (int) $utc->format('Y');
        if ($utc_year < -262143 || $utc_year > 262142) {
            self::fail(self::IMPOSSIBLE);
        }
        return $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'), $micro);
    }

    private static function days_in_month(int $year, int $month): int {
        if ($month === 2) {
            $leap = ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;
            return $leap ? 29 : 28;
        }
        return in_array($month, [4, 6, 9, 11], true) ? 30 : 31;
    }

    /** scan::timezone_offset(s, colon_or_space, allow_zulu, !allow_missing_minutes, allow_tz_minus_sign) */
    private static function timezone_offset(string &$s): int {
        if ($s !== '' && ($s[0] === 'Z' || $s[0] === 'z')) {
            $s = substr($s, 1);
            return 0;
        }
        if ($s === '') {
            self::fail(self::TOO_SHORT);
        }
        if ($s[0] === '+') {
            $negative = false;
            $s = substr($s, 1);
        } elseif ($s[0] === '-') {
            $negative = true;
            $s = substr($s, 1);
        } elseif (str_starts_with($s, "\u{2212}")) {
            $negative = true;
            $s = substr($s, 3);
        } else {
            self::fail(self::INVALID);
        }

        if (strlen($s) < 2) {
            self::fail(self::TOO_SHORT);
        }
        if (!ctype_digit(substr($s, 0, 2))) {
            self::fail(self::INVALID);
        }
        $hours = (int) substr($s, 0, 2);
        $s = substr($s, 2);

        $s = preg_replace('/\A[:' . self::WHITESPACE . ']+/u', '', $s);

        if (strlen($s) < 2) {
            self::fail(self::TOO_SHORT);
        }
        $m1 = $s[0];
        $m2 = $s[1];
        if ($m1 >= '0' && $m1 <= '5' && ctype_digit($m2)) {
            $minutes = (int) substr($s, 0, 2);
        } elseif ($m1 >= '6' && $m1 <= '9' && ctype_digit($m2)) {
            self::fail(self::OUT_OF_RANGE);
        } else {
            self::fail(self::INVALID);
        }
        $s = substr($s, 2);

        $seconds = $hours * 3600 + $minutes * 60;
        return $negative ? -$seconds : $seconds;
    }
}
