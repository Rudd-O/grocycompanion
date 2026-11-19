<?php

declare(strict_types=1);

/**
 * Tests for ExactJson (numbers keep their exact decimal form, the
 * equivalent of the CLI's json.loads(parse_float=Decimal)).
 */

use OCA\GrocyCompanion\Service\ExactJson;

function test_exact_json(): void {
    echo "ExactJson\n";

    $data = ExactJson::decode('{"a": 1, "b": 2.5, "c": -3, "d": 1.5E+3, "e": [0, 42], "f": "42", "g": true, "h": null}');
    t_eq('1', $data['a'], 'int stays an exact string');
    t_eq('2.5', $data['b'], 'fraction stays exact');
    t_eq('-3', $data['c'], 'negative int stays exact');
    t_eq('1.5E+3', $data['d'], 'exponent notation untouched');
    t_eq(['0', '42'], $data['e'], 'numbers inside arrays');
    t_eq('42', $data['f'], 'string numbers untouched');
    t_eq(true, $data['g'], 'booleans untouched');
    t_eq(null, $data['h'], 'null untouched');

    // the classic float trap: 0.1 is not exact in IEEE-754 — it must survive
    // the decode as the string "0.1"
    $trap = ExactJson::decode('{"x": 0.1, "y": 0.2}');
    t_eq('0.1', $trap['x'], '0.1 survives (no float artefact)');
    t_eq('0.2', $trap['y'], '0.2 survives (no float artefact)');

    // a number-looking string must not be quoted twice
    $nested = ExactJson::decode('[{"id": 7, "factor": 0.25, "label": "0.25 kg"}]');
    t_eq('7', $nested[0]['id'], 'nested int');
    t_eq('0.25', $nested[0]['factor'], 'nested fraction');
    t_eq('0.25 kg', $nested[0]['label'], 'string inside untouched');

    // escaped quote with digits inside strings (valid JSON: value is x"123)
    $escaped = ExactJson::decode('{"a": "x\\"123", "b": 5}');
    t_eq('x"123', $escaped['a'], 'escaped quote with digits');
    t_eq('5', $escaped['b'], 'number after an escaped-quote string');

    // very large integers: exact, not 1.23457E+18
    $big = ExactJson::decode('{"n": 1234567890123456789}');
    t_eq('1234567890123456789', $big['n'], 'big int stays exact');

    // Grocy-shape documents
    $grocy = ExactJson::decode('{"id": 3, "name": "Frigo", "active": 1, "no_own_stock": 0, "default_stock_label_type": 1, "qu_id_stock": 2}');
    t_eq('3', $grocy['id'], 'grocy object id');
    t_eq('1', $grocy['active'], 'grocy active flag');
    t_eq('Frigo', $grocy['name'], 'grocy name');

    // invalid JSON raises
    t_throws(
        static fn () => ExactJson::decode('{"a": }'),
        \RuntimeException::class,
        'invalid JSON',
        'invalid JSON raises RuntimeException',
    );

    // quoteNumbers only
    t_eq('{"a": "1"}', ExactJson::quoteNumbers('{"a": 1}'), 'quoteNumbers simple');
    t_eq('["1", "2.5", "-3"]', ExactJson::quoteNumbers('[1, 2.5, -3]'), 'quoteNumbers list');
}
