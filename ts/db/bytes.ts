import {
	type ConvertOptions,
	type ConvertResult,
	convertDump,
	decodeMysqlString,
	readQuoted
} from './convert.js';
import { ConvertError } from './errors.js';

/** The decoder for each charset a dump can declare. MySQL's latin1 is cp1252 in practice. */
const DECODERS: Record<string, ConstructorParameters<typeof TextDecoder>[0]> = {
	utf8: 'utf-8',
	utf8mb3: 'utf-8',
	utf8mb4: 'utf-8',
	latin1: 'windows-1252'
};

const refuse = (message: string): ConvertError =>
	new ConvertError('UnsupportedFeature', message, { stage: 'transform' });

/** One char per byte, so quote boundaries and ASCII markers read the same whatever the charset. */
function bytesToLatin1(bytes: Uint8Array): string {
	let out = '';
	for (let i = 0; i < bytes.length; i += 8192) {
		out += String.fromCharCode(...bytes.subarray(i, i + 8192));
	}
	return out;
}

/**
 * Replaces each `_binary '...'` literal with its bytes as hex, while the dump is still bytes.
 *
 * Decoding a latin1 dump first would turn a byte such as 0xFF into the UTF-8 of U+00FF, and the
 * value would no longer be the bytes it was. Comments are copied through so a quote inside one is
 * not read as a literal.
 */
function hexBinaryLiterals(raw: string): string {
	let out = '';
	let i = 0;
	while (i < raw.length) {
		const ch = raw[i] as string;
		if ((ch === '-' && raw[i + 1] === '-') || ch === '#') {
			const end = raw.indexOf('\n', i);
			const stop = end === -1 ? raw.length : end;
			out += raw.slice(i, stop);
			i = stop;
			continue;
		}
		if (ch === '/' && raw[i + 1] === '*' && raw[i + 2] !== '!') {
			const end = raw.indexOf('*/', i + 2);
			const stop = end === -1 ? raw.length : end + 2;
			out += raw.slice(i, stop);
			i = stop;
			continue;
		}
		if (ch === "'" || ch === '"' || ch === '`') {
			const { text, end } = readQuoted(raw, i, ch, ch !== '`');
			out += text;
			i = end;
			continue;
		}
		const introducer = /^_binary\s*/i.exec(raw.slice(i, i + 32));
		const quote = i + (introducer?.[0].length ?? 0);
		if (
			introducer !== null &&
			(i === 0 || !/\w/.test(raw[i - 1] as string)) &&
			raw[quote] === "'"
		) {
			const literal = readQuoted(raw, quote, "'", true);
			if (literal.closed) {
				const bytes = decodeMysqlString(literal.text.slice(1, -1));
				out +=
					bytes === ''
						? "''"
						: `0x${[...bytes].map((c) => (c.charCodeAt(0) & 0xff).toString(16).padStart(2, '0')).join('')}`;
				i = literal.end;
				continue;
			}
		}
		out += ch;
		i++;
	}
	return out;
}

/**
 * Converts a dump given as bytes, decoding it by the charset it declares.
 *
 * The declared charset is read from `SET NAMES`, `character_set_client` or PostgreSQL's
 * `client_encoding`. A dump that declares none must be UTF-8. Bytes the charset cannot decode are
 * refused, not written as U+FFFD.
 *
 * A latin1 dump is refused when a serialized PHP string shares a line with non-ASCII text. Its
 * `s:N:` length counts bytes, and transcoding to UTF-8 changes that count, so the value would be
 * written with a length that is wrong.
 */
export function convertDumpBytes(bytes: Uint8Array, opts: ConvertOptions): ConvertResult {
	const raw = bytesToLatin1(bytes);
	const declared = /\bSET\s+(?:NAMES|character_set_client\s*=|client_encoding\s*=)\s*'?(\w+)/i
		.exec(raw)?.[1]
		?.toLowerCase();
	const label = declared === undefined ? 'utf-8' : DECODERS[declared];
	if (label === undefined) {
		throw refuse(
			`the dump declares the charset ${declared}, which this converter cannot decode`
		);
	}

	const source = opts.from === 'mysql' ? hexBinaryLiterals(raw) : raw;
	let text: string;
	try {
		text = new TextDecoder(label, { fatal: true, ignoreBOM: true }).decode(
			Uint8Array.from(source, (c) => c.charCodeAt(0))
		);
	} catch {
		const charset = label === 'utf-8' ? 'UTF-8' : label;
		throw refuse(
			`the dump declares ${declared ?? 'no charset'} but holds bytes that are not valid ${charset}; ` +
				'writing them would put U+FFFD in the output'
		);
	}

	if (label !== 'utf-8') {
		for (const line of text.split('\n')) {
			if (/s:\d+:\\?"/.test(line) && /[^\x00-\x7f]/.test(line)) {
				throw refuse(
					'a serialized PHP string shares a line with non-ASCII text in a dump that is not UTF-8; ' +
						'transcoding changes the byte count its s:N: length records, so the dump is refused'
				);
			}
		}
	}

	return convertDump(text, opts);
}
