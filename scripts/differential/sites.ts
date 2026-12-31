// One site installed twice: the code as shipped on PHP 7.4, and the rewritten code on PHP 8.5. The
// same pages are requested from both, as a visitor and as the administrator, and their visible text
// has to match. A rewrite that changes behaviour shows here even when nothing errors.
// CMS is wordpress (CMS_VERSION 4.7 and later) or joomla (3.10, 4.4, 5.4). Joomla 4 and 5 do not run
// on PHP 7.4, so their shipped arm is PHP 8.2 and the rewritten arm also loads anachron from the
// site's boot file. ANACHRON_SITES_KEEP stops the containers at the end instead of removing them.
// ANACHRON_SITES_NATIVE names a file for the shipped site's pages: written when absent, and read in
// place of installing that site when it was written on the same UTC day. Needs docker, php, tar
// and unzip.
// Usage: CMS_VERSION=4.9.36 bun scripts/differential/sites.ts [--cms joomla] [--out <dir>]

import {
	cpSync,
	existsSync,
	mkdirSync,
	readdirSync,
	readFileSync,
	renameSync,
	writeFileSync
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fetchPinned } from '../joomla/sources';
import { captureDay, reusableCapture } from './capture';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '../..');
const compose = join(here, 'compose.yml');

const argValue = (name: string): string | undefined => {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : undefined;
};
const cms = argValue('--cms') ?? 'wordpress';
const version = process.env.CMS_VERSION ?? (cms === 'joomla' ? '3.10.12' : '4.9.36');
const major = Number(version.split('.')[0]);
const cliInstaller = cms === 'joomla' && major >= 4;
const outDir = resolve(argValue('--out') ?? join(tmpdir(), 'anachron-sites'));
const PROJECT = process.env.ANACHRON_SITES_PROJECT ?? 'anachron-sites';
const ADMIN = { user: 'admin', password: 'anachron-admin-local-1', email: 'admin@example.test' };
const PINNED = [
	['lazy-load', '0.6.1'],
	['ozh-admin-drop-down-menu', '3.7.1'],
	['wp-syntax-highlighter', '0.5.1']
] as const;
const PAGES: Record<string, { visitor: string[]; admin: string[] }> = {
	wordpress: {
		visitor: [
			'',
			'?p=1',
			'?page_id=2',
			'?cat=1',
			'?author=1',
			'?s=hello',
			'?s=absent-word',
			'?p=999',
			'?feed=rss2',
			'wp-login.php?action=lostpassword'
		],
		admin: [
			'wp-admin/edit.php',
			'wp-admin/edit.php?s=hello',
			'wp-admin/edit.php?post_type=page',
			'wp-admin/post.php?post=1&action=edit',
			'wp-admin/edit-comments.php',
			'wp-admin/edit-tags.php?taxonomy=category',
			'wp-admin/upload.php',
			'wp-admin/users.php',
			'wp-admin/plugins.php',
			'wp-admin/options-general.php',
			'wp-admin/options-reading.php',
			'wp-admin/options-discussion.php',
			'wp-admin/options-permalink.php'
		]
	},
	joomla: {
		visitor: [
			'index.php',
			'index.php?option=com_content&view=featured',
			'index.php?option=com_content&view=category&id=2',
			'index.php?option=com_users&view=login',
			'index.php?option=com_content&view=article&id=1000&catid=2',
			major >= 4
				? 'index.php?option=com_finder&view=search&q=anchor'
				: 'index.php?option=com_search&searchword=anchor'
		],
		admin: [
			'administrator/index.php?option=com_content&view=articles',
			'administrator/index.php?option=com_content&view=article&layout=edit',
			'administrator/index.php?option=com_content&task=article.edit&id=1000',
			'administrator/index.php?option=com_categories&extension=com_content',
			'administrator/index.php?option=com_config',
			'administrator/index.php?option=com_installer&view=manage',
			'administrator/index.php?option=com_users&view=users',
			'administrator/index.php?option=com_menus&view=menus',
			'administrator/index.php?option=com_modules'
		]
	}
};

// joomla 3 extensions, installed on a joomla 3 core; their pages are compared with the rest
const EXTENSIONS = [
	{ id: 'com_legacydemo', front: 'index.php?option=com_legacydemo&view=legacydemo' },
	{ id: 'com_testimonials', front: 'index.php?option=com_testimonials' },
	// last: a failed k2 install leaves its plugins enabled for every later page
	{ id: 'com_k2', front: 'index.php?option=com_k2&view=itemlist' }
];
if (cms === 'joomla' && major === 3) {
	for (const ext of EXTENSIONS) {
		PAGES.joomla!.visitor.push(ext.front);
		PAGES.joomla!.admin.push(`administrator/index.php?option=${ext.id}`);
	}
}

const ARMS = [
	{ name: 'native', port: process.env.NATIVE_PORT ?? '8941', rewritten: false },
	{ name: 'anachron', port: process.env.ANACHRON_PORT ?? '8942', rewritten: true }
] as const;
type Arm = (typeof ARMS)[number];

// those pages depend on the release and this harness, never on anachron's source
const nativeFile = process.env.ANACHRON_SITES_NATIVE;
const cached: Record<string, Page> | undefined =
	nativeFile && existsSync(nativeFile)
		? reusableCapture<Page>(readFileSync(nativeFile, 'utf8'), captureDay())
		: undefined;
const arms = cached ? [ARMS[1]] : [...ARMS];
const sites = () => arms.map((arm) => arm.name);
const databases = () => arms.map((arm) => `db-${arm.name}`);

async function run(cmd: string[], input?: string): Promise<string> {
	const p = Bun.spawn(cmd, {
		stdin: input === undefined ? 'ignore' : new Blob([input]),
		stdout: 'pipe',
		stderr: 'pipe',
		env: {
			...process.env,
			SITE_ENTRYPOINT: cms === 'joomla' ? 'docker-php-entrypoint' : 'docker-entrypoint.sh',
			NATIVE_PHP: cliInstaller ? '8.2' : '7.4'
		}
	});
	const [out, err] = await Promise.all([
		new Response(p.stdout).text(),
		new Response(p.stderr).text()
	]);
	if ((await p.exited) !== 0) throw new Error(`${cmd.join(' ')}: ${out}${err}`);
	return out;
}

const dc = (args: string[], input?: string) =>
	run(['docker', 'compose', '-p', PROJECT, '-f', compose, ...args], input);

async function until(what: string, check: () => Promise<unknown>): Promise<void> {
	for (let i = 0; i < 90; i++) {
		if (
			await check().then(
				(ok) => ok !== false,
				() => false
			)
		)
			return;
		await Bun.sleep(2000);
	}
	throw new Error(`timed out waiting for ${what}`);
}

async function fetchTo(url: string, path: string): Promise<string> {
	const res = await fetch(url);
	if (!res.ok) throw new Error(`${url} answered ${res.status}`);
	await Bun.write(path, res);
	return path;
}

// the rewriter a host would run; the source tree is left as downloaded for the native arm
const rewrite = (from: string, to: string) =>
	run(['php', join(root, 'bin/rewrite-syntax.php'), from, to, '--php-only']);

/** downloads the release and returns a tree per arm */
async function stageCore(): Promise<Record<Arm['name'], string>> {
	const src = join(outDir, 'core');
	mkdirSync(src, { recursive: true });
	const url =
		cms === 'joomla'
			? `https://github.com/joomla/joomla-cms/releases/download/${version}/Joomla_${version}-Stable-Full_Package.tar.gz`
			: `https://wordpress.org/wordpress-${version}.tar.gz`;
	const tarball = await fetchTo(url, join(outDir, 'core.tar.gz'));
	await run([
		'tar',
		'-xzf',
		tarball,
		'-C',
		src,
		`--strip-components=${cms === 'joomla' ? 0 : 1}`
	]);
	const rewritten = join(outDir, 'core-rewritten');
	await rewrite(src, rewritten);
	return { native: src, anachron: rewritten };
}

async function stagePlugins(): Promise<Record<Arm['name'], string>> {
	const trees = { native: join(outDir, 'plugins'), anachron: join(outDir, 'plugins-rewritten') };
	for (const dir of Object.values(trees)) mkdirSync(dir, { recursive: true });
	const sources: [string, string][] = [
		['anachron-wp-legacy', join(root, 'tests/fixtures/wordpress/anachron-wp-legacy')]
	];
	for (const [slug, pin] of PINNED) {
		const zip = await fetchTo(
			`https://downloads.wordpress.org/plugin/${slug}.${pin}.zip`,
			join(outDir, `${slug}.zip`)
		);
		const at = join(outDir, 'unzipped', slug);
		mkdirSync(at, { recursive: true });
		await run(['unzip', '-q', '-o', zip, '-d', at]);
		sources.push([slug, join(at, slug)]);
	}
	for (const [slug, from] of sources) {
		cpSync(from, join(trees.native, slug), { recursive: true });
		await rewrite(from, join(trees.anachron, slug));
	}
	return trees;
}

function mainFile(dir: string): string {
	const found = readdirSync(dir)
		.filter((f) => f.endsWith('.php'))
		.find((f) => /^\s*\*?\s*Plugin Name:/m.test(readFileSync(join(dir, f), 'utf8')));
	if (!found) throw new Error(`no plugin header in ${dir}`);
	return found;
}

async function installWordPress(): Promise<void> {
	const core = await stageCore();
	const plugins = await stagePlugins();
	await dc(['create', ...sites()]);
	for (const arm of arms) await dc(['cp', `${core[arm.name]}/.`, `${arm.name}:/var/www/html`]);
	await dc(['up', '-d', ...databases(), ...sites()]);
	for (const arm of arms) {
		const wp = (args: string[]) =>
			dc(['run', '--rm', '-T', `${arm.name}-cli`, 'wp', ...args, '--skip-themes']);
		await until(`${arm.name} config`, () =>
			dc(['exec', '-T', arm.name, 'test', '-f', '/var/www/html/wp-config.php'])
		);
		await until(`${arm.name} database`, () => wp(['db', 'check', '--skip-plugins']));
		await wp([
			'core',
			'install',
			`--url=http://localhost:${arm.port}`,
			'--title=Anachron sites',
			`--admin_user=${ADMIN.user}`,
			`--admin_password=${ADMIN.password}`,
			`--admin_email=${ADMIN.email}`,
			'--skip-email',
			'--skip-plugins'
		]);
		await dc(['cp', `${plugins[arm.name]}/.`, `${arm.name}:/var/www/html/wp-content/plugins`]);
		// both sides show the same dates, whenever each was installed
		for (const statement of [
			"UPDATE wp_posts SET post_date='2026-01-02 12:00:00', post_date_gmt='2026-01-02 12:00:00', post_modified='2026-01-02 12:00:00', post_modified_gmt='2026-01-02 12:00:00'",
			"UPDATE wp_comments SET comment_date='2026-01-02 12:00:00', comment_date_gmt='2026-01-02 12:00:00'"
		]) {
			await wp(['db', 'query', statement, '--skip-plugins']);
		}
		for (const slug of readdirSync(plugins[arm.name])) {
			await wp(['plugin', 'activate', `${slug}/${mainFile(join(plugins[arm.name], slug))}`]);
		}
	}
}

function joomlaConfig(): string {
	const values: Record<string, string | number> = {
		offline: 0,
		sitename: 'Anachron sites',
		editor: 'none',
		captcha: '0',
		list_limit: 20,
		access: 1,
		debug: 0,
		dbtype: 'mysqli',
		user: 'site',
		password: 'site-local',
		db: 'site',
		dbprefix: 'j3_',
		secret: 'anachronjoomla3x',
		error_reporting: 'default',
		offset: 'UTC',
		caching: 0,
		cache_handler: 'file',
		sef: 0,
		log_path: '/var/www/html/administrator/logs',
		tmp_path: '/var/www/html/tmp',
		lifetime: 60,
		session_handler: 'database'
	};
	const lines = Object.entries(values).map(
		([k, v]) => `\tpublic $${k} = ${typeof v === 'number' ? v : `'${v}'`};`
	);
	return `<?php\nclass JConfig\n{\n${lines.join('\n')}\n}\n`;
}

// what a host does: anachron is required at the end of the site's boot file
const LOADER = String.raw`
spl_autoload_register(static function (string $class): void {
    $prefix = 'Drupflare\\Anachron\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = '/anachron/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
require_once '/anachron/src/Joomla/bootstrap.php';
`;

// one article on the front page, so the article pages have something to compare
function article(): string {
	const at = "'2026-01-02 12:00:00'";
	return `INSERT INTO j3_content (id, title, alias, introtext, \`fulltext\`, state, catid, created, created_by, modified, publish_up, images, urls, attribs, metadata, metakey, metadesc, access, language, featured, version)
SELECT 1000, 'Anchor article', 'anchor-article', '<p>Hello from the anchor article.</p>', '<p>The rest of the anchor article.</p>', 1, 2, ${at}, id, ${at}, ${at}, '{}', '{}', '{}', '{}', '', '', 1, '*', 1, 1 FROM j3_users LIMIT 1;
INSERT INTO j3_content_frontpage (content_id, ordering) VALUES (1000, 1);
${major >= 4 ? "INSERT INTO j3_workflow_associations (item_id, stage_id, extension) VALUES (1000, 1, 'com_content.article');\n" : ''}`;
}

const database = (arm: Arm) => (statements: string) =>
	dc(['exec', '-T', `db-${arm.name}`, 'mariadb', '-usite', '-psite-local', 'site'], statements);

/** joomla 4 and later install from the command line, joomla 3 only from its schema file */
async function installJoomla(): Promise<void> {
	const core = await stageCore();
	const hash = await run([
		'php',
		'-r',
		`echo password_hash('${ADMIN.password}', PASSWORD_BCRYPT);`
	]);
	if (cliInstaller) {
		const boot = join(core.anachron, 'libraries/bootstrap.php');
		writeFileSync(boot, readFileSync(boot, 'utf8') + LOADER);
	}
	const schemas: Partial<Record<Arm['name'], string>> = {};
	await dc(['create', ...sites()]);
	for (const arm of arms) {
		const tree = core[arm.name];
		if (!cliInstaller) {
			// joomla 3 sends every request to the installer while it is there
			const installation = join(outDir, `installation-${arm.name}`);
			renameSync(join(tree, 'installation'), installation);
			schemas[arm.name] = readFileSync(join(installation, 'sql/mysql/joomla.sql'), 'utf8');
			writeFileSync(
				join(tree, 'configuration.php'),
				joomlaConfig().replace(
					'\tpublic $user',
					`\tpublic $host = 'db-${arm.name}';\n\tpublic $user`
				)
			);
		}
		await dc(['cp', `${tree}/.`, `${arm.name}:/var/www/html`]);
	}
	await dc(['up', '-d', ...databases(), ...sites()]);
	for (const arm of arms) {
		const sql = database(arm);
		const exec = (args: string[]) => dc(['exec', '-T', arm.name, ...args]);
		await until(`${arm.name} database`, () => sql('SELECT 1;'));
		if (cliInstaller) {
			await exec([
				'php',
				'/var/www/html/installation/joomla.php',
				'install',
				'--site-name=Anachron sites',
				'--admin-user=admin',
				`--admin-username=${ADMIN.user}`,
				`--admin-password=${ADMIN.password}`,
				`--admin-email=${ADMIN.email}`,
				'--db-type=mysqli',
				`--db-host=db-${arm.name}`,
				'--db-user=site',
				'--db-pass=site-local',
				'--db-name=site',
				'--db-prefix=j3_',
				'--db-encryption=0',
				'--no-interaction'
			]);
			await exec([
				'sh',
				'-c',
				'test ! -d /var/www/html/installation || mv /var/www/html/installation /var/www/installed'
			]);
			// the installer picks a random id for the administrator
			await sql(
				`UPDATE j3_users SET id = 100; UPDATE j3_user_usergroup_map SET user_id = 100;\n${article()}`
			);
		} else {
			await sql(`SET sql_mode='';\n${schemas[arm.name]!.replaceAll('#__', 'j3_')}
INSERT INTO j3_users (name, username, email, password, block, sendEmail, registerDate, lastvisitDate, activation, params)
VALUES ('admin', '${ADMIN.user}', '${ADMIN.email}', '${hash}', 0, 0, NOW(), NOW(), '', '');
INSERT INTO j3_user_usergroup_map (user_id, group_id) VALUES (LAST_INSERT_ID(), 8);
${article()}`);
		}
		await exec(['chown', '-R', 'www-data:www-data', '/var/www/html']);
	}
}

/** joomla 3 has no installer on the command line, so each goes in through the administrator */
async function installExtensions(): Promise<void> {
	const root = join(outDir, 'extensions');
	const sources: [string, string][] = [
		['com_legacydemo', join(here, '../../tests/fixtures/joomla/com_legacydemo')]
	];
	// the pinned jea release needs joomla 4, so it is not here
	for (const key of ['testimonials', 'k2'] as const) {
		sources.push([`com_${key}`, await fetchPinned(key, root)]);
	}
	const trees = new Map<string, Record<Arm['name'], string>>();
	for (const [id, from] of sources) {
		const rewritten = join(outDir, 'extensions-rewritten', id);
		await rewrite(from, rewritten);
		trees.set(id, { native: from, anachron: rewritten });
	}
	for (const arm of arms) {
		const admin = visitor(arm);
		await until(`${arm.name} to answer`, () => admin(''));
		if (!(await signIn(admin))) throw new Error(`${arm.name}: could not sign in`);
		for (const ext of EXTENSIONS) {
			const at = `/var/www/html/tmp/install-${ext.id}`;
			await dc(['cp', `${trees.get(ext.id)![arm.name]}/.`, `${arm.name}:${at}`]);
			await dc(['exec', '-T', arm.name, 'chown', '-R', 'www-data:www-data', at]);
			const page = 'administrator/index.php?option=com_installer&view=install';
			const token = (await admin(page)).html.match(/name="([0-9a-f]{32})" value="1"/)?.[1];
			const after = await admin(
				page,
				new URLSearchParams({
					install_directory: at,
					installtype: 'folder',
					task: 'install.install',
					[token ?? 'token']: '1'
				})
			);
			const ok = /was successful/.test(after.html);
			console.log(`install\t${arm.name}\t${ext.id}\t${ok ? 'pass' : 'fail'}`);
			if (!ok) throw new Error(visible(after.html, arm).slice(0, 40).join(' | '));
		}
	}
}

type Page = { status: number; lines: string[] };

/** a browser that keeps its own cookies and follows redirects */
function visitor(arm: Arm) {
	const jar = new Map<string, string>([['wordpress_test_cookie', 'WP+Cookie+check']]);
	return async (path: string, body?: URLSearchParams) => {
		let url = `http://localhost:${arm.port}/${path}`;
		let init: RequestInit = body ? { method: 'POST', body } : {};
		for (let hop = 0; hop < 6; hop++) {
			const res = await fetch(url, {
				...init,
				redirect: 'manual',
				headers: { cookie: [...jar].map(([k, v]) => `${k}=${v}`).join('; ') }
			});
			for (const c of res.headers.getSetCookie()) {
				const [pair = ''] = c.split(';');
				const eq = pair.indexOf('=');
				jar.set(pair.slice(0, eq), pair.slice(eq + 1));
			}
			const location = res.headers.get('location');
			if (!location) return { status: res.status, html: await res.text() };
			url = new URL(location, url).href;
			init = {};
		}
		throw new Error(`${path}: too many redirects`);
	};
}

// what differs between two installs of the same site for reasons other than behaviour
function visible(html: string, arm: Arm): string[] {
	return (
		html
			.replace(/<(script|style|noscript)\b[\s\S]*?<\/\1>/g, ' ')
			// the time zone database and the ftp extension belong to the image, not to the code
			.replace(/<select\b[^>]*(timezone|offset)[\s\S]*?<\/select>/g, ' ')
			.replace(/<form\b[^>]*request-filesystem-credentials[\s\S]*?<\/form>/g, ' ')
			// a copyright year in a theme's footer changes under a cached page
			.replace(/(©|&copy;|&#169;)\s*\d{4}/g, '$1 YEAR')
			// wordpress scrambles an email address differently on every request
			.replace(/&#(\d+);/g, (_, code: string) => String.fromCharCode(Number(code)))
			.replace(/<!--[\s\S]*?-->/g, ' ')
			.replace(/<[^>]+>/g, '\n')
			.split('\n')
			.map((line) =>
				line
					.replaceAll(`localhost:${arm.port}`, 'site')
					.replace(
						/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun), \d{2} \w{3} \d{4} [\d:]+ \+0000/g,
						'DATE'
					)
					.replace(
						/\b(January|February|March|April|May|June|July|August|September|October|November|December) \d{1,2}, \d{4}/g,
						'DATE'
					)
					.replace(/\d{4}[-/]\d{2}[-/]\d{2}/g, 'DATE')
					.replace(/\b\d{1,2}:\d{2}(:\d{2})?( ?[ap]m)?\b/gi, 'TIME')
					.replace(/\b\d+ (second|min|minute|hour)s? ago\b/g, 'AGO')
					.replace(/\bby \d+ (second|minute)s?\b/g, 'by AWHILE')
					.replace(/\bPHP \d+\.\d+(\.\d+)?/g, 'PHP')
					.replace(/\s+/g, ' ')
					.trim()
			)
			// only the image with openssl in its ftp extension offers this
			.filter((line) => line && line !== 'FTPS (SSL)')
	);
}

async function signIn(get: ReturnType<typeof visitor>): Promise<boolean> {
	if (cms === 'wordpress') {
		await get(
			'wp-login.php',
			new URLSearchParams({
				log: ADMIN.user,
				pwd: ADMIN.password,
				'wp-submit': 'Log In',
				testcookie: '1'
			})
		);
		return (await get('wp-admin/profile.php')).html.includes('action=logout');
	}
	const form = await get('administrator/index.php');
	const token = form.html.match(/name="([0-9a-f]{32})" value="1"/)?.[1];
	if (!token) return false;
	const after = await get(
		'administrator/index.php',
		new URLSearchParams({
			username: ADMIN.user,
			passwd: ADMIN.password,
			option: 'com_login',
			task: 'login',
			return: Buffer.from('index.php').toString('base64'),
			[token]: '1'
		})
	);
	return after.html.includes('task=logout');
}

async function crawl(arm: Arm): Promise<Map<string, Page>> {
	const pages = new Map<string, Page>();
	const set = PAGES[cms]!;
	const anonymous = visitor(arm);
	await until(`${arm.name} to answer`, () => anonymous(''));
	for (const path of set.visitor) {
		const res = await anonymous(path);
		pages.set(`visitor /${path}`, { status: res.status, lines: visible(res.html, arm) });
	}
	const admin = visitor(arm);
	const signedIn = await signIn(admin);
	pages.set('admin sign in', { status: signedIn ? 200 : 403, lines: [] });
	for (const path of set.admin) {
		const res = await admin(path);
		pages.set(`admin /${path}`, { status: res.status, lines: visible(res.html, arm) });
	}
	return pages;
}

/** the lines one side has more of than the other */
function missing(from: string[], other: string[]): string[] {
	const left = new Map<string, number>();
	for (const line of other) left.set(line, (left.get(line) ?? 0) + 1);
	return from.filter((line) => {
		const n = left.get(line) ?? 0;
		left.set(line, n - 1);
		return n <= 0;
	});
}

mkdirSync(outDir, { recursive: true });
let differing = 0;
try {
	if (cms === 'joomla') await installJoomla();
	else await installWordPress();
	if (cms === 'joomla' && major === 3) await installExtensions();
	const native = cached ? new Map(Object.entries(cached)) : await crawl(ARMS[0]);
	if (cached) console.log(`shipped site\tread from ${nativeFile}`);
	const anachron = await crawl(ARMS[1]);
	if (nativeFile && !cached) {
		mkdirSync(dirname(nativeFile), { recursive: true });
		writeFileSync(
			nativeFile,
			JSON.stringify({ day: captureDay(), pages: Object.fromEntries(native) })
		);
	}
	const report: Record<string, unknown> = {};
	for (const [name, a] of native) {
		const b = anachron.get(name)!;
		const gone = missing(a.lines, b.lines);
		const added = missing(b.lines, a.lines);
		const same = a.status === b.status && gone.length === 0 && added.length === 0;
		if (!same) differing++;
		report[name] = { native: a.status, anachron: b.status, gone, added, lines: a.lines.length };
		console.log(
			`${same ? 'same' : 'DIFF'}\t${name}\t${a.status}/${b.status}\t${a.lines.length}`
		);
		if (!same) {
			for (const line of gone.slice(0, 4)) console.log(`  - ${line.slice(0, 160)}`);
			for (const line of added.slice(0, 4)) console.log(`  + ${line.slice(0, 160)}`);
		}
	}
	writeFileSync(join(outDir, 'sites.json'), JSON.stringify(report, null, '\t') + '\n');
	console.log(`${differing} of ${native.size} differ`);
} catch (e) {
	differing++;
	console.log(`stack\tfail\t${String(e).slice(0, 800)}`);
} finally {
	await dc(process.env.ANACHRON_SITES_KEEP ? ['stop'] : ['down', '-v', '--remove-orphans']);
}
process.exitCode = differing > 0 ? 1 : 0;
