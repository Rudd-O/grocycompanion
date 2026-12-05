/**
 * Unit name forms. The payloads carry a `units` map (singular →
 * plural, built from Grocy's quantity units); every "amount + unit"
 * display picks the form for the displayed amount — exactly "1" is
 * singular, everything else ("0", "2", "1.5", …) is plural. Unknown
 * units fall back to the singular.
 */
export function unitForm(amount, unit, units = {}) {
	if (unit === '') {
		return ''
	}
	return amount === '1' ? unit : (units[unit] ?? unit)
}
