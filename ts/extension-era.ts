/**
 * Says which Drupal each file of a tree was written for, so Drupal 7 and Drupal 10 extensions can
 * be rewritten in one call. `src/Drupal/Extension/ExtensionEra.php` is the reference.
 *
 * @module
 */

const INFO = /\.info(\.yml)?$/;
const REQUIREMENT = /^core_version_requirement[ \t]*:[ \t]*([^\n]+)/m;
const ELEVEN_OR_LATER = /^\s*(\^|>=)\s*(\d+)(\.(\d+|x))*\s*$/;

export type ExtensionEra = {
	/** true under a Drupal 7 extension, false under a later one, undefined outside every extension */
	of(path: string): boolean | undefined;
	/** `of()`, with a file outside every extension counting as Drupal 7 only if all of them are */
	drupal7(path: string): boolean;
	/** true under an extension that admits Drupal 11 or later only and is not Drupal 7; left as written */
	passthrough(path: string): boolean;
};

/**
 * The nearest directory holding an info file decides. A `.info` means Drupal 7, also beside the
 * `.info.yml` generated from it. `files` maps each path to its contents, which only the `.info.yml`
 * files need.
 */
export function extensionEra(files: ReadonlyMap<string, string>): ExtensionEra {
	const dirs = new Map<string, boolean>();
	const laterOnly = new Set<string>();
	for (const [path, body] of files) {
		if (!INFO.test(path)) continue;
		const dir = dirOf(path);
		dirs.set(dir, dirs.get(dir) === true || path.endsWith('.info'));
		if (path.endsWith('.info.yml') && admitsOnlyEleven(body)) laterOnly.add(dir);
	}
	const allSeven = dirs.size > 0 && [...dirs.values()].every(Boolean);
	const nearest = (path: string): string | undefined => {
		let dir = dirOf(path);
		while (!dirs.has(dir) && dir !== '')
			dir = dir.slice(0, dir.lastIndexOf('/', dir.length - 2) + 1);
		return dirs.has(dir) ? dir : undefined;
	};
	const of = (path: string): boolean | undefined => {
		const dir = nearest(path);
		return dir === undefined ? undefined : dirs.get(dir);
	};
	return {
		of,
		drupal7: (path) => of(path) ?? allSeven,
		passthrough: (path) => {
			const dir = nearest(path);
			return dir !== undefined && laterOnly.has(dir) && dirs.get(dir) === false;
		}
	};
}

/** the directory of a path, with its trailing slash; empty for the root */
function dirOf(path: string): string {
	return path.slice(0, path.lastIndexOf('/') + 1);
}

/**
 * Whether a `core_version_requirement` admits Drupal 11 or later and nothing older. Only `^N`, `>=N`
 * and exact-major forms joined by `||` count; any other form is not admitted, so the extension is
 * rewritten as before.
 */
function admitsOnlyEleven(info: string): boolean {
	const found = REQUIREMENT.exec(info);
	if (found === null) return false;
	const value = (found[1] ?? '').trim();
	const quoted = /^(['"])(.*?)\1/.exec(value);
	const range = quoted !== null ? (quoted[2] ?? '') : value.replace(/\s+#[^\n]*$/, '').trim();
	return range.split('||').every((alternative) => {
		const version = ELEVEN_OR_LATER.exec(alternative);
		return version !== null && Number(version[2]) >= 11;
	});
}
