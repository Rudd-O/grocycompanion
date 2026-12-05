<?php

declare(strict_types=1);

namespace OCA\GrocyCompanion\Service;

/**
 * Unit name forms. Grocy's quantity units carry a singular name and a
 * plural name; every "amount + unit" display picks the form for the
 * displayed amount (exactly "1" is singular, everything else — "0",
 * "2", "1.5" — is plural). The app's payloads carry a `units` map
 * (singular → plural) for the unit names they display, built by this
 * helper.
 */
final class Units {
	/**
	 * The singular → plural form of each given unit name (deduplicated,
	 * order preserved). A name without a plural form — or not in the
	 * unit list at all — maps to itself; empty names are skipped.
	 *
	 * @param array<int, array<string, mixed>> $quantityUnits /api/objects/quantity_units
	 * @param array<int, string> $names
	 * @return array<string, string>
	 */
	public static function forms(array $quantityUnits, array $names): array {
		$plural = [];
		foreach ($quantityUnits as $row) {
			$name = trim((string)($row['name'] ?? ''));
			if ($name !== '') {
				$plural[$name] = trim((string)($row['name_plural'] ?? '')) !== ''
					? trim((string)($row['name_plural'] ?? ''))
					: $name;
			}
		}

		$forms = [];
		foreach ($names as $name) {
			$name = trim((string)$name);
			if ($name !== '' && !isset($forms[$name])) {
				$forms[$name] = $plural[$name] ?? $name;
			}
		}
		return $forms;
	}
}
