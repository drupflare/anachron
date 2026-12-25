/**
 * Writes a base field display option that hides a field the way Drupal 11 reads it.
 *
 * This is the delivery-time form of the PHP `LegacyDisplayRewriter`. Drupal 8 alpha code hid a base
 * field with `setDisplayOptions('form', ['type' => 'hidden'])`; Drupal 11 reads `'region' => 'hidden'`
 * instead. Only an options array with no nested array or call is read. The whitespace classes are
 * the ASCII ones PCRE uses, not JavaScript's `\s`, which would also match a non-breaking space.
 * `tests/ts/legacy-display.test.ts` holds this port to the PHP class byte for byte.
 *
 * @module
 */

const CALL =
	/(->setDisplayOptions\([ \t\n\r\f\v]*['"](?:form|view)['"][ \t\n\r\f\v]*,[ \t\n\r\f\v]*(?:array\(|\[))([^()[\]]*)/g;
const TYPE = /(['"])type\1([ \t\n\r\f\v]*=>[ \t\n\r\f\v]*)(['"])hidden\3/g;

/** replaces the hidden type in each matching options array of a PHP source */
export function rewriteDisplayOptions(source: string): string {
	if (!source.includes('setDisplayOptions')) return source;
	return source.replace(
		CALL,
		(_match, head: string, options: string) =>
			head + options.replace(TYPE, '$1region$1$2$3hidden$3')
	);
}
