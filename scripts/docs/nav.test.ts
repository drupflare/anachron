import { describe, expect, it } from 'bun:test';
import {
	checkNav,
	itemHref,
	loadNav,
	navItems,
	navMenus,
	pagerHtml,
	sidebarHtml,
	type Manifest
} from './nav';
import { walkDocs } from './pages';

const root = new URL('../..', import.meta.url).pathname;

const manifest: Manifest = {
	groups: [
		{
			title: 'One',
			pages: [
				{ title: 'Overview', path: 'README.md', description: 'Start.' },
				{ title: 'Claims', path: 'docs/claims.md', menu: 'Use', description: 'Claims.' }
			],
			sections: [
				{
					title: 'Deep',
					pages: [{ title: 'Report', path: 'TECHNICAL_REPORT.md', description: 'Facts.' }]
				}
			]
		},
		{
			title: 'Code',
			pages: [
				{ title: 'API', path: 'api', menu: 'Reference', description: 'Types.' },
				{ title: 'Source', url: 'https://example.com/s', description: 'Code.' }
			]
		}
	]
};
const items = navItems(manifest);

describe('the manifest and the pages', () => {
	it('lists every page the generator walks, and no other', () => {
		expect(() => checkNav(navItems(loadNav(root)), walkDocs(root))).not.toThrow();
	});

	it('flattens in reading order and tells pages, references and links apart', () => {
		expect(items.map((item) => [item.kind, item.name])).toEqual([
			['page', 'index'],
			['page', 'claims'],
			['page', 'technical-report'],
			['reference', 'api'],
			['external', undefined]
		]);
		expect(items[2]?.section).toBe('Deep');
	});

	it('accepts a manifest that matches', () => {
		expect(() => checkNav(items, ['claims', 'technical-report'])).not.toThrow();
	});

	it('names a page that exists but is not listed', () => {
		expect(() => checkNav(items, ['claims', 'delivery', 'technical-report'])).toThrow(
			'docs/delivery.md is not listed in docs/nav.json'
		);
	});

	it('names a listed page that does not exist', () => {
		expect(() => checkNav(items, ['technical-report'])).toThrow(
			'docs/nav.json lists docs/claims.md, which does not exist'
		);
	});

	it('rejects a duplicate, a missing description and a link that is not https', () => {
		const bad = navItems({
			groups: [
				{
					title: 'G',
					pages: [
						{ title: 'A', path: 'docs/claims.md', description: 'x' },
						{ title: 'B', path: 'docs/claims.md', description: '' },
						{ title: 'C', url: 'http://example.com', description: 'x' }
					]
				}
			]
		});
		const thrown = () => checkNav(bad, ['claims', 'technical-report']);
		expect(thrown).toThrow('lists claims more than once');
		expect(thrown).toThrow('"B" has no description');
		expect(thrown).toThrow('which is not https');
	});

	it('rejects an entry with neither a path nor a url', () => {
		expect(() =>
			navItems({ groups: [{ title: 'G', pages: [{ title: 'A', description: 'x' }] }] })
		).toThrow('has neither path nor url');
	});
});

describe('navigation html', () => {
	it('points references and pages from the current page', () => {
		expect(itemHref(items[3]!, 'claims')).toBe('api/index.html');
		expect(itemHref(items[3]!, 'a/b')).toBe('../api/index.html');
		expect(itemHref(items[1]!, 'index')).toBe('claims.html');
		expect(itemHref(items[4]!, 'index')).toBe('https://example.com/s');
	});

	it('groups header menus by label', () => {
		expect(navMenus(items).map((menu) => menu.label)).toEqual(['Use', 'Reference']);
	});

	it('marks one current link and opens only its group', () => {
		const html = sidebarHtml(items, 'claims');
		expect(html.match(/aria-current="page"/g)).toHaveLength(1);
		expect(html.match(/<details class="docs-group" open>/g)).toHaveLength(1);
	});

	it('links the previous and next page and skips references', () => {
		const html = pagerHtml(items, 'claims');
		expect(html).toContain('href="index.html"');
		expect(html).toContain('href="technical-report.html"');
		expect(pagerHtml(items, 'technical-report')).not.toContain('docs-pager-next');
		expect(pagerHtml(items, 'missing')).toBe('');
	});
});
