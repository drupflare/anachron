import { expect, test } from 'bun:test';
import { captureDay, reusableCapture } from './capture';

const pages = { 'admin /wp-admin/options-general.php': { status: 200, lines: ['12/27/2026'] } };

test('a capture is reused on the day it was taken', () => {
	const raw = JSON.stringify({ day: '2026-12-27', pages });
	expect(reusableCapture(raw, '2026-12-27')).toEqual(pages);
});

// the date format examples on the options page show the clock, so a cached baseline goes stale
test('a capture from another day is not reused', () => {
	const raw = JSON.stringify({ day: '2026-12-27', pages });
	expect(reusableCapture(raw, '2026-12-31')).toBeUndefined();
});

test('a capture written without a day is not reused', () => {
	expect(reusableCapture(JSON.stringify(pages), '2026-12-31')).toBeUndefined();
});

test('the day is the UTC date', () => {
	expect(captureDay(new Date('2026-12-31T23:59:59Z'))).toBe('2026-12-31');
});
