// Joomla compatibility rows: install, anon, auth, admin and form per extension, with anachron
// loaded from the site's libraries/bootstrap.php (off = file without the line, on = with it).
// Brings the anachron-joomla compose project up when it is not running.
// Usage: bun scripts/joomla/rows.ts [--out <dir>] [--third-party]
// Default runs the local com_legacydemo fixture only. --third-party adds the pinned GitHub rows.
// --on-only skips the arm without anachron, which nothing gates on.
// Exit 1 when a row in EXPECTED_PASS fails; every other row only reports.
// CMS_VERSION picks the image; a 3.x version runs j3.ts instead, since its installer and CLI differ.

import {
	cpSync,
	mkdirSync,
	mkdtempSync,
	readdirSync,
	readFileSync,
	rmSync,
	writeFileSync
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { fetchPinned, SOURCES } from './sources';

const here = dirname(fileURLToPath(import.meta.url));
const repoRoot = resolve(here, '../..');
const compose = join(here, 'compose.yml');
// another project name starts a fresh site beside an existing one
const PROJECT = process.env.ANACHRON_JOOMLA_PROJECT ?? 'anachron-joomla';
const JOOMLA = `${PROJECT}-joomla-1`;
const DB = `${PROJECT}-db-1`;
const PORT = process.env.ANACHRON_JOOMLA_PORT ?? '8912';
const BASE = `http://localhost:${PORT}`;
const DB_PASSWORD = 'anachron-joomla-local';
const ADMIN_USER = 'admin';
const ADMIN_PASSWORD = 'anachron-admin-local-1';
const PHP_LINE = /PHP (Fatal error|Warning|Notice|Deprecated):\s+(.*?) in (\S+) on line (\d+)/;

const outArg = process.argv.indexOf('--out');
const outDir = resolve(
	outArg >= 0 ? (process.argv[outArg + 1] ?? '') : join(tmpdir(), 'anachron-joomla-rows')
);
mkdirSync(join(outDir, 'zips'), { recursive: true });

type Arm = 'anachron-off' | 'anachron-on';
type StepName = 'install' | 'anon' | 'auth' | 'admin' | 'form';

type Hit = { level: string; message: string; file: string; line: number };
type Ext = { id: string; source: keyof typeof SOURCES | 'local'; front: string; admin: string };
type FormStep = { status: number; saved: boolean; firstBad?: Hit; warnings: number; pass: boolean };
type Step = {
	status: number;
	loggedIn?: boolean;
	firstBad?: Hit;
	bodyError?: string;
	warnings: number;
	pass: boolean;
};
type Row = {
	extension: string;
	arm: string;
	install: { ok: boolean; message?: string; file?: string; line?: number; php?: Hit };
	anon: Step;
	auth: Step;
	admin: Step;
	form: FormStep | 'not attempted';
};

const withThirdParty = process.argv.includes('--third-party');
const LOCAL = join(repoRoot, 'tests/fixtures/joomla/com_legacydemo');

const THIRD_PARTY: Ext[] = [
	{
		id: 'com_jea',
		source: 'jea',
		front: 'index.php?option=com_jea',
		admin: 'administrator/index.php?option=com_jea'
	},
	{
		id: 'com_testimonials',
		source: 'testimonials',
		front: 'index.php?option=com_testimonials',
		admin: 'administrator/index.php?option=com_testimonials'
	},
	{
		id: 'com_weblinks',
		source: 'weblinks',
		front: 'index.php?option=com_weblinks',
		admin: 'administrator/index.php?option=com_weblinks'
	},
	// last: a failed k2 install leaves its plugins enabled for every later page
	{
		id: 'com_k2',
		source: 'k2',
		front: 'index.php?option=com_k2&view=itemlist',
		admin: 'administrator/index.php?option=com_k2'
	}
];

// joomla 4.4 gives these two the home item's view, and the weblinks toolbar needs joomla 5
const NEEDS_JOOMLA_5 = ['com_testimonials', 'com_weblinks'];
const major = Number((process.env.CMS_VERSION ?? '6').split('.')[0]);

// Rows that must pass on the anachron-on arm. The exit code depends on these alone.
const EXPECTED_PASS: Array<{ extension: string; arm: Arm; step: StepName }> = [
	...(['install', 'anon', 'auth', 'admin', 'form'] as const).map((step) => ({
		extension: 'com_legacydemo',
		arm: 'anachron-on' as const,
		step
	})),
	...(withThirdParty ? THIRD_PARTY : [])
		.filter((ext) => major >= 5 || !NEEDS_JOOMLA_5.includes(ext.id))
		.flatMap((ext) =>
			(['install', 'anon', 'auth', 'admin'] as const).map((step) => ({
				extension: ext.id,
				arm: 'anachron-on' as const,
				step
			}))
		)
];

const EXTENSIONS: Ext[] = [
	{
		id: 'com_legacydemo',
		source: 'local',
		// joomla 4.4 takes the view of the home menu item for a url that names none
		front: 'index.php?option=com_legacydemo&view=legacydemo',
		admin: 'administrator/index.php?option=com_legacydemo'
	},
	...(withThirdParty ? THIRD_PARTY : [])
];

async function run(cmd: string[], cwd?: string): Promise<{ code: number; out: string }> {
	const p = Bun.spawn(cmd, { stdout: 'pipe', stderr: 'pipe', cwd, env: process.env });
	const [out, err] = await Promise.all([
		new Response(p.stdout).text(),
		new Response(p.stderr).text()
	]);
	return { code: await p.exited, out: out + err };
}

async function mustRun(cmd: string[], cwd?: string): Promise<void> {
	const r = await run(cmd, cwd);
	if (r.code !== 0) throw new Error(`${cmd.join(' ')} failed: ${r.out.trim()}`);
}

// the weblinks source is a package tree; lay out the component the way its manifest expects
function stageWeblinks(j4: string): string {
	const dest = join(outDir, 'stage-com_weblinks');
	rmSync(dest, { recursive: true, force: true });
	for (const dir of ['components', 'administrator/components', 'api/components', 'media']) {
		mkdirSync(join(dest, dir), { recursive: true });
	}
	const subs: Record<string, string> = {
		FRONTEND_COMPONENT_FILES: 'components/com_weblinks',
		BACKEND_COMPONENT_FILES: 'administrator/components/com_weblinks',
		API_COMPONENT_FILES: 'api/components/com_weblinks',
		MEDIA_FILES: 'media/com_weblinks'
	};
	for (const sub of Object.values(subs)) {
		cpSync(join(j4, sub), join(dest, sub), { recursive: true });
	}
	// the source manifest still carries build placeholders; the file lists are the staged entries
	const listing = (dir: string): string =>
		readdirSync(dir, { withFileTypes: true })
			.map((e) =>
				e.isDirectory() ? `<folder>${e.name}</folder>` : `<filename>${e.name}</filename>`
			)
			.join('\n');
	let manifest = readFileSync(
		join(j4, 'administrator/components/com_weblinks/weblinks.xml'),
		'utf8'
	)
		.replaceAll('##VERSION##', '3.6.0')
		.replaceAll('##DATE##', '2026-12-26')
		.replaceAll('##YEAR##', '2026');
	for (const [name, sub] of Object.entries(subs)) {
		manifest = manifest.replace(`##${name}##`, listing(join(dest, sub)));
	}
	manifest = manifest.replace(/##(FRONTEND|BACKEND)_LANGUAGE_FILES##/g, '');
	writeFileSync(join(dest, 'weblinks.xml'), manifest);
	return dest;
}

const php = (args: string[]) =>
	run([
		'docker',
		'exec',
		'-u',
		'www-data',
		JOOMLA,
		'php',
		'/var/www/html/cli/joomla.php',
		'--no-interaction',
		...args
	]);

async function sql(query: string): Promise<string> {
	const r = await run([
		'docker',
		'exec',
		'-e',
		`MYSQL_PWD=${DB_PASSWORD}`,
		DB,
		'mariadb',
		'-N',
		'-B',
		'-ujoomla',
		'joomla',
		'-e',
		query
	]);
	return r.out.trim();
}

async function phpHits(since: string): Promise<Hit[]> {
	const r = await run(['docker', 'logs', '--since', since, JOOMLA]);
	return r.out.split('\n').flatMap((line) => {
		const m = PHP_LINE.exec(line);
		return m
			? [{ level: m[1] ?? '', message: m[2] ?? '', file: m[3] ?? '', line: Number(m[4]) }]
			: [];
	});
}

const worst = (hits: Hit[]): Hit | undefined =>
	hits.find((h) => h.level === 'Fatal error') ?? hits.find((h) => h.level === 'Warning');

async function http(jar: string, url: string, form?: Record<string, string>) {
	const args = [
		'curl',
		'-sS',
		'-c',
		jar,
		'-b',
		jar,
		'-o',
		'-',
		'-w',
		'\n%{http_code}\n%{redirect_url}'
	];
	if (form) {
		for (const [k, v] of Object.entries(form)) args.push('--data-urlencode', `${k}=${v}`);
	} else {
		args.push('-L');
	}
	const { out } = await run([...args, url]);
	const lines = out.split('\n');
	const location = lines.pop() ?? '';
	const code = Number(lines.pop());
	return { code, body: lines.join('\n'), location };
}

const tokenOf = (html: string): string =>
	/name="([a-f0-9]{32})" value="1"/.exec(html)?.[1] ?? 'token';

function installFailure(out: string): { message?: string; file?: string; line?: number } {
	const at = /at (\S+\.php):(\d+)/.exec(out) ?? /In (\S+\.php) line (\d+)/.exec(out);
	const lines = out.split('\n').map((s) => s.trim());
	// joomla's own reason, when it logged one
	const logged = lines.filter((s) => s.startsWith('[jerror]')).join(' | ');
	const message =
		logged.slice(0, 400) ||
		lines.find((s) => /not found|Exception|Error|Fatal/i.test(s) && !/^\[?(OK|INFO)/.test(s));
	return { message, file: at?.[1], line: at ? Number(at[2]) : undefined };
}

// joomla catches exceptions into the page, so the text is the only trace of them
function bodyHint(body: string): string | undefined {
	return body
		.replace(/<[^>]*>/g, '\n')
		.split('\n')
		.map((s) => s.trim())
		.find(
			(s) =>
				s.length > 0 &&
				s.length < 400 &&
				/must be|not found|Call to|Undefined|Exception|Argument #|Class "|Uncaught|Fatal/.test(
					s
				) &&
				!s.startsWith('{') &&
				!s.includes('JavaScript')
		);
}

function step(status: number, hits: Hit[], body: string, loggedIn?: boolean): Step {
	const bad = worst(hits);
	const warnings = hits.filter((h) => h.level !== 'Fatal error').length;
	const bodyError = status === 200 ? undefined : bodyHint(body);
	return {
		status,
		loggedIn,
		firstBad: bad,
		bodyError,
		warnings,
		pass: status === 200 && !bad && loggedIn !== false && complete(body)
	};
}

// a 200 with a cut-off body is a failed render, so every page must end in the closing html tag
const complete = (body: string): boolean => /<\/html>\s*$/.test(body);

// the fixture form posts a row and the list must show it back
async function formStep(jar: string, t: string): Promise<FormStep> {
	// the sef route answers these paths without a redirect, so a post keeps its method
	const page = await http(jar, `${BASE}/index.php/component/legacydemo?view=form`);
	const title = `legacydemo-${Date.now()}`;
	const post = await http(jar, `${BASE}/index.php/component/legacydemo?task=save`, { title });
	const list = await http(jar, `${BASE}/index.php/component/legacydemo?view=legacydemo`);
	const hits = await phpHits(t);
	const bad = worst(hits);
	const saved = post.code === 303 && post.location !== '' && list.body.includes(title);
	const pageOk = page.code === 200 && complete(page.body) && page.body.includes('name="title"');
	return {
		status: page.code,
		saved,
		firstBad: bad,
		warnings: hits.filter((h) => h.level !== 'Fatal error').length,
		pass: pageOk && saved && list.code === 200 && complete(list.body) && !bad
	};
}

async function row(ext: Ext, arm: Arm, zipDir: string): Promise<Row> {
	const zipPath = join(outDir, 'zips', `${ext.id}-${arm}.zip`);
	rmSync(zipPath, { force: true });
	// the anachron arm installs the rewritten copy, as an install path would
	let staged = zipDir;
	if (arm === 'anachron-on') {
		staged = join(outDir, `rewritten-${ext.id}`);
		rmSync(staged, { recursive: true, force: true });
		await mustRun([
			'php',
			join(repoRoot, 'bin/rewrite-syntax.php'),
			zipDir,
			staged,
			'--joomla'
		]);
	}
	await mustRun(['zip', '-qr', zipPath, '.'], staged);

	const installed = await sql(
		`select extension_id from joom_extensions where element='${ext.id}' and type='component'`
	);
	if (installed) await php(['extension:remove', installed]);

	const sinceInstall = new Date().toISOString();
	await mustRun(['docker', 'cp', zipPath, `${JOOMLA}:/tmp/${ext.id}.zip`]);
	const inst = await php(['extension:install', `--path=/tmp/${ext.id}.zip`]);
	const installOk = inst.code === 0 && /installed successfully/.test(inst.out);
	await settle();
	const install = {
		ok: installOk,
		...(installOk ? {} : installFailure(inst.out)),
		php: worst(await phpHits(sinceInstall))
	};

	const jarFront = join(outDir, `jar-${ext.id}-${arm}-front.txt`);
	const jarAdmin = join(outDir, `jar-${ext.id}-${arm}-admin.txt`);
	rmSync(jarFront, { force: true });
	rmSync(jarAdmin, { force: true });

	const since = () => new Date().toISOString();

	let t = since();
	const anon = await http(jarFront, `${BASE}/${ext.front}`);
	const anonStep = step(anon.code, await phpHits(t), anon.body);

	t = since();
	const loginPage = await http(jarFront, `${BASE}/index.php?option=com_users&view=login`);
	const login = await http(jarFront, `${BASE}/index.php?option=com_users&task=user.login`, {
		username: ADMIN_USER,
		password: ADMIN_PASSWORD,
		[tokenOf(loginPage.body)]: '1',
		return: ''
	});
	const frontLoggedIn = login.location !== '' && !login.location.includes('view=login');
	const authPage = await http(jarFront, `${BASE}/${ext.front}`);
	const authStep = step(authPage.code, await phpHits(t), authPage.body, frontLoggedIn);

	const form: FormStep | 'not attempted' =
		ext.id === 'com_legacydemo' ? await formStep(jarFront, since()) : 'not attempted';

	t = since();
	const adminPage = await http(jarAdmin, `${BASE}/administrator/index.php`);
	await http(jarAdmin, `${BASE}/administrator/index.php`, {
		option: 'com_login',
		task: 'login',
		username: ADMIN_USER,
		passwd: ADMIN_PASSWORD,
		[tokenOf(adminPage.body)]: '1',
		return: ''
	});
	const list = await http(jarAdmin, `${BASE}/${ext.admin}`);
	const adminStep = step(
		list.code,
		await phpHits(t),
		list.body,
		list.body.includes('task=logout')
	);

	// the page body of a failed render is the only trace of an exception joomla caught
	for (const [name, res] of [
		['anon', anon],
		['auth', authPage],
		['admin', list]
	] as const) {
		if (res.code !== 200)
			writeFileSync(join(outDir, `body-${ext.id}-${arm}-${name}.html`), res.body);
	}

	return {
		extension: ext.id,
		arm,
		install,
		anon: anonStep,
		auth: authStep,
		admin: adminStep,
		form
	};
}

// the site's own boot file loads anachron; the base copy is kept so the off arm is exact
const BOOT = '/var/www/html/libraries/bootstrap.php';
const BOOT_BASE = `${BOOT}.anachron-base`;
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

// the command-line installer prints only that it failed; joomla logs why
const LOGGER = String.raw`
\Joomla\CMS\Log\Log::addLogger(
    ['logger' => 'callback', 'callback' => static function ($entry): void {
        if (PHP_SAPI === 'cli') {
            echo '[jerror] ' . $entry->message . "\n";
        }
    }],
    \Joomla\CMS\Log\Log::ALL,
    ['jerror']
);
`;

async function setAnachron(on: boolean, scratch: string) {
	const snippet = join(scratch, 'anachron-snippet.php');
	writeFileSync(snippet, (on ? LOADER : '') + LOGGER);
	await mustRun(['docker', 'cp', snippet, `${JOOMLA}:/tmp/anachron-snippet.php`]);
	await mustRun([
		'docker',
		'exec',
		JOOMLA,
		'sh',
		'-c',
		`test -f ${BOOT_BASE} || cp ${BOOT} ${BOOT_BASE}`
	]);
	const source = `cat ${BOOT_BASE} /tmp/anachron-snippet.php`;
	await mustRun(['docker', 'exec', JOOMLA, 'sh', '-c', `${source} > ${BOOT}`]);
	await mustRun(['docker', 'exec', JOOMLA, 'chown', 'www-data:www-data', BOOT]);
	await settle();
}

// opcache revalidates a file at most every 2 s (opcache.revalidate_freq), so a rewritten file serves stale code until then
const settle = () => Bun.sleep(3000);

// brings the project up when it is not running, then waits for the front page to answer
// joomla publishes no php 8.5 image for 4 and 5, so one is built with the release rewritten
async function buildImage() {
	const version = process.env.CMS_VERSION ?? '';
	const image = `anachron-joomla:${version}-php8.5`;
	await mustRun([
		'docker',
		'build',
		'-q',
		'--build-arg',
		`CMS_VERSION=${version}`,
		'--build-arg',
		// the newest php each release has an official image for
		`RELEASE_PHP=${major === 4 ? '8.2' : '8.3'}`,
		'-t',
		image,
		'-f',
		join(here, 'Dockerfile.php85'),
		repoRoot
	]);
	process.env.ANACHRON_JOOMLA_IMAGE = image;
}

async function ensureUp() {
	if (major < 6 && process.env.JOOMLA_PHP === '8.5') await buildImage();
	const state = await run(['docker', 'inspect', '-f', '{{.State.Running}}', JOOMLA]);
	if (state.code !== 0 || state.out.trim() !== 'true') {
		await mustRun(['docker', 'compose', '-p', PROJECT, '-f', compose, 'up', '-d']);
	}
	for (let i = 0; i < 90; i++) {
		const probe = await run([
			'curl',
			'-s',
			'-o',
			'/dev/null',
			'-w',
			'%{http_code}',
			`${BASE}/`
		]);
		if (probe.out.trim() === '200') return;
		await Bun.sleep(2000);
	}
	throw new Error(`${BASE} did not answer 200 within 180 s`);
}

function passOf(r: Row, step: StepName): boolean {
	if (step === 'install') return r.install.ok;
	const s = r[step];
	return s !== 'not attempted' && s.pass;
}

async function main() {
	await ensureUp();
	const root = mkdtempSync(join(tmpdir(), 'anachron-joomla-src-'));
	const zipDirs: Record<string, string> = { local: LOCAL };
	for (const ext of EXTENSIONS) {
		if (ext.source === 'local' || ext.source in zipDirs) continue;
		const dir = await fetchPinned(ext.source, root);
		zipDirs[ext.source] = ext.source === 'weblinks' ? stageWeblinks(dir) : dir;
	}

	const bootstrapPresent =
		(await run(['docker', 'exec', JOOMLA, 'test', '-f', '/anachron/src/Joomla/bootstrap.php']))
			.code === 0;
	const joomla = (await run(['docker', 'exec', JOOMLA, 'printenv', 'JOOMLA_VERSION'])).out.trim();

	const rows: Row[] = [];
	// on first: a failed off install leaves its unrewritten tables, which CREATE IF NOT EXISTS keeps
	const arms: Arm[] = process.argv.includes('--on-only')
		? ['anachron-on']
		: ['anachron-on', 'anachron-off'];
	for (const arm of arms) {
		await setAnachron(arm === 'anachron-on', outDir);
		for (const ext of EXTENSIONS) {
			rows.push(await row(ext, arm, zipDirs[ext.source] ?? ''));
		}
	}

	const meta = {
		generated: new Date().toISOString(),
		joomla,
		bootstrapPresent,
		base: BASE,
		sources: SOURCES
	};
	writeFileSync(join(outDir, 'rows.json'), JSON.stringify({ meta, rows }, null, '\t') + '\n');
	console.log(JSON.stringify({ joomla, bootstrapPresent, base: BASE }));
	for (const r of rows) {
		const where = (s: Step) =>
			s.firstBad
				? `${s.firstBad.file}:${s.firstBad.line} ${s.firstBad.message}`
				: (s.bodyError ?? '-');
		console.log(
			`${r.extension} ${r.arm} install=${r.install.ok} anon=${r.anon.status}/${r.anon.pass} ` +
				`auth=${r.auth.status}/${r.auth.loggedIn}/${r.auth.pass} admin=${r.admin.status}/${r.admin.loggedIn}/${r.admin.pass} form=${r.form === 'not attempted' ? '-' : `${r.form.status}/${r.form.saved}/${r.form.pass}`}`
		);
		if (!r.install.ok) {
			console.log(
				`  install: ${r.install.file ?? '-'}:${r.install.line ?? '-'} ${r.install.message ?? ''}`
			);
		}
		if (!r.anon.pass) console.log(`  anon: ${where(r.anon)}`);
		if (!r.auth.pass) console.log(`  auth: ${where(r.auth)}`);
		if (!r.admin.pass) console.log(`  admin: ${where(r.admin)}`);
	}

	const failed = EXPECTED_PASS.filter((e) => {
		const r = rows.find((x) => x.extension === e.extension && x.arm === e.arm);
		return !r || !passOf(r, e.step);
	});
	for (const e of failed) console.log(`EXPECTED PASS FAILED: ${e.extension} ${e.arm} ${e.step}`);
	process.exitCode = failed.length > 0 ? 1 : 0;
}

if (process.env.CMS_VERSION?.startsWith('3.')) await import('./j3');
else await main();
