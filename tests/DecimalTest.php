<?php

declare(strict_types=1);

/**
 * Tests for Decimal (exact bcmath arithmetic, port of the CLI's
 * decimal.Decimal handling).
 */

use OCA\GrocyCompanion\Service\Decimal;

function test_decimal(): void {
    echo "Decimal\n";

    // parseQuantity — plain and comma forms
    t_eq('460', Decimal::parseQuantity('460'), 'parse "460"');
    t_eq('460', Decimal::parseQuantity(460), 'parse int 460');
    t_eq('460.00', Decimal::parseQuantity('460,00'), 'parse decimal comma "460,00"');
    t_eq('1234.56', Decimal::parseQuantity('1.234,56'), 'parse thousands dot "1.234,56"');
    t_eq('1234.56', Decimal::parseQuantity('1,234.56'), 'parse thousands comma "1,234.56"');
    t_eq('2.94', Decimal::parseQuantity('2.94'), 'parse "2.94"');
    t_eq('2.94', Decimal::parseQuantity(2.94), 'parse float 2.94');
    t_eq('0.12', Decimal::parseQuantity('.12'), 'parse ".12"');
    t_eq('3', Decimal::parseQuantity('3.'), 'parse "3."');
    t_assert(Decimal::parseQuantity(null) === null, 'parse null -> null');
    t_assert(Decimal::parseQuantity(true) === null, 'parse bool -> null');
    t_assert(Decimal::parseQuantity('') === null, 'parse "" -> null');
    t_assert(Decimal::parseQuantity('   ') === null, 'parse blank -> null');
    t_assert(Decimal::parseQuantity('abc') === null, 'parse "abc" -> null');
    t_assert(Decimal::parseQuantity('460 g') === null, 'parse "460 g" -> null');

    // mul — exact
    t_eq('1029', Decimal::mul('2.94', '350'), '2.94 x 350 is exactly 1029');
    t_eq('0.3', Decimal::mul('0.1', '3'), '0.1 x 3 is exactly 0.3 (no float artefact)');
    t_eq('1234567.89', Decimal::mul('1.23456789', '1000000'), 'long mantissa stays exact');

    // roundHalfUp — half-up, away from zero, keeps the scale
    t_eq('460.0000', Decimal::roundHalfUp('460', 4), 'round 460 to 4 dp');
    t_eq('1029.00', Decimal::roundHalfUp('1029', 2), 'round 1029 to 2 dp');
    t_eq('1.34', Decimal::roundHalfUp('1.335', 2), 'half up: 1.335 -> 1.34');
    t_eq('1.33', Decimal::roundHalfUp('1.334', 2), 'down: 1.334 -> 1.33');
    t_eq('2', Decimal::roundHalfUp('1.5', 0), 'half up: 1.5 -> 2');
    t_eq('2', Decimal::roundHalfUp('2.4', 0), 'down: 2.4 -> 2');
    t_eq('3', Decimal::roundHalfUp('2.5', 0), 'half up: 2.5 -> 3');
    t_eq('-3', Decimal::roundHalfUp('-2.5', 0), 'half up away from zero: -2.5 -> -3');
    t_eq('-2', Decimal::roundHalfUp('-2.4', 0), 'down toward zero: -2.4 -> -2');
    t_eq('0.0001', Decimal::roundHalfUp('0.00005', 4), 'half up at 4 dp');
    t_eq('0.0000', Decimal::roundHalfUp('0.00004', 4), 'round to zero at 4 dp');

    // displayQuantity — "as entered in the table"
    t_eq('460', Decimal::displayQuantity(460), 'display int');
    t_eq('460', Decimal::displayQuantity(460.0), 'display float 460.0');
    t_eq('2.94', Decimal::displayQuantity(2.94), 'display float 2.94');
    t_eq('460,00', Decimal::displayQuantity('460,00'), 'display string kept as entered');
    t_eq('460.00', Decimal::displayQuantity('460.00'), 'display string not re-parsed');
    t_eq('', Decimal::displayQuantity(null), 'display null');

    // toJsonLiteral — the exact decimal literal for the JSON payload
    t_eq('460.0', Decimal::toJsonLiteral('460.0000'), 'literal 460.0000 -> 460.0');
    t_eq('1029.0', Decimal::toJsonLiteral('1029.00'), 'literal 1029.00 -> 1029.0');
    t_eq('1.33', Decimal::toJsonLiteral('1.3300'), 'literal 1.3300 -> 1.33');
    t_eq('1029.0', Decimal::toJsonLiteral('1029'), 'literal 1029 -> 1029.0');

    // toDecimalString — API numbers (int, float, string, exponent)
    t_eq('2', Decimal::toDecimalString(2), 'toDecimalString int');
    t_eq('2.5', Decimal::toDecimalString('2.5'), 'toDecimalString string');
    t_eq('2.5', Decimal::toDecimalString(2.5), 'toDecimalString float');
    t_eq('1500', Decimal::toDecimalString('1.5E+3'), 'toDecimalString exponent');
    t_throws(
        static fn () => Decimal::toDecimalString(true),
        \InvalidArgumentException::class,
        'not a number',
        'toDecimalString bool throws',
    );
    t_throws(
        static fn () => Decimal::toDecimalString('abc'),
        \InvalidArgumentException::class,
        'not a number',
        'toDecimalString "abc" throws',
    );

    // normalize
    t_eq('460.500', Decimal::normalize('00460.500'), 'normalize leading zeros (trailing kept)');
    t_eq('3', Decimal::normalize('3.'), 'normalize dangling dot');
    t_eq('0.12', Decimal::normalize('.12'), 'normalize leading dot');
    t_eq('0', Decimal::normalize('-0'), 'normalize -0');
    t_eq('3', Decimal::normalize('+3'), 'normalize +3');
}
