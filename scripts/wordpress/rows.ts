// Runs the WordPress rows on PHP 8.5: the fixture plugin rewritten by the bridge (gating), then five
// pinned wordpress.org plugins (report only). Each plugin is the only active plugin for its rows.
// CMS_VERSION installs that core release, rewritten by the bridge, instead of the image's own.
// ANACHRON_WP_KEEP stops the containers at the end instead of removing them.
// ANACHRON_WP_LOCALE switches the site to that language before the rows run.
// Needs docker, php, tar and unzip on the path.
// Usage: bun scripts/wordpress/rows.ts [--out <dir>] [--port <port>]

import { mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '..', '..');
const compose = join(here, 'compose.yml');
const PROJECT = process.env.ANACHRON_WP_PROJECT ?? 'anachron-wp';
const CORE_VERSION = process.env.CMS_VERSION ?? '';
const WP_ROOT = '/var/www/html';
const PLUGIN_DIR = `${WP_ROOT}/wp-content/plugins`;
const FOOTER_MARK = '<!-- anachron-wp-legacy footer';
const ADMIN = { user: 'admin', password: 'anachron-admin-local-1', email: 'admin@example.test' };
const DIAGNOSTIC = /(Fatal error|Warning|Notice|Deprecated|Parse error)/;

const argValue = (name: string): string | undefined => {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : undefined;
};
const port = argValue('--port') ?? process.env.ANACHRON_WP_PORT ?? '8961';
const BASE = `http://localhost:${port}`;
const outDir = resolve(argValue('--out') ?? join(tmpdir(), 'anachron-wordpress-rows'));
const stage = join(outDir, 'stage');

type Pinned = { slug: string; version: string; adminPath?: string };
// last updated before 2022 on wordpress.org; each pin is a versioned zip from downloads.wordpress.org
const PINNED: Pinned[] = [
	{ slug: 'lazy-load', version: '0.6.1' },
	{ slug: 'wp-ajax-edit-comments', version: '6.1', adminPath: 'admin.php?page=wpaec' },
	{
		slug: 'ozh-admin-drop-down-menu',
		version: '3.7.1',
		adminPath: 'options-general.php?page=ozh_admin_menu'
	},
	{ slug: 'wp-syntax-highlighter', version: '0.5.1' },
	{
		slug: 'wp-super-edit',
		version: '2.5.4',
		adminPath: 'options-general.php?page=wp-super-edit-admin.php'
	}
];
const FIXTURE_SLUG = 'anachron-wp-legacy';
const FIXTURE_DIR = join(root, 'tests', 'fixtures', 'wordpress', FIXTURE_SLUG);

type Target = { slug: string; rel: string; gating: boolean; adminPath?: string; fixture: boolean };
type Row = {
	plugin: string;
	check: string;
	status: 'pass' | 'fail' | 'skip';
	gating: boolean;
	detail: string;
};
type Result = { code: number; out: string; err: string };

const rows: Row[] = [];
const record = (
	plugin: string,
	check: string,
	ok: boolean | 'skip',
	gating: boolean,
	detail: string
) => {
	rows.push({
		plugin,
		check,
		status: ok === 'skip' ? 'skip' : ok ? 'pass' : 'fail',
		gating,
		detail
	});
};

async function run(cmd: string[], env: Record<string, string> = {}): Promise<Result> {
	const p = Bun.spawn(cmd, { stdout: 'pipe', stderr: 'pipe', env: { ...process.env, ...env } });
	const [out, err] = await Promise.all([
		new Response(p.stdout).text(),
		new Response(p.stderr).text()
	]);
	return { code: await p.exited, out, err };
}

// wordpress 4 warns on php 8 at run time; a production site does not print that, so debug is off
const dc = (args: string[]) =>
	run(['docker', 'compose', '-p', PROJECT, '-f', compose, ...args], {
		ANACHRON_WP_PORT: port,
		...(CORE_VERSION.startsWith('4.') ? { ANACHRON_WP_DEBUG: '' } : {})
	});

// skip lists plugins WP-CLI must not load; a plugin that fatals on load would block every later call
const wp = (args: string[], skip: string[] = []): Promise<Result> =>
	dc([
		'run',
		'--rm',
		'-T',
		'cli',
		'wp',
		...(skip.length > 0 ? [`--skip-plugins=${skip.join(',')}`] : []),
		...args
	]);

const lastLine = (text: string): string => text.trim().split('\n').pop() ?? '';
const firstError = (text: string): string =>
	text
		.split('\n')
		.find((line) => /error/i.test(line))
		?.trim() ?? lastLine(text);
const stripTags = (html: string): string =>
	html
		.replace(/<[^>]+>/g, '')
		.replace(/\s+/g, ' ')
		.trim();

async function until(
	what: string,
	check: () => Promise<boolean>,
	tries: number,
	delayMs: number
): Promise<void> {
	for (let i = 0; i < tries; i++) {
		if (await check()) return;
		await Bun.sleep(delayMs);
	}
	throw new Error(`timed out waiting for ${what}`);
}

function mainFile(pluginDir: string): string {
	for (const name of readdirSync(pluginDir)
		.filter((f) => f.endsWith('.php'))
		.sort()) {
		if (/^\s*\*?\s*Plugin Name:/m.test(readFileSync(join(pluginDir, name), 'utf8')))
			return name;
	}
	throw new Error(`no plugin header in ${pluginDir}`);
}

async function rewrite(
	source: string,
	dest: string,
	slug: string
): Promise<{ changed: number; refused: number }> {
	const r = await run([
		'php',
		join(root, 'bin', 'rewrite-syntax.php'),
		source,
		dest,
		'--php-only'
	]);
	if (r.code !== 0) throw new Error(`rewrite of ${slug} failed: ${r.out}${r.err}`);
	writeFileSync(join(outDir, 'reports', `${slug}.json`), r.out);
	const report = JSON.parse(r.out) as { changed: string[]; refused: unknown[] };
	return { changed: report.changed.length, refused: report.refused.length };
}

async function download(p: Pinned): Promise<string> {
	const url = `https://downloads.wordpress.org/plugin/${p.slug}.${p.version}.zip`;
	const res = await fetch(url);
	if (!res.ok) throw new Error(`${url} answered ${res.status}`);
	const zip = join(outDir, 'zips', `${p.slug}.${p.version}.zip`);
	await Bun.write(zip, res);
	return zip;
}

function diagnostics(body: string, slug: string): number {
	return [
		...body.matchAll(
			new RegExp(
				`(Fatal error|Warning|Notice|Deprecated|Parse error)[^\\n]*?wp-content/plugins/${slug}/`,
				'g'
			)
		)
	].length;
}

function firstDiagnostic(body: string): string {
	const line = body.split('\n').find((l) => DIAGNOSTIC.test(l));
	return line ? stripTags(line).slice(0, 160) : '';
}

function coreDiagnostics(body: string): number {
	return [...body.matchAll(/(Fatal error|Warning|Notice|Deprecated):/g)].length;
}

async function prepare(): Promise<Target[]> {
	rmSync(outDir, { recursive: true, force: true });
	for (const dir of ['zips', 'src', 'reports', join('stage', 'plugins')]) {
		mkdirSync(join(outDir, dir), { recursive: true });
	}
	const targets: Target[] = [];
	const fixture = await rewrite(FIXTURE_DIR, join(stage, 'plugins', FIXTURE_SLUG), FIXTURE_SLUG);
	record(
		FIXTURE_SLUG,
		'rewrite',
		true,
		true,
		`changed ${fixture.changed}, refused ${fixture.refused}`
	);
	targets.push({
		slug: FIXTURE_SLUG,
		rel: `${FIXTURE_SLUG}/${mainFile(join(stage, 'plugins', FIXTURE_SLUG))}`,
		gating: true,
		adminPath: `admin.php?page=${FIXTURE_SLUG}`,
		fixture: true
	});
	for (const p of PINNED) {
		try {
			const zip = await download(p);
			const src = join(outDir, 'src', p.slug);
			mkdirSync(src, { recursive: true });
			const unzip = await run(['unzip', '-q', zip, '-d', src]);
			if (unzip.code !== 0) throw new Error(unzip.out + unzip.err);
			const r = await rewrite(join(src, p.slug), join(stage, 'plugins', p.slug), p.slug);
			record(
				p.slug,
				'rewrite',
				true,
				false,
				`${p.version}; changed ${r.changed}, refused ${r.refused}`
			);
			targets.push({
				slug: p.slug,
				rel: `${p.slug}/${mainFile(join(stage, 'plugins', p.slug))}`,
				gating: false,
				adminPath: p.adminPath,
				fixture: false
			});
		} catch (e) {
			record(p.slug, 'fetch', false, false, String(e));
		}
	}
	if (CORE_VERSION !== '') await stageCore();
	return targets;
}

// the release as a legacy site would upload it, run through the same rewriter as the plugins
async function stageCore(): Promise<void> {
	const url = `https://wordpress.org/wordpress-${CORE_VERSION}.tar.gz`;
	const res = await fetch(url);
	if (!res.ok) throw new Error(`${url} answered ${res.status}`);
	const tarball = join(outDir, 'zips', `wordpress-${CORE_VERSION}.tar.gz`);
	await Bun.write(tarball, res);
	const src = join(outDir, 'src', 'core');
	mkdirSync(src, { recursive: true });
	const tar = await run(['tar', '-xzf', tarball, '-C', src, '--strip-components=1']);
	if (tar.code !== 0) throw new Error(tar.out + tar.err);
	const r = await rewrite(src, join(stage, 'core'), 'core');
	record(
		'core',
		'rewrite',
		r.refused === 0,
		false,
		`${CORE_VERSION}; changed ${r.changed}, refused ${r.refused}`
	);
}

async function login(): Promise<{ cookie: string; ok: boolean; detail: string }> {
	const res = await fetch(`${BASE}/wp-login.php`, {
		method: 'POST',
		redirect: 'manual',
		headers: {
			'content-type': 'application/x-www-form-urlencoded',
			cookie: 'wordpress_test_cookie=WP+Cookie+check'
		},
		body: new URLSearchParams({
			log: ADMIN.user,
			pwd: ADMIN.password,
			'wp-submit': 'Log In',
			redirect_to: `${BASE}/wp-admin/`,
			testcookie: '1'
		})
	});
	const cookies = res.headers.getSetCookie().map((c) => c.split(';')[0] ?? '');
	const body = await res.text();
	const ok = res.status === 302 && cookies.some((c) => c.startsWith('wordpress_logged_in_'));
	const loginError = stripTags(body.match(/id="login_error"[^>]*>([\s\S]*?)<\/div>/)?.[1] ?? '');
	const detail = ok
		? `HTTP ${res.status}`
		: `HTTP ${res.status}; ${loginError}; first ${firstDiagnostic(body)}`;
	return { cookie: ['wordpress_test_cookie=WP+Cookie+check', ...cookies].join('; '), ok, detail };
}

// a translated site loads a plural rule on every request; wp-cli's user cannot write wp-content, so
// the pack is unpacked here and copied in
async function translate(locale: string, targets: Target[]): Promise<void> {
	const skip = targets.map((t) => t.slug);
	const version = CORE_VERSION || lastLine((await wp(['core', 'version'], skip)).out);
	const url = `https://downloads.wordpress.org/translation/core/${version}/${locale}.zip`;
	const res = await fetch(url);
	if (!res.ok) throw new Error(`${url} answered ${res.status}`);
	const zip = join(outDir, 'zips', `${locale}.zip`);
	await Bun.write(zip, res);
	const languages = join(stage, 'languages');
	mkdirSync(languages, { recursive: true });
	const unzip = await run(['unzip', '-q', '-o', zip, '-d', languages]);
	if (unzip.code !== 0) throw new Error(unzip.out + unzip.err);
	await dc(['exec', '-T', 'wordpress', 'mkdir', '-p', `${WP_ROOT}/wp-content/languages`]);
	await dc(['cp', `${languages}/.`, `wordpress:${WP_ROOT}/wp-content/languages`]);
	const set = await wp(['option', 'update', 'WPLANG', locale], skip);
	const body = await (await fetch(`${BASE}/`)).text();
	// 4.x writes the language alone, later releases add the country
	const shown = body.includes(`lang="${locale.split('_')[0]}`);
	record(
		'core',
		'locale',
		set.code === 0 && shown,
		true,
		`${locale}; page in that language ${shown}; first ${firstDiagnostic(body)}`
	);
}

async function exercise(targets: Target[]): Promise<{ php: string; wordpress: string }> {
	if (CORE_VERSION !== '') {
		// files in place before the first start keep the image from copying its own core
		const created = await dc(['create', 'wordpress']);
		if (created.code !== 0) throw new Error(`create failed: ${created.out}${created.err}`);
		await dc(['cp', `${join(stage, 'core')}/.`, `wordpress:${WP_ROOT}`]);
	}
	const up = await dc(['up', '-d', 'db', 'wordpress']);
	if (up.code !== 0) throw new Error(`compose up failed: ${up.out}${up.err}`);
	await until(
		'wp-config.php',
		async () =>
			(await dc(['exec', '-T', 'wordpress', 'test', '-f', `${WP_ROOT}/wp-config.php`]))
				.code === 0,
		60,
		2000
	);
	await dc(['cp', `${join(stage, 'plugins')}/.`, `wordpress:${PLUGIN_DIR}`]);
	await dc(['exec', '-T', 'wordpress', 'chown', '-R', 'www-data:www-data', WP_ROOT]);
	await until('database', async () => (await wp(['db', 'check'])).code === 0, 60, 3000);
	const install = await wp([
		'core',
		'install',
		`--url=${BASE}`,
		'--title=Anachron WordPress rows',
		`--admin_user=${ADMIN.user}`,
		`--admin_password=${ADMIN.password}`,
		`--admin_email=${ADMIN.email}`,
		'--skip-email'
	]);
	if (install.code !== 0) throw new Error(`core install failed: ${install.out}${install.err}`);

	const locale = process.env.ANACHRON_WP_LOCALE;
	if (locale) await translate(locale, targets);

	const slugs = targets.map((t) => t.slug);
	for (const t of targets) {
		// one plugin active at a time, so a notice from another plugin cannot fail this plugin's rows
		await wp(['plugin', 'deactivate', '--all'], slugs);
		const act = await wp(
			['plugin', 'activate', t.rel],
			slugs.filter((s) => s !== t.slug)
		);
		record(
			t.slug,
			'activate',
			act.code === 0,
			t.gating,
			act.code === 0 ? lastLine(act.out) : firstError(act.out + act.err)
		);

		const session = await login();
		record(t.slug, 'login', session.ok, t.gating, session.detail);

		// a 200 with no error text can still be a "not found" page, so both lists must show the
		// post every install seeds
		for (const [check, path] of [
			['front', '/'],
			['category', '/?cat=1']
		] as const) {
			const res = await fetch(`${BASE}${path}`);
			const body = await res.text();
			const listed = body.includes('Hello world!');
			const marked = !t.fixture || body.includes(FOOTER_MARK);
			const diag = diagnostics(body, t.slug);
			record(
				t.slug,
				check,
				res.status === 200 && listed && marked && diag === 0,
				t.gating,
				`HTTP ${res.status}; post listed ${listed}; plugin diagnostics ${diag}; core diagnostics ${coreDiagnostics(body)}; first ${firstDiagnostic(body)}`
			);
		}

		const plugins = await fetch(`${BASE}/wp-admin/plugins.php`, {
			headers: { cookie: session.cookie },
			redirect: 'manual'
		});
		const listing = await plugins.text();
		const listed = listing.includes(`data-plugin="${t.rel}"`);
		record(
			t.slug,
			'plugins page',
			plugins.status === 200 && listed && diagnostics(listing, t.slug) === 0,
			t.gating,
			`HTTP ${plugins.status}; listed ${listed}; first ${firstDiagnostic(listing)}`
		);

		if (!t.adminPath) {
			record(t.slug, 'admin page', 'skip', false, 'no admin page pinned');
			continue;
		}
		const admin = await fetch(`${BASE}/wp-admin/${t.adminPath}`, {
			headers: { cookie: session.cookie },
			redirect: 'manual'
		});
		const page = await admin.text();
		const heading = !t.fixture || page.includes('<h1>Anachron WP Legacy</h1>');
		record(
			t.slug,
			'admin page',
			admin.status === 200 && heading && diagnostics(page, t.slug) === 0,
			t.gating,
			`HTTP ${admin.status} ${t.adminPath}; plugin diagnostics ${diagnostics(page, t.slug)}; first ${firstDiagnostic(page)}`
		);
	}
	const wordpress = lastLine((await wp(['core', 'version'], slugs)).out);
	const php = lastLine(
		(await dc(['exec', '-T', 'wordpress', 'php', '-r', 'echo PHP_VERSION;'])).out
	);
	return { php, wordpress };
}

let meta = { php: '', wordpress: '' };
try {
	const targets = await prepare();
	meta = await exercise(targets);
} catch (e) {
	record('stack', 'run', false, true, String(e));
} finally {
	await dc(process.env.ANACHRON_WP_KEEP ? ['stop'] : ['down', '-v', '--remove-orphans']);
}

writeFileSync(join(outDir, 'rows.json'), JSON.stringify({ ...meta, port, rows }, null, 2) + '\n');
for (const r of rows) {
	console.log(
		`${r.plugin}\t${r.check}\t${r.status}\t${r.gating ? 'gate' : 'report'}\t${r.detail}`
	);
}
process.exitCode = rows.some((r) => r.gating && r.status === 'fail') ? 1 : 0;
