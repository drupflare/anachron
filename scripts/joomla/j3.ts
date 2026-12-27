// A Joomla 3 site on PHP 8.5: core rewritten by the bridge, installed from the SQL it ships (there is
// no command-line installer), then the front end and the administrator over HTTP. Errors are logged
// and not displayed, as on a production site: joomla 3 raises run time deprecations on php 8 that
// would otherwise land ahead of the headers. The count of each kind is printed at the end.
// ANACHRON_JOOMLA_KEEP stops the containers at the end instead of removing them.
// Needs docker, php and tar on the path.
// Usage: CMS_VERSION=3.10.12 bun scripts/joomla/j3.ts [--out <dir>] [--port <port>]

import { mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = resolve(here, '../..');
const compose = join(here, 'compose.j3.yml');
const version = process.env.CMS_VERSION ?? '3.10.12';
const PROJECT = process.env.ANACHRON_JOOMLA_PROJECT ?? 'anachron-joomla3';

const argValue = (name: string): string | undefined => {
	const i = process.argv.indexOf(name);
	return i >= 0 ? process.argv[i + 1] : undefined;
};
const port = argValue('--port') ?? process.env.ANACHRON_JOOMLA_PORT ?? '8931';
const BASE = `http://localhost:${port}`;
const outDir = resolve(argValue('--out') ?? join(tmpdir(), 'anachron-joomla3'));
const tree = join(outDir, 'tree');
const ADMIN = { user: 'admin', password: 'anachron-admin-local-1' };
const LOGGED = /PHP (Fatal error|Parse error|Warning|Notice|Deprecated): +([^\n]*)/g;
const PAGES = [
	'index.php',
	'index.php?option=com_content&view=featured',
	'administrator/index.php',
	'administrator/index.php?option=com_content&view=articles',
	'administrator/index.php?option=com_content&view=article&layout=edit',
	'administrator/index.php?option=com_config',
	'administrator/index.php?option=com_installer&view=manage',
	'administrator/index.php?option=com_users&view=users'
];

async function run(cmd: string[], input?: string): Promise<string> {
	const p = Bun.spawn(cmd, {
		stdin: input === undefined ? 'ignore' : new Blob([input]),
		stdout: 'pipe',
		stderr: 'pipe',
		env: { ...process.env, ANACHRON_JOOMLA_PORT: port }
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

const sql = (statements: string) =>
	dc(['exec', '-T', 'db', 'mariadb', '-ujoomla', '-pjoomla-local', 'joomla'], statements);

async function stage(): Promise<string> {
	const src = join(outDir, 'src');
	mkdirSync(src, { recursive: true });
	const url = `https://github.com/joomla/joomla-cms/releases/download/${version}/Joomla_${version}-Stable-Full_Package.tar.gz`;
	const res = await fetch(url);
	if (!res.ok) throw new Error(`${url} answered ${res.status}`);
	await Bun.write(join(outDir, 'joomla.tar.gz'), res);
	await run(['tar', '-xzf', join(outDir, 'joomla.tar.gz'), '-C', src]);
	const report = JSON.parse(
		await run(['php', join(root, 'bin/rewrite-syntax.php'), src, tree, '--php-only'])
	) as { changed: string[]; refused: { file: string; reason: string }[] };
	console.log(`core rewrite: changed ${report.changed.length}, refused ${report.refused.length}`);
	for (const r of report.refused) console.log(`  refused ${r.file}: ${r.reason}`);
	// joomla 3 sends every request to the installer while it is there
	renameSync(join(tree, 'installation'), join(outDir, 'installation'));
	return readFileSync(join(outDir, 'installation', 'sql', 'mysql', 'joomla.sql'), 'utf8');
}

function configuration(): string {
	const values: Record<string, string | number> = {
		offline: 0,
		sitename: 'Anachron Joomla 3',
		editor: 'tinymce',
		captcha: '0',
		list_limit: 20,
		access: 1,
		debug: 0,
		debug_lang: 0,
		dbtype: 'mysqli',
		host: 'db',
		user: 'joomla',
		password: 'joomla-local',
		db: 'joomla',
		dbprefix: 'j3_',
		live_site: '',
		secret: 'anachronjoomla3x',
		gzip: 0,
		error_reporting: 'default',
		offset: 'UTC',
		mailer: 'mail',
		mailfrom: 'admin@example.test',
		fromname: 'Anachron',
		caching: 0,
		cache_handler: 'file',
		cachetime: 15,
		sef: 0,
		sef_rewrite: 0,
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

async function install(schema: string): Promise<void> {
	await dc(['create', 'web']);
	writeFileSync(join(tree, 'configuration.php'), configuration());
	await dc(['cp', `${tree}/.`, 'web:/var/www/html']);
	await dc(['up', '-d']);
	await dc(['exec', '-T', 'web', 'chown', '-R', 'www-data:www-data', '/var/www/html']);
	for (let i = 0; i < 60; i++) {
		const up = await sql('SELECT 1;').then(
			() => true,
			() => false
		);
		if (up) break;
		await Bun.sleep(2000);
	}
	const hash = await run([
		'php',
		'-r',
		`echo password_hash('${ADMIN.password}', PASSWORD_BCRYPT);`
	]);
	// the empty mode is the one joomla 3 sets for itself
	await sql(`SET sql_mode='';\n${schema.replaceAll('#__', 'j3_')}
INSERT INTO j3_users (name, username, email, password, block, sendEmail, registerDate, lastvisitDate, activation, params)
VALUES ('admin', '${ADMIN.user}', 'admin@example.test', '${hash}', 0, 0, NOW(), NOW(), '', '');
INSERT INTO j3_user_usergroup_map (user_id, group_id) VALUES (LAST_INSERT_ID(), 8);\n`);
}

const jar = new Map<string, string>();

async function get(
	path: string,
	body?: URLSearchParams
): Promise<{ status: number; text: string }> {
	let url = `${BASE}/${path}`;
	let init: RequestInit = body ? { method: 'POST', body } : {};
	for (let hop = 0; hop < 5; hop++) {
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
		if (!location) return { status: res.status, text: await res.text() };
		url = new URL(location, url).href;
		init = {};
	}
	throw new Error(`${path}: too many redirects`);
}

async function login(): Promise<boolean> {
	const form = await get('administrator/index.php');
	const token = form.text.match(/name="([0-9a-f]{32})" value="1"/)?.[1];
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
	return after.text.includes('task=logout');
}

mkdirSync(outDir, { recursive: true });
let failed = 0;
try {
	await install(await stage());
	for (let i = 0; i < 60; i++) {
		const up = await fetch(`${BASE}/`).then(
			() => true,
			() => false
		);
		if (up) break;
		await Bun.sleep(2000);
	}
	const signedIn = await login();
	console.log(`login\t${signedIn ? 'pass' : 'fail'}`);
	if (!signedIn) failed++;
	for (const path of PAGES) {
		const page = await get(path);
		const ok = page.status === 200 && page.text.includes('</html>');
		if (!ok) failed++;
		const words = page.text
			.replace(/<(script|style)[\s\S]*?<\/\1>|<[^>]+>/g, ' ')
			.replace(/\s+/g, ' ')
			.trim();
		console.log(
			`${path}\t${ok ? 'pass' : 'fail'}\t${page.status}\t${ok ? '' : words.slice(0, 300)}`
		);
	}
	const seen = new Map<string, Set<string>>();
	const log = await dc(['logs', '--no-log-prefix', 'web']);
	for (const [, kind = '', message = ''] of log.matchAll(LOGGED)) {
		seen.set(kind, (seen.get(kind) ?? new Set()).add(message.split(', referer')[0] ?? ''));
	}
	for (const [kind, messages] of seen) {
		console.log(`${kind}: ${messages.size} distinct`);
		if (!kind.startsWith('Fatal') && !kind.startsWith('Parse')) continue;
		failed++;
		for (const message of messages) console.log(`  ${message.slice(0, 250)}`);
	}
} catch (e) {
	failed++;
	console.log(`stack\tfail\t${String(e).slice(0, 600)}`);
} finally {
	await dc(process.env.ANACHRON_JOOMLA_KEEP ? ['stop'] : ['down', '-v', '--remove-orphans']);
}
process.exitCode = failed > 0 ? 1 : 0;
