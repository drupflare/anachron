/**
 * Decides whether a file belongs to a package written for Joomla 3.
 *
 * This is the TypeScript port of the PHP `Joomla3Manifest`. A package is written for Joomla 3 when
 * its manifest version is below 4, or, with no version, when it has no `namespace` element and is
 * not a package.
 * `tests/ts/joomla-version.test.ts` holds this port to the PHP class.
 *
 * @module
 */

/** checks whether an XML document is an extension manifest */
export function isManifest(xml: string): boolean {
	return /^\s*(?:(?:<\?[\s\S]*?\?>|<!DOCTYPE[^>]*>)\s*)*<extension\b/i.test(withoutComments(xml));
}

/** checks whether a manifest is written for Joomla 3 */
export function isJoomla3(xml: string): boolean {
	const text = withoutComments(xml);
	const root = /<extension\b([^>]*)>/.exec(text);
	const version = /\bversion\s*=\s*"([^"]*)"/.exec(root?.[1] ?? '');
	const major = /^(\d+)/.exec(version?.[1] ?? '')?.[1];
	if (major !== undefined) return Number(major) < 4;
	return !/<namespace\b/.test(text) && !/\btype\s*=\s*"package"/.test(root?.[1] ?? '');
}

/**
 * checks whether PHP source names a class Joomla 3 does not have, so its package runs on Joomla 4
 * or later too, whatever the manifest version says
 */
export function namesJoomla4(code: string): boolean {
	return /(?<!\w)(?<!\w\\)Joomla\\Database\\[A-Z]/.test(code);
}

/**
 * decides whether the package a file belongs to is written for Joomla 3, from the nearest manifest
 * above it; `''` keys the tree root
 */
export function governs(manifests: Record<string, boolean>, relative: string): boolean {
	let dir = dirname(relative);
	for (;;) {
		const key = dir === '.' ? '' : dir;
		if (Object.prototype.hasOwnProperty.call(manifests, key)) return manifests[key] as boolean;
		if (key === '') return false;
		dir = dirname(dir);
	}
}

/** removes XML comments, so a commented-out element does not count */
function withoutComments(xml: string): string {
	return xml.replace(/<!--[\s\S]*?-->/g, '');
}

/** the directory part of a relative path, `.` for a file at the root */
function dirname(relative: string): string {
	const slash = relative.lastIndexOf('/');
	return slash < 0 ? '.' : relative.slice(0, slash);
}
