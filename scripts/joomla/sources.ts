// the third-party extensions the joomla harnesses install, each fetched by commit sha

import { mkdirSync } from 'node:fs';
import { join } from 'node:path';

export const SOURCES = {
	jea: {
		repo: 'JoomlaEstateAgency/com_jea',
		sha: 'a0b96480d7dee6a526eeec9e5eff7cc023cc9e03',
		subdir: ''
	},
	testimonials: {
		repo: 'joomplace/joomla-testimonials',
		sha: '969486274ae500a99bcd771d40bb82e41f468a1c',
		subdir: 'com_testimonials'
	},
	k2: { repo: 'getk2/k2', sha: '90726aa48d9aca0a2a705fc7796be92f826500a5', subdir: '' },
	weblinks: {
		repo: 'joomla-extensions/weblinks',
		sha: '0ec12bf0d73060d06b2cbafb5d88d6d069b05b68',
		subdir: 'src'
	}
} as const;

/** fetches one commit into a throwaway checkout under root and returns the extension directory */
export async function fetchPinned(key: keyof typeof SOURCES, root: string): Promise<string> {
	const src = SOURCES[key];
	const dir = join(root, key);
	mkdirSync(dir, { recursive: true });
	for (const args of [
		['init', '-q'],
		['fetch', '-q', '--depth', '1', `https://github.com/${src.repo}.git`, src.sha],
		['checkout', '-q', 'FETCH_HEAD']
	]) {
		const p = Bun.spawn(['git', ...args], { cwd: dir, stdout: 'ignore', stderr: 'pipe' });
		const err = await new Response(p.stderr).text();
		if ((await p.exited) !== 0) throw new Error(`git ${args.join(' ')} failed: ${err}`);
	}
	return join(dir, src.subdir);
}
