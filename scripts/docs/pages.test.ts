import { describe, expect, it } from 'bun:test';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
	ancestors,
	checkPages,
	contentsOf,
	headingIds,
	pageHref,
	pageOf,
	readmeHeader,
	redirectStub,
	redirectStubs,
	resolveLink,
	rootPrefix,
	titleOf,
	walkDocs
} from './pages';

const REPO = 'https://github.com/drupflare/anachron';

describe('page names', () => {
	it('publishes README.md as index and the report beside the docs', () => {
		expect(pageOf('README.md')).toBe('index');
		expect(pageOf('TECHNICAL_REPORT.md')).toBe('technical-report');
		expect(pageOf('docs/claims.md')).toBe('claims');
		expect(pageOf('docs/a/b.md')).toBe('a/b');
	});

	it('walks docs/ without its README and adds the report', () => {
		const root = mkdtempSync(join(tmpdir(), 'anachron-docs-'));
		try {
			mkdirSync(join(root, 'docs/sub'), { recursive: true });
			for (const file of ['README.md', 'one.md', 'sub/two.md', 'logo.png'])
				writeFileSync(join(root, 'docs', file), '# x\n');
			expect(walkDocs(root)).toEqual(['one', 'sub/two', 'technical-report']);
		} finally {
			rmSync(root, { recursive: true, force: true });
		}
	});

	it('relates pages by relative path', () => {
		expect(pageHref('index', 'claims')).toBe('claims.html');
		expect(pageHref('a/b', 'claims')).toBe('../claims.html');
		expect(rootPrefix('claims')).toBe('');
		expect(rootPrefix('a/b')).toBe('../');
	});

	it('requires an index page for every folder', () => {
		expect(ancestors('a/b/c')).toEqual(['a/index', 'a/b/index']);
		expect(() => checkPages(['a/b'])).toThrow('docs/a/index.md does not exist');
		expect(() => checkPages(['a/index', 'a/b'])).not.toThrow();
	});

	it('takes the title from the first level-one heading', () => {
		expect(titleOf('text\n# Claims\n## Runs\n', 'claims')).toBe('Claims');
		expect(() => titleOf('## Runs\n', 'claims')).toThrow('docs/claims.md has no # title');
	});
});

describe('link resolution', () => {
	const docs = ['caveats', 'claims', 'technical-report'];
	const root = new URL('../..', import.meta.url).pathname;
	const resolve = (from: string, href: string) =>
		resolveLink(from, href, docs, root, REPO, 'master');

	it('leaves URLs, anchors and absolute paths alone', () => {
		expect(resolve('docs/claims.md', 'https://example.com/x')).toBe('https://example.com/x');
		expect(resolve('docs/claims.md', '#runs')).toBe('#runs');
		expect(resolve('docs/claims.md', '/x')).toBe('/x');
	});

	it('turns a link to a docs page into a site link and keeps the hash', () => {
		expect(resolve('docs/claims.md', 'caveats.md#escaped-output')).toBe(
			'caveats.html#escaped-output'
		);
		expect(resolve('README.md', 'docs/claims.md')).toBe('claims.html');
	});

	it('maps the README and the report to their pages', () => {
		expect(resolve('docs/claims.md', '../README.md')).toBe('index.html');
		expect(resolve('docs/claims.md', '../TECHNICAL_REPORT.md#limits')).toBe(
			'technical-report.html#limits'
		);
		expect(resolve('README.md', 'TECHNICAL_REPORT.md')).toBe('technical-report.html');
	});

	it('sends any other path to the repository', () => {
		expect(resolve('README.md', 'LICENSE')).toBe(`${REPO}/blob/master/LICENSE`);
		expect(resolve('README.md', 'docs/README.md')).toBe(`${REPO}/blob/master/docs/README.md`);
		expect(resolve('docs/claims.md', '../src/Php')).toBe(`${REPO}/tree/master/src/Php`);
	});
});

describe('headings', () => {
	it('numbers repeated headings and skips code fences', () => {
		const markdown = '# T\n## Runs\n```sh\n# not a heading\n```\n## Runs\n## `Code` Here\n';
		expect([...headingIds(markdown)]).toEqual(['t', 'runs', 'runs-1', 'code-here']);
	});

	it('lists level-two headings once there are two', () => {
		const one = '<h2 id="a">A</h2><p>x</p>';
		const two = `${one}<h2 id="b">B</h2>`;
		expect(contentsOf(one)).toBe(one);
		const toc = contentsOf(two);
		expect(toc).toContain('<a href="#a">A</a>');
		expect(toc.indexOf('class="toc"')).toBeLessThan(toc.indexOf('<h2 id="a">'));
	});
});

describe('redirect pages', () => {
	const move = { to: 'delivery', anchors: {} };

	it('refreshes to the new page and names it canonical', () => {
		const html = redirectStub('old', move, 'Delivery Tools');
		expect(html).toContain('<meta http-equiv="refresh" content="0; url=delivery.html">');
		expect(html).toContain('<meta name="robots" content="noindex">');
		expect(html).toContain('https://drupflare.github.io/anachron/delivery.html');
	});

	it('sends a moved heading to the page that holds it', () => {
		const html = redirectStub('old', { to: 'delivery', anchors: { x: 'typescript' } }, 'T');
		expect(html).toContain('"x":"typescript.html"');
	});

	it('writes one stub per old page', () => {
		const stubs = redirectStubs({ old: move }, { delivery: 'Delivery Tools' });
		expect([...stubs.keys()]).toEqual(['old.html']);
		expect(redirectStubs({}, {}).size).toBe(0);
	});
});

describe('README header', () => {
	it('reads a centered div', () => {
		const readme = [
			'<div align="center">',
			'<h1>anachron</h1>',
			'<p>Runs old code</p>',
			'<img src="https://img.shields.io/x" alt="x">',
			'</div>',
			'',
			'## Body',
			''
		].join('\n');
		const { header, tagline, badges } = readmeHeader(readme);
		expect(tagline).toBe('Runs old code');
		expect(badges).toEqual(['<img src="https://img.shields.io/x" alt="x">']);
		expect(readme.slice(header.length)).toBe('## Body\n');
	});

	it('reads a title, a quoted tagline and badge links', () => {
		const readme = '# anachron\n\n> Runs old code\n\n[![Build](b.svg)](ci.yml)\n\n## Body\n';
		const { header, tagline, badges } = readmeHeader(readme);
		expect(tagline).toBe('Runs old code');
		expect(badges).toEqual(['<a href="ci.yml"><img src="b.svg" alt="Build"></a>']);
		expect(readme.slice(header.length)).toBe('## Body\n');
	});
});
