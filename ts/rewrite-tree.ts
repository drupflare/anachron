/**
 * Rewrites a whole tree of Drupal 7 to 10 extensions the way anachron's two CLIs do, in one call.
 *
 * `rewriteTree()` is the per-file step of `ts/load.ts` run over every file, with the report
 * assembled from what each file did. `tests/ts/rewrite-tree.test.ts` and
 * `tests/ts/collision-ingest.test.ts` hold the output and the report to the two CLIs file by file.
 *
 * @module
 */
import type { CollisionRefused, CollisionRenamed } from './collisions.js';
import type { Collision } from './core-collisions.js';
import {
	buildContext,
	rewriteFile,
	type FileContext,
	type FileOutput,
	type FileRewrite
} from './load.js';

/** a use that stayed as written, with the file it is in */
export type TreeRefused = { file: string; line: number; reason: string };

/** one dependency list entry of a converted extension */
export type TreeConverted = {
	name: string;
	path: string;
	type: string;
	dependencies: string[];
	dropped: string[];
};

/** the `--rename-core-collisions` flag: the collision rows of each Drupal 7 module, by machine name */
export type TreeOptions = {
	renameCoreCollisions?: ReadonlyMap<string, readonly Collision[]>;
};

/** the `.info` stage's answer, in the shape of `convert-info.php`'s JSON */
export type TreeInfo = {
	files: number;
	hookInfoWrapped: string[];
	converted: TreeConverted[];
	movedModules: { from: string; module: string; path: string }[];
	sharedDirectory: { path: string; modules: string[]; alias: string; aliasFrom: string }[];
	coreCollisions: {
		module: string;
		from: string;
		path: string;
		renamed: CollisionRenamed[];
		refused: CollisionRefused[];
	}[];
	coreCollisionCallers: {
		renamed: number;
		refused: CollisionRefused[];
	};
	coreCollisionSkipped: { path: string; modules: string[]; reason: string }[];
};

/** what the two stages did, in the shape of the CLIs' JSON */
export type TreeReport = {
	info: TreeInfo;
	syntax: { files: number; php: number; changed: string[]; refused: TreeRefused[] };
};

/** the rewritten tree and the report */
export type TreeResult = { files: Map<string, string>; report: TreeReport };

/** runs every file through the per-file step and assembles the tree and its report */
export function rewriteTree(
	input: ReadonlyMap<string, string>,
	options: TreeOptions = {}
): TreeResult {
	const context = buildContext(input, options);
	const paths = [...input.keys()].sort();
	const rewrites = new Map<string, FileRewrite>();
	for (const path of paths) {
		rewrites.set(
			path,
			rewriteFile(path, input.get(path) as string, context.files[path] as FileContext)
		);
	}

	const finals = new Map<string, FileOutput>();
	for (const [path, owner] of Object.entries(context.owners)) {
		const out = (rewrites.get(owner) as FileRewrite).outputs.find((o) => o.path === path);
		finals.set(path, out as FileOutput);
	}
	const outputs = [...finals.keys()].sort();

	const coreCollisions: TreeInfo['coreCollisions'] = context.aliasDirs.map((alias) => ({
		module: alias.alias,
		from: alias.legacy,
		path: alias.newDir,
		renamed: [],
		refused: []
	}));
	const byDir = new Map(coreCollisions.map((entry) => [entry.path, entry]));
	const callers: TreeInfo['coreCollisionCallers'] = { renamed: 0, refused: [] };
	const refused: TreeRefused[] = [];
	const changed: string[] = [];
	let php = 0;
	for (const path of outputs) {
		const out = finals.get(path) as FileOutput;
		for (const pass of out.aliasPasses) {
			const entry = byDir.get(pass.dir) as (typeof coreCollisions)[number];
			entry.renamed.push(...pass.renamed);
			entry.refused.push(...pass.refused);
		}
		if (out.callers !== null) {
			callers.renamed += out.callers.renamed.length;
			callers.refused.push(...out.callers.refused);
		}
		if (out.php) php++;
		if (out.changed) changed.push(path);
		refused.push(...out.refused);
	}

	const hookInfoWrapped = paths.filter((path) => rewrites.get(path)?.hookInfoWrapped);
	const converted = paths.flatMap((path) => {
		const entry = rewrites.get(path)?.converted;
		return entry ? [entry] : [];
	});

	return {
		files: new Map(outputs.map((path) => [path, (finals.get(path) as FileOutput).body])),
		report: {
			info: {
				files: paths.length,
				hookInfoWrapped,
				converted,
				movedModules: context.movedModules,
				sharedDirectory: context.sharedDirectory,
				coreCollisions,
				coreCollisionCallers: callers,
				coreCollisionSkipped: context.coreCollisionSkipped
			},
			syntax: { files: outputs.length, php, changed: changed.sort(), refused }
		}
	};
}
