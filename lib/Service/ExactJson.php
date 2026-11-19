<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

/**
 * JSON decoding that keeps every number in its exact decimal form.
 *
 * The equivalent of the CLI's json.loads(..., parse_float=Decimal): a
 * string-aware scanner wraps every bare JSON number in double quotes before
 * json_decode(), so API values never pass through a PHP float and keep the
 * exact decimal form they had in the response body.
 *
 * After decoding, every JSON number is a string: integers ("3"), fractions
 * ("2.5") and scientific notation ("1.5E+3") alike.
 */
final class ExactJson {
    /**
     * Decode a JSON document, with all numbers as exact decimal strings.
     *
     * @return mixed decoded structure (numbers as strings)
     * @throws \RuntimeException when the document is not valid JSON
     */
    public static function decode(string $json): mixed {
        $quoted = self::quoteNumbers($json);
        $value = json_decode($quoted, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('invalid JSON: ' . json_last_error_msg());
        }
        return $value;
    }

    /**
     * Quote every bare JSON number, leaving strings, booleans, null and
     * structure untouched.
     */
    public static function quoteNumbers(string $json): string {
        $out = '';
        $len = strlen($json);
        $inString = false;
        $prevSig = ''; // last significant (non-whitespace) character outside strings
        for ($i = 0; $i < $len; $i++) {
            $c = $json[$i];

            if ($inString) {
                $out .= $c;
                if ($c === '\\') { // keep escaped char with the quote
                    $i++;
                    if ($i < $len) {
                        $out .= $json[$i];
                    }
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($c === '"') {
                $inString = true;
                $out .= $c;
                continue;
            }

            // A number starts with '-' or a digit in a value position
            $isNumberStart = ($c === '-' || ($c >= '0' && $c <= '9'))
                && ($prevSig === '' || $prevSig === ':' || $prevSig === '[' || $prevSig === ',' || $prevSig === '{');
            if ($isNumberStart) {
                $j = $i;
                if ($json[$j] === '-') {
                    $j++;
                }
                while ($j < $len && $json[$j] >= '0' && $json[$j] <= '9') {
                    $j++;
                }
                if ($j < $len && $json[$j] === '.') {
                    $j++;
                    while ($j < $len && $json[$j] >= '0' && $json[$j] <= '9') {
                        $j++;
                    }
                }
                if ($j < $len && ($json[$j] === 'e' || $json[$j] === 'E')) {
                    $k = $j + 1;
                    if ($k < $len && ($json[$k] === '+' || $json[$k] === '-')) {
                        $k++;
                    }
                    if ($k < $len && $json[$k] >= '0' && $json[$k] <= '9') {
                        while ($k < $len && $json[$k] >= '0' && $json[$k] <= '9') {
                            $k++;
                        }
                        $j = $k;
                    }
                }
                $out .= '"' . substr($json, $i, $j - $i) . '"';
                $i = $j - 1;
                continue;
            }

            if (!ctype_space($c)) {
                $prevSig = $c;
            }
            $out .= $c;
        }
        return $out;
    }
}
