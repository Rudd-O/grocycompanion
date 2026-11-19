<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

/**
 * Exact decimal arithmetic on bcmath — never floats.
 *
 * Mirrors the CLI's decimal.Decimal handling:
 *  - quantities keep their exact decimal form from the moment they are read,
 *  - quantity * conversion-factor multiplication is exact,
 *  - rounding is half-up (away from zero), matching Python's ROUND_HALF_UP
 *    (bcmath's bcadd truncates, so half-up is "add half an ulp, then
 *    truncate").
 */
final class Decimal {
    /** Scale used for intermediate multiplications (far more than any factor needs). */
    private const MUL_SCALE = 50;

    /**
     * Parse a table cell value into an exact decimal string, or null when it
     * is not a number.
     *
     * Handles "460,00" (decimal comma), "1.234,56" (thousands dot) and
     * "1,234.56" (thousands comma), exactly like the CLI's parse_quantity.
     *
     * @param mixed $value
     */
    public static function parseQuantity(mixed $value): ?string {
        if ($value === null || is_bool($value)) {
            return null;
        }
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            // Shortest round-trip form, like Python's str(float)
            return self::normalize(self::floatToDecimalString($value));
        }
        $s = trim((string)$value);
        if ($s === '') {
            return null;
        }
        if (str_contains($s, '.') && str_contains($s, ',')) {
            if (strrpos($s, ',') > strrpos($s, '.')) {
                $s = str_replace(['.', ','], ['', '.'], $s); // 1.234,56
            } else {
                $s = str_replace(',', '', $s); // 1,234.56
            }
        } elseif (str_contains($s, ',')) {
            $s = str_replace(',', '.', $s); // decimal comma: 460,00
        }
        if (!preg_match('/^[+-]?(\d+\.?\d*|\.\d+)$/', $s)) {
            return null;
        }
        return self::normalize($s);
    }

    /**
     * Exact multiplication of two decimal strings. Meaningless trailing
     * zeros in the fraction are stripped ("1029.000...0" -> "1029").
     */
    public static function mul(string $a, string $b): string {
        $product = self::normalize(bcmul($a, $b, self::MUL_SCALE));
        if (str_contains($product, '.')) {
            $product = rtrim($product, '0');
            $product = rtrim($product, '.');
        }
        return $product;
    }

    /**
     * Round to $decimals places, half-up (away from zero) — the equivalent of
     * Python's Decimal.quantize(Decimal(10) ** -d, rounding=ROUND_HALF_UP).
     * The result carries exactly $decimals fractional digits (460 -> "460.0000").
     */
    public static function roundHalfUp(string $value, int $decimals): string {
        $decimals = max(0, $decimals);
        $negative = str_starts_with($value, '-');
        $abs = ltrim($value, '-+');
        $half = $decimals > 0 ? '0.' . str_repeat('0', $decimals) . '5' : '0.5';
        // bcadd truncates toward zero at the given scale; on a non-negative
        // value that is floor(), hence floor(abs + 0.5 * 10^-d) == half-up.
        $rounded = bcadd($abs, $half, $decimals);
        if (bccomp($rounded, '0', $decimals) === 0) {
            return $decimals > 0 ? '0.' . str_repeat('0', $decimals) : '0'; // never "-0.0000"
        }
        return $negative ? '-' . $rounded : $rounded;
    }

    /**
     * Human-readable form of a quantity for the stock note — "as entered in
     * the table" (the CLI's display_quantity). Trailing zeros are only
     * stripped for numeric types, not for strings, matching the CLI.
     *
     * @param mixed $value
     */
    public static function displayQuantity(mixed $value): string {
        if ($value === null || is_bool($value)) {
            return '';
        }
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            return self::floatToGeneral($value);
        }
        return trim((string)$value);
    }

    /**
     * The exact decimal literal a quantized amount serializes as in the JSON
     * payload: trailing zeros are dropped, integer values keep a ".0"
     * (460.0000 -> "460.0", 1.3300 -> "1.33", 1029.00 -> "1029.0").
     */
    public static function toJsonLiteral(string $amount): string {
        [$int, $frac] = array_pad(explode('.', $amount, 2), 2, null);
        $frac = rtrim((string)$frac, '0');
        return $frac === '' ? $int . '.0' : $int . '.' . $frac;
    }

    /**
     * Compare two decimal strings; the scale is large enough for any value
     * this app produces.
     */
    public static function compare(string $a, string $b): int {
        return bccomp($a, $b, 30);
    }

    /**
     * Convert an API number (int, float or numeric string) to an exact
     * decimal string. Throws \InvalidArgumentException for non-numbers,
     * like the CLI's _to_decimal throws ValueError.
     *
     * @param mixed $value
     */
    public static function toDecimalString(mixed $value): string {
        if (is_int($value)) {
            return (string)$value;
        }
        if (is_float($value)) {
            return self::normalize(self::floatToDecimalString($value));
        }
        if (is_bool($value)) {
            throw new \InvalidArgumentException('not a number: ' . var_export($value, true));
        }
        $s = trim((string)$value);
        if (!preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $s)) {
            throw new \InvalidArgumentException('not a number: ' . var_export($value, true));
        }
        if (str_contains($s, 'e') || str_contains($s, 'E')) {
            $s = self::expandExponent($s);
        }
        return self::normalize($s);
    }

    /**
     * Canonical form: no leading zeros, no leading +, no "-0", no dangling
     * dot ("3." -> "3"). Trailing zeros in the fraction are kept on purpose
     * ("460.00" stays "460.00" — the value as entered).
     */
    public static function normalize(string $s): string {
        $negative = str_starts_with($s, '-');
        $s = ltrim($s, '-+');
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, null);
        $int = ltrim($int, '0');
        if ($int === '') {
            $int = '0';
        }
        if ($frac === null || $frac === '') {
            return $negative && $int !== '0' ? '-' . $int : $int;
        }
        if ($negative && ($int !== '0' || $frac !== '')) {
            return '-' . $int . '.' . $frac;
        }
        return $int . '.' . $frac;
    }

    /**
     * Shortest round-trip decimal form of a float, like Python's str(float).
     */
    private static function floatToDecimalString(float $value): string {
        if (is_nan($value) || is_infinite($value)) {
            throw new \InvalidArgumentException('not a number');
        }
        $s = (string)$value; // PHP 8: shortest round-trip representation
        if (str_contains($s, 'e') || str_contains($s, 'E')) {
            $s = self::expandExponent($s);
        }
        return $s;
    }

    /**
     * "%g"-style display of a float, like Python's f"{value:g}".
     */
    private static function floatToGeneral(float $value): string {
        $s = sprintf('%g', $value);
        if (str_contains($s, 'e') || str_contains($s, 'E')) {
            return self::expandExponent($s);
        }
        return $s;
    }

    /**
     * Expand "1.5E+3" / "-2.5e-7" into plain decimal notation.
     */
    private static function expandExponent(string $s): string {
        if (!preg_match('/^([+-]?)(\d*)(?:\.(\d*))?([eE])([+-]?)(\d+)$/', $s, $m)) {
            return $s;
        }
        $sign = $m[1];
        $int = $m[2] === '' ? '0' : $m[2];
        $frac = $m[3] ?? '';
        $digits = $int . $frac;
        $point = strlen($int) + (($m[5] === '-') ? -(int)$m[6] : (int)$m[6]);
        if ($point <= 0) {
            $out = '0.' . str_repeat('0', -$point) . ltrim($digits, '0');
        } elseif ($point >= strlen($digits)) {
            $out = $digits . str_repeat('0', $point - strlen($digits));
        } else {
            $out = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        $out = self::normalize($out);
        return $sign === '-' ? ('-' . $out) : $out;
    }
}
