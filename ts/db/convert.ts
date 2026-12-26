import { ConvertError } from './errors.js';

export type Dialect = 'mysql' | 'sqlite' | 'pgsql';

/** A conversion refusal. `UnsupportedFeature` is the closest stable code for every one of these. */
const refuse = (message: string, statement?: string): ConvertError =>
	new ConvertError('UnsupportedFeature', message, {
		stage: 'transform',
		detail: statement === undefined ? undefined : { statement }
	});

const unterminated = (statement: string): ConvertError =>
	refuse(
		'an unterminated string or identifier; the statement cannot be read',
		preview(statement)
	);

export interface ConvertOptions {
	from: Dialect;
	to: Dialect;
	/**
	 * Emit one INSERT per row instead of carrying a multi-row VALUES list through.
	 *
	 * On by default into SQLite, because a Durable Object refuses statement text over 100,000
	 * characters and a mysqldump packs rows until it hits its own megabyte-scale limit.
	 */
	splitRows?: boolean;
	/** record an unconvertible statement and continue, instead of refusing the whole dump */
	skipUnsupported?: boolean;
	/**
	 * Refuse any statement wider than this many characters.
	 *
	 * Defaults to the Durable Object ceiling when converting INTO SQLite, and to no limit otherwise.
	 * Measured rather than assumed: converting a real Drupal 11 dump and loading it into a Durable
	 * Object fails with `SQLITE_TOOBIG` on `cache_container`, whose single row is far over the limit.
	 * Without this the converter emits a dump that looks complete, replays fine into a plain SQLite,
	 * and dies part-way through the destination that actually matters.
	 */
	maxStatementChars?: number;
}

/**
 * Statement text a Durable Object will accept.
 *
 * Not drangler's number: it is `drupflare/worker`'s measured platform limit, and the reason its
 * export emits cache bins as structure only. Encoded here as a ceiling rather than as a table list,
 * because the ceiling is the rule and which tables breach it is a property of the site.
 */
export const DO_STATEMENT_CHARS = 100_000;

export interface SkippedStatement {
	reason: string;
	/** the first 160 characters, so a report can name the statement without printing a dump */
	preview: string;
}

export interface ConvertResult {
	sql: string;
	statements: number;
	tables: string[];
	indexes: number;
	rows: number;
	skipped: SkippedStatement[];
	/** conversions that succeeded but do not round-trip; each says what changed */
	lossy: string[];
	/** the widest statement emitted, so a caller can see how close the dump came to the ceiling */
	maxStatementChars: number;
	/** rows refused for width, by table, with the widest one measured */
	overLimit: { table: string; rows: number; widest: number }[];
}

// #region lexing

type Token =
	| { kind: 'ident'; name: string }
	| { kind: 'string'; value: string; binary?: boolean }
	| { kind: 'hex'; hex: string }
	| { kind: 'text'; text: string };

const preview = (statement: string): string => statement.replace(/\s+/g, ' ').trim().slice(0, 160);

/**
 * Splits a dump into statements.
 *
 * Written as a scanner rather than a split on `;` because a Drupal dump is full of semicolons inside
 * string values -- serialized PHP, rendered HTML, `.htaccess` bodies -- and a naive split truncates
 * every one of those rows into invalid SQL that still parses far enough to look plausible.
 */
export function splitStatements(sql: string, backslashEscapes: boolean): string[] {
	const out: string[] = [];
	let current = '';
	let i = 0;
	// inside a `/*!NNNNN ... */` comment, whose body is SQL that mysqldump hides from older servers
	let versionedOpen = false;
	while (i < sql.length) {
		const ch = sql[i] as string;
		const next = sql[i + 1];

		if (ch === '-' && next === '-') {
			while (i < sql.length && sql[i] !== '\n') i++;
			continue;
		}
		if (ch === '#') {
			while (i < sql.length && sql[i] !== '\n') i++;
			continue;
		}
		if (ch === '/' && next === '*') {
			const versioned = /^\/\*!\d*/.exec(sql.slice(i, i + 12))?.[0];
			// a removed comment still separates, or the text around it could join into a new one
			current += ' ';
			if (versioned !== undefined) {
				versionedOpen = true;
				i += versioned.length;
				continue;
			}
			const end = sql.indexOf('*/', i + 2);
			i = end === -1 ? sql.length : end + 2;
			continue;
		}
		if (versionedOpen && ch === '*' && next === '/') {
			current += ' ';
			versionedOpen = false;
			i += 2;
			continue;
		}
		if (ch === "'" || ch === '"' || ch === '`') {
			const { text, end } = readQuoted(sql, i, ch, backslashEscapes);
			current += text;
			i = end;
			continue;
		}
		if (ch === ';') {
			if (current.trim() !== '') out.push(current.trim());
			current = '';
			i++;
			continue;
		}
		current += ch;
		i++;
	}
	if (current.trim() !== '') out.push(current.trim());
	return out;
}

/**
 * Reads one quoted run starting at `start`, returning it with its quotes, the index after it, and
 * whether the closing quote was found.
 */
export function readQuoted(
	sql: string,
	start: number,
	quote: string,
	backslashEscapes: boolean
): { text: string; end: number; closed: boolean } {
	let i = start + 1;
	let text = quote;
	while (i < sql.length) {
		const ch = sql[i] as string;
		if (backslashEscapes && quote !== '`' && ch === '\\' && i + 1 < sql.length) {
			text += ch + (sql[i + 1] as string);
			i += 2;
			continue;
		}
		if (ch === quote) {
			// a doubled quote is the quote character, in every dialect here
			if (sql[i + 1] === quote) {
				text += quote + quote;
				i += 2;
				continue;
			}
			return { text: text + quote, end: i + 1, closed: true };
		}
		text += ch;
		i++;
	}
	return { text, end: i, closed: false };
}

/**
 * Whether the quote at `at` reads backslash escapes in `from`.
 *
 * MySQL always does. SQLite never does, so `'a\'` is a value ending in a backslash. PostgreSQL
 * does only for an E-string, and a backquoted identifier never does.
 */
function escapesAt(text: string, at: number, quote: string, from: Dialect): boolean {
	if (quote === '`') return false;
	if (from === 'mysql') return true;
	if (from === 'sqlite') return false;
	return quote === "'" && /(?<!\w)[eE]$/.test(text.slice(Math.max(0, at - 2), at));
}

/** Splits one statement into identifiers, literals and everything else. */
export function tokenize(statement: string, from: Dialect): Token[] {
	const backslashEscapes = from === 'mysql';
	const identQuote = from === 'mysql' ? '`' : '"';
	const tokens: Token[] = [];
	let text = '';
	let i = 0;
	const flush = () => {
		if (text !== '') tokens.push({ kind: 'text', text });
		text = '';
	};
	while (i < statement.length) {
		const ch = statement[i] as string;
		if (ch === identQuote) {
			const { text: raw, end, closed } = readQuoted(statement, i, identQuote, false);
			if (!closed) throw unterminated(statement);
			flush();
			tokens.push({
				kind: 'ident',
				name: raw
					.slice(1, -1)
					.split(identQuote + identQuote)
					.join(identQuote)
			});
			i = end;
			continue;
		}
		// MySQL also reads a double-quoted run as a string; SQLite and PostgreSQL read it as an identifier
		if (ch === "'" || (ch === '"' && from === 'mysql')) {
			const { text: raw, end, closed } = readQuoted(statement, i, ch, backslashEscapes);
			if (!closed) throw unterminated(statement);
			// `_binary` marks bytes, not text, and only MySQL writes it
			const introducer = from === 'mysql' ? /(?<!\w)_binary\s*$/i.exec(text) : null;
			if (introducer !== null) text = text.slice(0, introducer.index);
			flush();
			const body = raw.slice(1, -1);
			const value =
				from === 'mysql' ? decodeMysqlString(body, ch) : body.split("''").join("'");
			tokens.push(
				introducer === null
					? { kind: 'string', value }
					: { kind: 'string', value, binary: true }
			);
			i = end;
			continue;
		}
		if (
			from === 'mysql' &&
			ch === '0' &&
			(statement[i + 1] === 'x' || statement[i + 1] === 'X')
		) {
			const match = /^0[xX]([0-9a-fA-F]*)/.exec(statement.slice(i));
			if (match?.[1] !== undefined && match[1].length > 0) {
				flush();
				tokens.push({ kind: 'hex', hex: match[1] });
				i += match[0].length;
				continue;
			}
		}
		if (from === 'sqlite' && (ch === 'x' || ch === 'X') && statement[i + 1] === "'") {
			const match = /^[xX]'([0-9a-fA-F]*)'/.exec(statement.slice(i));
			if (match?.[1] !== undefined) {
				flush();
				tokens.push({ kind: 'hex', hex: match[1] });
				i += match[0].length;
				continue;
			}
		}
		text += ch;
		i++;
	}
	flush();
	return tokens;
}

// #endregion

// #region literals

/** Applies MySQL's backslash escapes, so the value in hand is the value in the column. */
export function decodeMysqlString(raw: string, quote = "'"): string {
	let out = '';
	let i = 0;
	while (i < raw.length) {
		const ch = raw[i] as string;
		// only the quote that delimits the string is written twice
		if (ch === quote && raw[i + 1] === quote) {
			out += quote;
			i += 2;
			continue;
		}
		if (ch !== '\\') {
			out += ch;
			i++;
			continue;
		}
		const esc = raw[i + 1];
		i += 2;
		switch (esc) {
			case '0':
				out += '\0';
				break;
			case 'n':
				out += '\n';
				break;
			case 'r':
				out += '\r';
				break;
			case 't':
				out += '\t';
				break;
			case 'b':
				out += '\b';
				break;
			case 'Z':
				// ASCII 26, which MySQL escapes because Windows reads it as end-of-file
				out += '\x1a';
				break;
			case undefined:
				out += '\\';
				break;
			default:
				// \\ \' \" \% \_ and anything else: the character itself
				out += esc;
		}
	}
	return out;
}

const toHex = (bytes: Uint8Array): string =>
	[...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');

/** The UTF-8 bytes of a string as hex; a string is text, so its bytes are its encoding. */
const hexOf = (value: string): string => toHex(new TextEncoder().encode(value));

/**
 * A SQLite literal for one decoded value.
 *
 * A value carrying a NUL becomes `CAST(x'..' AS TEXT)`, because SQLite's parser ends a string literal
 * at the NUL and the rest of the row becomes syntax. That is the same refusal `dumpDatabase()` makes
 * in `drupflare/worker`, arrived at from the same property of the parser rather than copied.
 */
export function encodeSqliteString(value: string): string {
	if (value.includes('\0')) return `CAST(x'${hexOf(value)}' AS TEXT)`;
	return `'${value.split("'").join("''")}'`;
}

/**
 * A MySQL literal for one decoded value.
 *
 * The backslash is the whole reason this is not a pass-through: SQLite stores `\` as itself and MySQL
 * reads it as an escape, so a Windows path or a regex in a config row silently loses a character
 * unless it is doubled here.
 */
export function encodeMysqlString(value: string): string {
	let out = '';
	for (const ch of value) {
		if (ch === '\\') out += '\\\\';
		else if (ch === "'") out += "''";
		else if (ch === '\0') out += '\\0';
		else out += ch;
	}
	return `'${out}'`;
}

// #endregion

// #region schema

/** Keyword that starts a key item rather than a column definition. */
const KEY_ITEM =
	/^(PRIMARY\s+KEY|UNIQUE\s+(?:KEY|INDEX)|FULLTEXT\s+(?:KEY|INDEX)|SPATIAL\s+(?:KEY|INDEX)|KEY|INDEX|CONSTRAINT|FOREIGN\s+KEY|CHECK)\b/i;

const MYSQL_TYPE_MAP: readonly (readonly [RegExp, string])[] = [
	[/^(tiny|small|medium|big)?int\b/i, 'INTEGER'],
	[/^serial\b/i, 'INTEGER'],
	[/^bit\b/i, 'INTEGER'],
	[/^bool(ean)?\b/i, 'INTEGER'],
	[/^(decimal|numeric|fixed)\b/i, 'NUMERIC'],
	[/^(float|double|real)\b/i, 'REAL'],
	[/^(tiny|medium|long)?blob\b/i, 'BLOB'],
	[/^(var)?binary\b/i, 'BLOB'],
	[/^(tiny|medium|long)?text\b/i, 'TEXT'],
	[/^(var)?char\b/i, 'TEXT'],
	[/^(enum|set)\b/i, 'TEXT'],
	[/^json\b/i, 'TEXT'],
	[/^(date|datetime|timestamp|time|year)\b/i, 'TEXT']
];

/**
 * SQLite storage class to a MySQL column type.
 *
 * Every entry is a WIDENING, and each one is a bug the e2e lane caught by loading a converted dump
 * into a real MariaDB rather than by reading it:
 *
 * - `INTEGER` passed through unchanged means MySQL `INT`, which is 32 bits. SQLite's INTEGER is 64,
 *   so `9223372036854775807` was silently out of range -- caught only because the container runs
 *   `STRICT_TRANS_TABLES`; on a default install it would have been clamped and the dump would have
 *   "succeeded".
 * - `NUMERIC` passed through means `DECIMAL(10,0)`, whose scale is ZERO, so `1.5000` restores as
 *   `2`. SQLite carries no declared scale to copy, so the width here is a choice and is reported.
 * - `TEXT` and `BLOB` are widened to their LONG forms because SQLite has no length limit and MySQL's
 *   plain `TEXT` silently truncates at 65,535 bytes.
 */
const SQLITE_TYPE_MAP: Record<string, string> = {
	INTEGER: 'BIGINT',
	INT: 'BIGINT',
	REAL: 'DOUBLE',
	TEXT: 'LONGTEXT',
	BLOB: 'LONGBLOB',
	NUMERIC: 'DECIMAL(30,10)'
};

/** Whether a MySQL type needs a prefix length before it can take part in a key. */
const NEEDS_KEY_PREFIX = /^(LONG|MEDIUM|TINY)?(TEXT|BLOB)$/i;

/** what MySQL indexes of a LONGTEXT column; 191 is the utf8mb4-safe width Drupal itself uses */
const KEY_PREFIX = 191;

export function sqliteTypeToMysql(declared: string): { type: string; invented: boolean } {
	const bare = declared
		.trim()
		.toUpperCase()
		.replace(/\s*\(.*$/, '');
	const mapped = SQLITE_TYPE_MAP[bare];
	if (mapped === undefined) return { type: declared.trim().toUpperCase(), invented: false };
	return { type: mapped, invented: bare === 'NUMERIC' };
}

/** MySQL declared type to a SQLite storage class. Unknown types keep their name and are reported. */
export function mysqlTypeToSqlite(declared: string): string | null {
	for (const [pattern, mapped] of MYSQL_TYPE_MAP) {
		if (pattern.test(declared.trim())) return mapped;
	}
	return null;
}

/** Splits a parenthesised body on commas that are not inside parens or quotes. */
export function splitTopLevel(body: string, from: Dialect): string[] {
	const out: string[] = [];
	let depth = 0;
	let current = '';
	let i = 0;
	while (i < body.length) {
		const ch = body[i] as string;
		if (from === 'pgsql' && ch === '$') {
			// a dollar-quoted string, whose body may hold commas and parentheses
			const tag = /^\$[A-Za-z_]*\$/.exec(body.slice(i, i + 64))?.[0];
			if (tag !== undefined) {
				const close = body.indexOf(tag, i + tag.length);
				const stop = close === -1 ? body.length : close + tag.length;
				current += body.slice(i, stop);
				i = stop;
				continue;
			}
		}
		if (ch === "'" || ch === '`' || ch === '"') {
			const { text, end } = readQuoted(body, i, ch, escapesAt(body, i, ch, from));
			current += text;
			i = end;
			continue;
		}
		if (ch === '(') depth++;
		if (ch === ')') depth--;
		if (ch === ',' && depth === 0) {
			out.push(current.trim());
			current = '';
			i++;
			continue;
		}
		current += ch;
		i++;
	}
	if (current.trim() !== '') out.push(current.trim());
	return out;
}

const unreadable = (text: string) =>
	new ConvertError('UnsupportedFeature', `the converter does not read ${JSON.stringify(text)}`, {
		stage: 'transform'
	});

const ident = (name: string, dialect: Dialect): string => {
	// sqlite ends its input at a NUL, which would cut the quoting off
	if (name.includes('\0')) throw unterminated(name);
	return dialect === 'mysql'
		? `\`${name.split('`').join('``')}\``
		: `"${name.split('"').join('""')}"`;
};

/** Column names out of a `(a, b(191), c)` key list, with any MySQL prefix length dropped. */
function keyColumns(list: string, from: Dialect): { names: string[]; prefixed: boolean } {
	let prefixed = false;
	const names = splitTopLevel(list.replace(/^\(|\)$/g, ''), from).map((part) => {
		const cleaned = part.trim().replace(/\s+(ASC|DESC)$/i, '');
		const withLength = /^`?([^`(]+)`?\s*\(\s*\d+\s*\)$/.exec(cleaned);
		if (withLength?.[1] !== undefined) {
			prefixed = true;
			return withLength[1].trim();
		}
		return cleaned.replace(/^`|`$/g, '').replace(/^"|"$/g, '');
	});
	return { names, prefixed };
}

interface TableSchema {
	name: string;
	columns: Map<string, string>;
	/** the column given an inline PRIMARY KEY AUTOINCREMENT, whose table-level key is then redundant */
	inlinePk?: string;
	caseInsensitive?: boolean;
}

/** The one column that is the whole primary key, or null; SQLite's AUTOINCREMENT needs exactly that. */
function soleKey(items: string[], from: Dialect): string | null {
	const keys: string[] = [];
	for (const item of items) {
		if (/^PRIMARY\s+KEY\b/i.test(item)) {
			keys.push(...keyColumns(item.slice(item.indexOf('(')), from).names);
		} else if (!KEY_ITEM.test(item) && /\bPRIMARY\s+KEY\b/i.test(item)) {
			keys.push(/^[`"]?([^`"\s]+)/.exec(item)?.[1] ?? '');
		}
	}
	return keys.length === 1 ? (keys[0] ?? null) : null;
}

/**
 * The index of the `)` that closes the `(` at `open`, or -1.
 *
 * Written after the e2e lane converted a real Drupal dump and produced invalid SQL. The previous
 * version took `lastIndexOf(')')`, which is correct until a table carries a MySQL table-level
 * comment: `router` ends `) ENGINE=InnoDB COMMENT='Maps paths to various callbacks (access, page
 * and title)'`, so the last `)` in the statement sits inside a string literal after the column list.
 * The body then swallowed the table options and SQLite answered `no such column: "alias`)`.
 *
 * Depth and quote aware for the same reason `splitStatements` is: a DEFAULT value or a comment can
 * contain either character.
 */
export function matchingParen(text: string, open: number, from: Dialect): number {
	let depth = 0;
	let i = open;
	while (i < text.length) {
		const ch = text[i] as string;
		if (ch === "'" || ch === '`' || ch === '"') {
			i = readQuoted(text, i, ch, escapesAt(text, i, ch, from)).end;
			continue;
		}
		if (ch === '(') depth++;
		else if (ch === ')') {
			depth--;
			if (depth === 0) return i;
		}
		i++;
	}
	return -1;
}

// #endregion

// #region statement conversion

interface ConvertState {
	opts: Required<Pick<ConvertOptions, 'splitRows' | 'skipUnsupported'>> & ConvertOptions;
	schema: Map<string, TableSchema>;
	skipped: SkippedStatement[];
	lossy: string[];
	tables: string[];
	indexes: number;
	rows: number;
	maxStatementChars: number;
	overLimit: Map<string, { rows: number; widest: number }>;
	/** null means no ceiling applies to this target */
	limit: number | null;
}

/** Statements a dump carries that have no meaning in the target and are dropped without comment. */
const NOISE =
	/^(SET\b|LOCK TABLES\b|UNLOCK TABLES\b|USE\b|START TRANSACTION\b|COMMIT\b|BEGIN\b|PRAGMA\b|DELIMITER\b|ALTER\s+TABLE\s+\S+\s+(DISABLE|ENABLE)\s+KEYS\b|\/\*)/i;

function unsupported(state: ConvertState, statement: string, reason: string): void {
	if (!state.opts.skipUnsupported) throw refuse(reason, preview(statement));
	state.skipped.push({ reason, preview: preview(statement) });
}

/**
 * Converts one `CREATE TABLE`, returning the table statement plus the indexes it implied.
 *
 * MySQL index names live in the table's namespace and SQLite's live in the database's, so every index
 * is renamed `<table>__<index>`. Two tables with a `name` key are ordinary in a Drupal schema and
 * would collide on the second `CREATE INDEX` without this.
 */
function convertCreateTable(state: ConvertState, statement: string, to: Dialect): string[] {
	const open = statement.indexOf('(');
	const close = open === -1 ? -1 : matchingParen(statement, open, state.opts.from);
	if (open === -1 || close < open) {
		unsupported(state, statement, 'CREATE TABLE with no column list');
		return [];
	}
	const head = statement.slice(0, open);
	const nameMatch = /CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?([^`"\s(]+)[`"]?/i.exec(head);
	const table = nameMatch?.[1];
	if (table === undefined) {
		unsupported(state, statement, 'CREATE TABLE with no parseable name');
		return [];
	}

	const columns: string[] = [];
	const constraints: string[] = [];
	const after: string[] = [];
	const schema: TableSchema = { name: table, columns: new Map() };
	// an inline `PRIMARY KEY` lifted off a TEXT/BLOB column, which MySQL refuses to accept there
	const lifted: string[] = [];
	const items = splitTopLevel(statement.slice(open + 1, close), state.opts.from);
	const sole = soleKey(items, state.opts.from);
	if (to === 'sqlite' && /\bCOLLATE\s*=?\s*[`"']?\w*_ci\b/i.test(statement.slice(close + 1))) {
		schema.caseInsensitive = true;
	}

	for (const item of items) {
		const keyMatch = KEY_ITEM.exec(item);
		if (keyMatch === null) {
			const column = convertColumn(state, table, item, to, schema, lifted, sole);
			if (column !== null) columns.push(column);
			continue;
		}
		const keyword = keyMatch[1]?.toUpperCase().replace(/\s+/g, ' ') ?? '';
		if (keyword.startsWith('FULLTEXT') || keyword.startsWith('SPATIAL')) {
			state.lossy.push(
				`${table}: dropped a ${keyword} index; SQLite has no equivalent and full-text search needs an FTS table`
			);
			continue;
		}
		if (keyword === 'PRIMARY KEY') {
			const list = item.slice(item.indexOf('('));
			const { names } = keyColumns(list, state.opts.from);
			// an AUTO_INCREMENT column already carries this PRIMARY KEY inline; a second one is an error
			if (to === 'sqlite' && names.length === 1 && names[0] === schema.inlinePk) continue;
			constraints.push(
				`PRIMARY KEY (${names.map((n) => keyPart(state, table, n, to, schema)).join(', ')})`
			);
			continue;
		}
		if (keyword === 'CONSTRAINT' || keyword === 'FOREIGN KEY' || keyword === 'CHECK') {
			if (!FOREIGN_KEY.test(item)) {
				unsupported(state, item, `${table}: only a FOREIGN KEY constraint is converted`);
				continue;
			}
			constraints.push(rewriteIdentifiers(item, to));
			continue;
		}
		const unique = keyword.startsWith('UNIQUE');
		const nameMatchKey = /^(?:UNIQUE\s+)?(?:KEY|INDEX)\s+[`"]?([^`"\s(]+)[`"]?/i.exec(item);
		const list = item.slice(item.indexOf('('));
		const { names, prefixed } = keyColumns(list, state.opts.from);
		const indexName = `${table}__${nameMatchKey?.[1] ?? names.join('_')}`;
		if (prefixed) {
			state.lossy.push(
				`${table}: dropped the prefix length on ${indexName}; SQLite indexes the whole value`
			);
		}
		after.push(
			`CREATE ${unique ? 'UNIQUE ' : ''}INDEX ${ident(indexName, to)} ON ${ident(table, to)} (${names
				.map((n) => keyPart(state, table, n, to, schema))
				.join(', ')});`
		);
		state.indexes++;
	}

	if (schema.caseInsensitive) {
		state.lossy.push(
			`${table}: a case-insensitive collation was dropped; SQLite compares text case-sensitively and folds no non-ASCII case, so comparisons and unique keys can differ`
		);
	}
	state.schema.set(table, schema);
	state.tables.push(table);
	const body = [...columns, ...constraints, ...lifted].join(',\n\t');
	const suffix = to === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
	return [`CREATE TABLE ${ident(table, to)} (\n\t${body}\n)${suffix};`, ...after];
}

/**
 * One column in a key, with a prefix length when MySQL requires one.
 *
 * MySQL refuses `PRIMARY KEY (cid)` outright when `cid` is a TEXT or BLOB column -- `ERROR 1170:
 * BLOB/TEXT column used in key specification without a key length` -- which the e2e lane hit as soon
 * as it loaded a converted export into a real MariaDB. Adding the prefix keeps every byte of the
 * value and narrows only what the index covers, which is what Drupal's own schema does.
 *
 * Reported as lossy on a PRIMARY KEY or UNIQUE index, because uniqueness is then enforced over the
 * first {@link KEY_PREFIX} characters and two rows differing only past that point stop being
 * distinct. That is a semantic change, not a formatting one.
 */
function keyPart(
	state: ConvertState,
	table: string,
	column: string,
	to: Dialect,
	schema: TableSchema
): string {
	const quoted = ident(column, to);
	if (to !== 'mysql') return quoted;
	const type = schema.columns.get(column) ?? state.schema.get(table)?.columns.get(column) ?? '';
	if (!NEEDS_KEY_PREFIX.test(type)) return quoted;
	state.lossy.push(
		`${table}.${column}: indexed on its first ${KEY_PREFIX} characters, because MySQL cannot key a ${type} without a prefix; the stored value is unchanged, but uniqueness now applies to the prefix`
	);
	return `${quoted}(${KEY_PREFIX})`;
}

/** The words a column's trailing clause may hold; anything else is refused rather than written through. */
const COLUMN_WORDS = new Set([
	'NOT',
	'NULL',
	'DEFAULT',
	'PRIMARY',
	'KEY',
	'UNIQUE',
	'AUTOINCREMENT',
	'AUTO_INCREMENT',
	'CURRENT_TIMESTAMP',
	'TRUE',
	'FALSE'
]);

/** Whether a column clause holds only allowed words, numbers and string literals. */
function plainColumnRest(rest: string): boolean {
	// sqlite ends its input at a NUL, which would cut a default's closing quote off
	if (rest.includes('\0')) return false;
	const bare = rest.replace(/'(?:[^']|'')*'/g, "''").trim();
	return (
		bare === '' ||
		bare
			.split(/\s+/)
			.every(
				(word) =>
					COLUMN_WORDS.has(word.toUpperCase()) ||
					word === "''" ||
					/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/.test(word)
			)
	);
}

/** A foreign key whose words are only the ones it needs, so nothing else reaches the output. */
const PLAIN_TYPE = /^[A-Za-z]+(?:\s+[A-Za-z]+)*(?:\s*\(\s*\d+\s*(?:,\s*\d+\s*)?\))?$/;

const KEY_NAME = '(?:`(?:[^`]|``)+`|"(?:[^"]|"")+"|[\\w$]+)';
const KEY_LIST = `\\(\\s*${KEY_NAME}(?:\\s*,\\s*${KEY_NAME})*\\s*\\)`;
const FOREIGN_KEY = new RegExp(
	`^(?:CONSTRAINT\\s+${KEY_NAME}\\s+)?FOREIGN\\s+KEY\\s*${KEY_LIST}\\s*REFERENCES\\s+${KEY_NAME}\\s*${KEY_LIST}` +
		'(?:\\s+ON\\s+(?:DELETE|UPDATE)\\s+(?:CASCADE|SET\\s+NULL|SET\\s+DEFAULT|RESTRICT|NO\\s+ACTION))*$',
	'i'
);

/** One column definition, with the dialect-only modifiers removed and the type mapped. */
function convertColumn(
	state: ConvertState,
	table: string,
	item: string,
	to: Dialect,
	schema: TableSchema,
	lifted: string[] = [],
	sole: string | null = null
): string | null {
	const nameMatch = /^[`"]?([^`"\s]+)[`"]?\s+(.*)$/s.exec(item.trim());
	if (nameMatch?.[1] === undefined || nameMatch[2] === undefined) {
		unsupported(state, item, `column definition in ${table} could not be parsed`);
		return null;
	}
	const name = nameMatch[1];
	let rest = nameMatch[2].trim();

	// the second word is allowed ONLY for the two real two-word types. `[A-Za-z]+(\s+[A-Za-z]+)?`
	// looks equivalent and is not: it reads `INTEGER PRIMARY` out of `INTEGER PRIMARY KEY` and
	// `NUMERIC NOT` out of `NUMERIC NOT NULL`, so the type never matched the map and every widening
	// was skipped while the output stayed accidentally valid. Found by loading a converted export
	// into a real MariaDB, where a 64-bit id then did not fit MySQL's 32-bit INT
	const typeMatch = /^([A-Za-z]+)(\s+PRECISION|\s+VARYING)?(\s*\([^)]*\))?/i.exec(rest);
	const declared = typeMatch?.[0] ?? rest;
	rest = rest.slice(declared.length).trim();

	let type: string;
	if (to === 'sqlite') {
		const mapped = mysqlTypeToSqlite(declared);
		if (mapped === null) {
			unsupported(state, item, `no SQLite storage class for the type \`${declared.trim()}\``);
			return null;
		}
		type = mapped;
		// no type affinity: INTEGER would turn a digit string above 2^63-1 into a REAL
		if (
			!/AUTO_INCREMENT/i.test(item) &&
			/^bigint\b/i.test(declared) &&
			/\bunsigned\b/i.test(rest)
		) {
			type = 'BLOB';
		}
		// found by the e2e lane: MySQL renders DECIMAL(20,4) as `1.5000` and SQLite's NUMERIC
		// affinity renders the same value `1.5`, so the scale is not carried across
		if (mapped === 'NUMERIC' && /\(\s*\d+\s*,\s*[1-9]/.test(declared)) {
			state.lossy.push(
				`${table}.${name}: \`${declared.trim()}\` became NUMERIC; SQLite has no declared scale, so the value survives and its rendering loses trailing zeroes`
			);
		}
	} else {
		// an unmapped type is written out as it is, so it may only be words and numeric sizes
		if (!PLAIN_TYPE.test(declared.trim())) {
			unsupported(
				state,
				item,
				`column ${name} in ${table} has a type this converter does not read`
			);
			return null;
		}
		const mapped = sqliteTypeToMysql(declared);
		type = mapped.type;
		if (mapped.invented) {
			state.lossy.push(
				`${table}.${name}: SQLite NUMERIC carries no declared scale, so it became ${type}; a value needing more than 10 decimal places would round`
			);
		}
	}
	schema.columns.set(name, type);

	if (to === 'sqlite' && /\bCOLLATE\s+\S*_ci\b/i.test(rest)) schema.caseInsensitive = true;

	// dialect-only decoration; none of it changes what a value is
	rest = rest
		.replace(/\bunsigned\b/gi, '')
		.replace(/\bzerofill\b/gi, '')
		.replace(/\bCHARACTER\s+SET\s+[^\s,]+/gi, '')
		.replace(/\bCOLLATE\s+[^\s,]+/gi, '')
		.replace(/\bCOMMENT\s+'(?:[^'\\]|\\.|'')*'/gi, '')
		.replace(/\bON\s+UPDATE\s+CURRENT_TIMESTAMP(?:\(\d*\))?/gi, '')
		.trim();

	// a MySQL default is copied without re-encoding, and SQLite reads its backslash literally
	if (!plainColumnRest(rest) || (state.opts.from === 'mysql' && rest.includes('\\'))) {
		unsupported(
			state,
			item,
			`column ${name} in ${table} has a clause this converter does not read`
		);
		return null;
	}

	if (to === 'sqlite') {
		const autoIncrement = /AUTO_INCREMENT/i.test(item);
		rest = rest.replace(/\bAUTO_INCREMENT\b/gi, '').trim();
		if (autoIncrement && type === 'INTEGER' && name === sole) {
			schema.inlinePk = name;
			return `${ident(name, to)} INTEGER PRIMARY KEY AUTOINCREMENT`;
		}
		if (autoIncrement) {
			state.lossy.push(
				`${table}.${name}: AUTO_INCREMENT is not on the whole primary key; SQLite's AUTOINCREMENT needs it there, so the column gets no generated values`
			);
		}
	} else {
		rest = rest.replace(/\bAUTOINCREMENT\b/gi, 'AUTO_INCREMENT');
		// MySQL reads a backslash as an escape and SQLite does not
		rest = rest.replace(/'((?:[^']|'')*)'/g, (_, body: string) =>
			encodeMysqlString(body.split("''").join("'"))
		);
		// MySQL refuses an inline PRIMARY KEY on a TEXT or BLOB column; it moves to a table-level
		// constraint with a prefix length, which is the only form it will accept
		if (NEEDS_KEY_PREFIX.test(type) && /\bPRIMARY\s+KEY\b/i.test(rest)) {
			rest = rest.replace(/\bPRIMARY\s+KEY\b/gi, '').trim();
			lifted.push(`PRIMARY KEY (${keyPart(state, table, name, to, schema)})`);
			// a MySQL key column cannot be nullable, and SQLite's own PK column already was not
			if (!/\bNOT\s+NULL\b/i.test(rest)) rest = `NOT NULL ${rest}`.trim();
		}
	}

	rest = rest.replace(/\s{2,}/g, ' ').trim();
	return `${ident(name, to)} ${type}${rest === '' ? '' : ` ${rest}`}`;
}

/**
 * A standalone `CREATE INDEX`, with the same prefix rule the inline keys get.
 *
 * A SQLite export emits its indexes as separate statements rather than inside the table, so without
 * this the prefix fix would cover a MySQL-sourced dump and miss every Worker-sourced one -- the half
 * that matters for off-boarding.
 */
function convertStandaloneIndex(
	state: ConvertState,
	statement: string,
	to: Dialect
): string | null {
	const parsed =
		/^(CREATE\s+(?:UNIQUE\s+)?INDEX\s+)([`"]?)([^`"\s(]+)\2(\s+ON\s+)([`"]?)([^`"\s(]+)\5\s*\(([^)]*)\)\s*$/i.exec(
			statement
		);
	if (parsed === null) return null;
	const [, head, , indexName, on, , table, list] = parsed;
	const schema = state.schema.get(String(table)) ?? { name: String(table), columns: new Map() };
	const { names } = keyColumns(`(${String(list)})`, state.opts.from);
	const parts = names.map((n) => keyPart(state, String(table), n, to, schema));
	return `${String(head).toUpperCase().replace(/\s+/g, ' ')}${ident(String(indexName), to)}${String(on).toUpperCase().replace(/\s+/g, ' ')}${ident(String(table), to)} (${parts.join(', ')})`;
}

/**
 * Rewrites identifier quoting and literal escaping without changing anything else.
 *
 * The one structural rewrite is `CAST(x'..' AS TEXT)`. SQLite emits that form for a TEXT value
 * carrying a NUL -- the parser would otherwise end the string literal at the NUL -- and MySQL has no
 * `TEXT` cast target at all, so the statement is a syntax error there. A bare hex literal assigned
 * into a text column stores the same bytes, which is what MySQL wants and what the comparator then
 * reads back as identical.
 */
export function rewriteIdentifiers(input: string, to: Dialect, onWide?: () => void): string {
	const from: Dialect = to === 'sqlite' ? 'mysql' : 'sqlite';
	const statement =
		to === 'mysql'
			? input.replace(/CAST\(\s*[xX]'([0-9a-fA-F]*)'\s+AS\s+TEXT\s*\)/g, "x'$1'")
			: input;
	return tokenize(statement, from)
		.map((token) => {
			if (token.kind === 'ident') return ident(token.name, to);
			if (token.kind === 'string') {
				if (token.binary) return hexLiteral(hexOf(token.value), to);
				return to === 'sqlite'
					? encodeSqliteString(token.value)
					: encodeMysqlString(token.value);
			}
			if (token.kind === 'hex') return hexLiteral(token.hex, to);
			// text the tokenizer did not read is copied, so it may not open a string or a statement
			if (/["'`;\0[\]]/.test(token.text)) throw unreadable(token.text);
			return to === 'sqlite' ? quoteWide(token.text, onWide) : token.text;
		})
		.join('');
}

/**
 * A hex run as a literal in the target.
 *
 * MySQL has no zero-length hex literal: `0x` is parsed as an identifier and the statement fails with
 * `Unknown column '0x'`. An empty byte string is the empty string, which is still distinct from NULL.
 */
function hexLiteral(hex: string, to: Dialect): string {
	if (to === 'sqlite') return `x'${hex}'`;
	return hex === '' ? "''" : `0x${hex}`;
}

const MAX_INT64 = 9223372036854775807n;

/**
 * Quotes every integer whose magnitude passes 2^63-1, so SQLite keeps its digits as text.
 *
 * An unquoted literal that large is read as a REAL, and a text digit string in an INTEGER column is
 * converted to one too; quoting it leaves the column's affinity to decide, which the unsigned
 * BIGINT columns avoid by declaring no affinity.
 */
function quoteWide(text: string, onWide?: () => void): string {
	return text.replace(/(?<![\w.'])(-?\d{19,})(?![\w.])/g, (digits) => {
		if (BigInt(digits.replace(/^-/, '')) <= MAX_INT64) return digits;
		onWide?.();
		return `'${digits}'`;
	});
}

/** One table or index in a DROP, with the MySQL `ON table` of a DROP INDEX. */
const DROP_STATEMENT =
	/^DROP\s+(?:TABLE|INDEX|VIEW)\s+(?:IF\s+EXISTS\s+)?[`"]?[\w$]+[`"]?(?:\s+ON\s+[`"]?[\w$]+[`"]?)?$/i;

/** An INSERT or REPLACE head once quoting is rewritten: the table and an optional column list. */
// the head after its identifiers are re-quoted: nothing but quoted or bare names gets through
function insertHead(to: Dialect): RegExp {
	const quoted = to === 'mysql' ? '`(?:[^`]|``)*`' : '"(?:[^"]|"")*"';
	const name = `(?:${quoted}|[\\w$]+)`;
	return new RegExp(
		`^(?:INSERT|REPLACE)(?:\\s+INTO)?\\s+${name}(?:\\.${name})?\\s*(?:\\(\\s*${name}(?:\\s*,\\s*${name})*\\s*\\))?$`,
		'i'
	);
}

/** Records once per table that a value above 2^63-1 was written as text. */
function noteWide(state: ConvertState, table: string): void {
	const message = `${table}: integers above 2^63-1 are written as text; an unsigned BIGINT column keeps the digits, and any other column rounds them`;
	if (!state.lossy.includes(message)) state.lossy.push(message);
}

/** Whether the text between a row's literals holds only numbers, NULL, booleans and CAST punctuation. */
function plainValueText(group: string, from: Dialect): boolean {
	return tokenize(group, from).every(
		(token) =>
			token.kind !== 'text' ||
			(!token.text.includes('--') &&
				/^(?:[\s(),+.\-eE\d]|NULL|TRUE|FALSE|CAST|AS|TEXT)*$/i.test(token.text))
	);
}

/**
 * Converts one INSERT, optionally one row per statement.
 *
 * A mysqldump packs as many rows into a statement as its own buffer allows. Carried through
 * unchanged, a single statement routinely passes 100,000 characters, which is exactly the ceiling a
 * Durable Object refuses -- so the default into SQLite is to split.
 */
function convertInsert(state: ConvertState, statement: string, to: Dialect): string[] {
	const valuesAt = /\bVALUES\b/i.exec(statement);
	if (valuesAt === null) {
		unsupported(state, statement, 'INSERT with no VALUES list');
		return [];
	}
	if (/\bON\s+DUPLICATE\s+KEY\b/i.test(statement)) {
		unsupported(
			state,
			statement,
			'INSERT ... ON DUPLICATE KEY UPDATE has no SQLite equivalent'
		);
		return [];
	}
	const head = rewriteIdentifiers(statement.slice(0, valuesAt.index), to).trim();
	const tail = statement.slice(valuesAt.index + valuesAt[0].length);
	const groups = splitTopLevel(tail, state.opts.from).map((g) => g.trim());
	if (!insertHead(to).test(head) || !groups.every((g) => plainValueText(g, state.opts.from))) {
		unsupported(state, statement, 'INSERT with a value or head this converter does not read');
		return [];
	}
	state.rows += groups.length;

	const table = /INTO\s+[`"]?([^`"\s(]+)/i.exec(head)?.[1] ?? 'unknown';
	const converted = groups.map((g) => rewriteIdentifiers(g, to, () => noteWide(state, table)));
	const emitted =
		!state.opts.splitRows || converted.length === 1
			? [`${head} VALUES ${converted.join(', ')};`]
			: converted.map((g) => `${head} VALUES ${g};`);
	return emitted.filter((line) => keepWidth(state, table, line));
}

/**
 * Whether one emitted statement fits the target's ceiling.
 *
 * Refuses by WIDTH rather than by table name. Which tables breach the limit is a property of the
 * site -- on a stock Drupal 11 it is `cache_container`, whose service-container row alone is far
 * over -- so a list of table names would be a guess about somebody else's content. The ceiling is
 * the rule; the tables are the consequence, and the report names the ones that were actually hit.
 */
function keepWidth(state: ConvertState, table: string, line: string): boolean {
	state.maxStatementChars = Math.max(state.maxStatementChars, line.length);
	const limit = state.limit;
	if (limit === null || line.length <= limit) return true;
	const existing = state.overLimit.get(table) ?? { rows: 0, widest: 0 };
	state.overLimit.set(table, {
		rows: existing.rows + 1,
		widest: Math.max(existing.widest, line.length)
	});
	state.rows--;
	if (!state.opts.skipUnsupported) {
		throw refuse(
			`a row of \`${table}\` is ${line.length.toLocaleString('en-US')} characters, over the ` +
				`${limit.toLocaleString('en-US')}-character ceiling the target accepts. It replays into a ` +
				'plain SQLite and fails part-way into a Durable Object with SQLITE_TOOBIG. Set skipUnsupported ' +
				'to drop these rows, or raise maxStatementChars if the target has no such limit',
			preview(line)
		);
	}
	state.skipped.push({
		reason: `row too wide for ${table}: ${line.length.toLocaleString('en-US')} characters against a ${limit.toLocaleString('en-US')} ceiling`,
		preview: preview(line)
	});
	return false;
}

// #endregion

// #region PostgreSQL

/** one statement of a pg_dump, with the data lines when it is a `COPY ... FROM stdin` */
export interface PgStatement {
	sql: string;
	copy?: string[];
}

/**
 * Splits a plain-format pg_dump into statements.
 *
 * Two things a MySQL splitter gets wrong here. A function body is dollar-quoted (`$$ ... $$` or
 * `$tag$ ... $tag$`) and full of semicolons. And `COPY ... FROM stdin;` is followed by raw
 * tab-separated rows up to a line holding only `\.`, which are data rather than SQL.
 */
export function splitPgStatements(sql: string): PgStatement[] {
	const out: PgStatement[] = [];
	let current = '';
	let i = 0;
	const finish = () => {
		const text = current.trim();
		current = '';
		if (text === '') return;
		const statement: PgStatement = { sql: text };
		out.push(statement);
		if (/^COPY\b[\s\S]*\bFROM\s+stdin$/i.test(text)) {
			const eol = sql.indexOf('\n', i);
			let at = eol === -1 ? sql.length : eol + 1;
			const rows: string[] = [];
			while (at < sql.length) {
				const next = sql.indexOf('\n', at);
				const line = sql.slice(at, next === -1 ? sql.length : next).replace(/\r$/, '');
				at = next === -1 ? sql.length : next + 1;
				if (line === '\\.') break;
				rows.push(line);
			}
			statement.copy = rows;
			i = at;
		}
	};
	while (i < sql.length) {
		const ch = sql[i] as string;
		const next = sql[i + 1];
		if (ch === '-' && next === '-') {
			while (i < sql.length && sql[i] !== '\n') i++;
			continue;
		}
		if (ch === '/' && next === '*') {
			const end = sql.indexOf('*/', i + 2);
			i = end === -1 ? sql.length : end + 2;
			continue;
		}
		if (ch === '$') {
			const tag = /^\$[A-Za-z_]*\$/.exec(sql.slice(i, i + 64))?.[0];
			if (tag !== undefined) {
				const end = sql.indexOf(tag, i + tag.length);
				const stop = end === -1 ? sql.length : end + tag.length;
				current += sql.slice(i, stop);
				i = stop;
				continue;
			}
		}
		if (ch === "'" || ch === '"') {
			// E'...' is the only form that reads backslashes; a plain dump keeps standard strings
			const escaped = ch === "'" && /[eE]$/.test(current) && !/\w[eE]$/.test(current);
			const { text, end } = readQuoted(sql, i, ch, escaped);
			current += text;
			i = end;
			continue;
		}
		if (ch === ';') {
			i++;
			finish();
			continue;
		}
		current += ch;
		i++;
	}
	finish();
	return out;
}

/** Decodes one field of COPY's text format; `\N` is NULL. */
export function decodeCopyField(raw: string): string | null {
	if (raw === '\\N') return null;
	let out = '';
	for (let i = 0; i < raw.length; i++) {
		const ch = raw[i] as string;
		if (ch !== '\\') {
			out += ch;
			continue;
		}
		const esc = raw[++i];
		if (esc === undefined) break;
		const map: Record<string, string> = {
			b: '\b',
			f: '\f',
			n: '\n',
			r: '\r',
			t: '\t',
			v: '\v'
		};
		if (esc in map) out += map[esc];
		else if (/[0-7]/.test(esc)) {
			const oct = /^[0-7]{1,3}/.exec(raw.slice(i))?.[0] ?? esc;
			out += String.fromCharCode(Number.parseInt(oct, 8));
			i += oct.length - 1;
		} else if (esc === 'x' && /^[0-9a-fA-F]/.test(raw[i + 1] ?? '')) {
			const hex = /^[0-9a-fA-F]{1,2}/.exec(raw.slice(i + 1))?.[0] ?? '';
			out += String.fromCharCode(Number.parseInt(hex, 16));
			i += hex.length;
		} else out += esc;
	}
	return out;
}

/**
 * The bytes of a `bytea` value in either output format, as hex.
 *
 * pg_dump writes `\x6162` (the default hex format since 9.0) or the older escape format, where a
 * byte outside printable ASCII is `\ooo` and a backslash is `\\`. The string passed in has already
 * had its COPY or literal escaping removed.
 */
export function byteaHex(value: string): string {
	if (/^\\x[0-9a-fA-F]*$/.test(value)) return value.slice(2).toLowerCase();
	let hex = '';
	for (let i = 0; i < value.length; i++) {
		const ch = value[i] as string;
		if (ch === '\\' && value[i + 1] === '\\') {
			hex += '5c';
			i++;
		} else if (ch === '\\' && /^[0-7]{3}/.test(value.slice(i + 1))) {
			hex += Number.parseInt(value.slice(i + 1, i + 4), 8)
				.toString(16)
				.padStart(2, '0');
			i += 3;
		} else {
			hex += (value.charCodeAt(i) & 0xff).toString(16).padStart(2, '0');
		}
	}
	return hex;
}

const PG_TYPE_MAP: readonly (readonly [RegExp, string])[] = [
	[/^(smallint|integer|int|int2|int4|int8|bigint|smallserial|serial|bigserial)\b/i, 'INTEGER'],
	[/^bool(ean)?\b/i, 'INTEGER'],
	[/^(numeric|decimal)\b/i, 'NUMERIC'],
	[/^(double precision|real|float4|float8)\b/i, 'REAL'],
	[/^bytea\b/i, 'BLOB'],
	[
		/^(character varying|varchar|character|char|text|citext|uuid|jsonb?|xml|inet|cidr)\b/i,
		'TEXT'
	],
	[/^(timestamp|date|time|interval)\b/i, 'TEXT']
];

/** PostgreSQL declared type to a SQLite storage class, or null for one with no honest mapping. */
export function pgTypeToSqlite(declared: string): string | null {
	const bare = declared.trim().replace(/\[\]$/, '');
	if (bare !== declared.trim()) return null;
	for (const [pattern, mapped] of PG_TYPE_MAP) {
		if (pattern.test(bare)) return mapped;
	}
	return null;
}

/** `public.node` -> `node`, and a quoted identifier unquoted */
/** a `::type` cast, including the two-word types pg_dump spells out */
const PG_CAST =
	/::(?:character varying|double precision|(?:timestamp|time)(?:\(\d+\))? with(?:out)? time zone|"(?:[^"]|"")*"|[\w.]+)(?:\(\d+(?:,\d+)?\))?(?:\[\])?/gi;

/** removes every `::type` cast outside a string literal, so a value holding `::` survives */
export function stripPgCasts(text: string): string {
	let out = '';
	let i = 0;
	while (i < text.length) {
		if (text[i] === "'") {
			const { text: quoted, end } = readQuoted(text, i, "'", false);
			out += quoted;
			i = end;
			continue;
		}
		const next = text.indexOf("'", i);
		const stop = next === -1 ? text.length : next;
		out += text.slice(i, stop).replace(PG_CAST, '');
		i = stop;
	}
	return out;
}

const pgName = (raw: string): string => {
	const parts = raw.trim().match(/"(?:[^"]|"")*"|[^.]+/g) ?? [raw];
	const last = (parts[parts.length - 1] ?? raw).trim();
	return last.startsWith('"') ? last.slice(1, -1).split('""').join('"') : last;
};

interface PgTable {
	name: string;
	columns: { name: string; type: string; rest: string; declared: string }[];
	primary: string[] | null;
	unique: string[][];
	serial: Set<string>;
}

/** A standard or E'' string literal's value, or null when the text is not one. */
function pgStringLiteral(text: string): string | null {
	const trimmed = text.trim();
	const m = /^([eE])?'/.exec(trimmed);
	if (m === null) return null;
	const {
		text: quoted,
		end,
		closed
	} = readQuoted(trimmed, m[0].length - 1, "'", m[1] !== undefined);
	if (!closed || stripPgCasts(trimmed.slice(end)).trim() !== '') return null;
	const body = quoted.slice(1, -1).split("''").join("'");
	if (m[1] === undefined) return body;
	// `\N` is NULL only as a COPY field; in an E-string the backslash is an escape for N
	return body === '\\N' ? 'N' : (decodeCopyField(body) ?? 'N');
}

/** One INSERT value as a SQLite literal, typed by the column it lands in. Refuses a form it does not read. */
function pgValue(raw: string, type: string | undefined, statement: string): string {
	const dollar = /^\$([A-Za-z_]*)\$([\s\S]*)\$\1\$(?:::[\w ]+)?$/.exec(raw.trim());
	if (dollar?.[2] !== undefined) return sqliteValue(dollar[2], type);
	const text = stripPgCasts(raw.trim());
	if (/^NULL$/i.test(text)) return 'NULL';
	if (/^true$/i.test(text)) return '1';
	if (/^false$/i.test(text)) return '0';
	const literal = pgStringLiteral(raw);
	if (literal !== null) return sqliteValue(literal, type);
	if (/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/.test(text)) return text;
	throw refuse(
		`the value \`${preview(raw)}\` is not a literal this converter reads`,
		preview(statement)
	);
}

/** A decoded value as the SQLite literal its column wants. */
function sqliteValue(value: string | null, type: string | undefined): string {
	if (value === null) return 'NULL';
	if (type === 'BLOB') return `x'${byteaHex(value)}'`;
	if (type === 'INTEGER' && (value === 't' || value === 'f')) return value === 't' ? '1' : '0';
	if (
		(type === 'INTEGER' || type === 'REAL' || type === 'NUMERIC') &&
		/^-?\d+(\.\d+)?([eE][-+]?\d+)?$/.test(value)
	) {
		return value;
	}
	return encodeSqliteString(value);
}

/**
 * Converts a plain-format pg_dump into SQLite.
 *
 * pg_dump states a table's shape across several statements: the columns in `CREATE TABLE`, the
 * serial default in `ALTER TABLE ... SET DEFAULT nextval(...)`, the keys in `ALTER TABLE ... ADD
 * CONSTRAINT`. SQLite needs all of it in the one `CREATE TABLE`, so the dump is read whole before
 * anything is written. Sequences are not carried: an `AUTOINCREMENT` column continues from the
 * largest id already stored, which is where a restored sequence would continue too.
 */
function convertPg(state: ConvertState, input: string): PgParts {
	const statements = splitPgStatements(input);
	const tables = new Map<string, PgTable>();
	const order: string[] = [];
	const indexes: string[] = [];
	const data: string[] = [];

	for (const { sql } of statements) {
		const create = /^CREATE\s+(?:UNLOGGED\s+)?TABLE\s+((?:"(?:[^"]|"")*"|[\w.])+)\s*\(/i.exec(
			sql
		);
		if (create) {
			const name = pgName(create[1] as string);
			const open = sql.indexOf('(', create[0].length - 1);
			const close = matchingParen(sql, open, 'pgsql');
			const table: PgTable = {
				name,
				columns: [],
				primary: null,
				unique: [],
				serial: new Set()
			};
			for (const item of splitTopLevel(sql.slice(open + 1, close), 'pgsql')) {
				if (
					/^(CONSTRAINT|PRIMARY\s+KEY|UNIQUE|CHECK|FOREIGN\s+KEY|EXCLUDE)\b/i.test(item)
				) {
					const pk = /PRIMARY\s+KEY\s*\(([^)]*)\)/i.exec(item);
					const uq = /UNIQUE\s*\(([^)]*)\)/i.exec(item);
					if (pk) table.primary = splitTopLevel(pk[1] as string, 'pgsql').map(pgName);
					else if (uq)
						table.unique.push(splitTopLevel(uq[1] as string, 'pgsql').map(pgName));
					else
						state.lossy.push(
							`${name}: dropped \`${preview(item)}\`; SQLite is not given the constraint`
						);
					continue;
				}
				const col = /^("(?:[^"]|"")*"|\S+)\s+(.*)$/s.exec(item.trim());
				if (!col) {
					unsupported(state, item, `column definition in ${name} could not be parsed`);
					continue;
				}
				const colName = pgName(col[1] as string);
				let rest = (col[2] as string).trim();
				const typeMatch =
					/^(character varying|double precision|timestamp(?:\s*\(\d+\))?\s+with(?:out)?\s+time\s+zone|time(?:\s*\(\d+\))?\s+with(?:out)?\s+time\s+zone|[\w.]+)(\s*\([^)]*\))?(\[\])?/i.exec(
						rest
					);
				const declared = typeMatch?.[0] ?? rest;
				rest = rest.slice(declared.length).trim();
				const type = pgTypeToSqlite(declared);
				if (type === null) {
					unsupported(
						state,
						item,
						`no SQLite storage class for the type \`${declared}\` in ${name}`
					);
					continue;
				}
				if (/nextval\(/i.test(rest)) table.serial.add(colName);
				rest = stripPgCasts(rest)
					.replace(/\bDEFAULT\s+nextval\([^)]*\)/gi, '')
					.replace(/\bCONSTRAINT\s+\S+\s+CHECK\s*\((?:[^()]|\([^()]*\))*\)/gi, '')
					.replace(/\bCHECK\s*\((?:[^()]|\([^()]*\))*\)/gi, '')
					.replace(/\bCOLLATE\s+\S+/gi, '')
					.replace(/\s{2,}/g, ' ')
					.trim();
				if (type === 'INTEGER' && /^bool/i.test(declared)) {
					rest = rest
						.replace(/\bDEFAULT\s+true\b/i, 'DEFAULT 1')
						.replace(/\bDEFAULT\s+false\b/i, 'DEFAULT 0');
				}
				if (!plainColumnRest(rest)) {
					unsupported(
						state,
						item,
						`column ${colName} in ${name} has a clause this converter does not read`
					);
					continue;
				}
				table.columns.push({ name: colName, type, rest, declared });
			}
			tables.set(name, table);
			order.push(name);
			continue;
		}
		const alter = /^ALTER\s+TABLE\s+(?:ONLY\s+)?((?:"(?:[^"]|"")*"|[\w.])+)\s+(.*)$/is.exec(
			sql
		);
		if (alter) {
			const table = tables.get(pgName(alter[1] as string));
			const action = alter[2] as string;
			// the DROP forms are the clean prelude `drush sql:dump` writes ahead of the tables
			if (
				/OWNER\s+TO|ENABLE\s+ROW|REPLICA\s+IDENTITY|SET\s+\(|DROP\s+CONSTRAINT|ALTER\s+COLUMN\s+("(?:[^"]|"")*"|\S+)\s+DROP\s+DEFAULT/i.test(
					action
				)
			)
				continue;
			const serial =
				/ALTER\s+COLUMN\s+("(?:[^"]|"")*"|\S+)\s+SET\s+DEFAULT\s+nextval\(/i.exec(action);
			if (serial && table) {
				table.serial.add(pgName(serial[1] as string));
				continue;
			}
			const pk = /ADD\s+CONSTRAINT\s+\S+\s+PRIMARY\s+KEY\s*\(([^)]*)\)/i.exec(action);
			if (pk && table) {
				table.primary = splitTopLevel(pk[1] as string, 'pgsql').map(pgName);
				continue;
			}
			const uq = /ADD\s+CONSTRAINT\s+\S+\s+UNIQUE\s*\(([^)]*)\)/i.exec(action);
			if (uq && table) {
				table.unique.push(splitTopLevel(uq[1] as string, 'pgsql').map(pgName));
				continue;
			}
			if (
				/ADD\s+CONSTRAINT\s+\S+\s+(FOREIGN\s+KEY|CHECK)/i.test(action) ||
				/ALTER\s+COLUMN\s+\S+\s+ADD\s+GENERATED/i.test(action)
			) {
				state.lossy.push(`${table?.name ?? '?'}: dropped \`${preview(action)}\``);
				continue;
			}
			unsupported(state, sql, 'ALTER TABLE is not converted beyond keys and serial defaults');
			continue;
		}
		const index =
			/^CREATE\s+(UNIQUE\s+)?INDEX\s+(?:CONCURRENTLY\s+)?(?:IF\s+NOT\s+EXISTS\s+)?("(?:[^"]|"")*"|\S+)\s+ON\s+(?:ONLY\s+)?((?:"(?:[^"]|"")*"|[\w.])+)\s+(?:USING\s+\w+\s*)?\(([\s\S]*)\)\s*(WHERE[\s\S]*)?$/i.exec(
				sql
			);
		if (index) {
			const table = pgName(index[3] as string);
			const parts = splitTopLevel(index[4] as string, 'pgsql').map((p) =>
				p.trim().replace(/\s+(ASC|DESC|NULLS\s+(FIRST|LAST))\b/gi, '')
			);
			if (parts.some((p) => !/^("(?:[^"]|"")*"|\w+)$/.test(p)) || index[5]) {
				state.lossy.push(
					`${table}: dropped the expression or partial index ${pgName(index[2] as string)}`
				);
				continue;
			}
			const name = pgName(index[2] as string);
			indexes.push(
				`CREATE ${index[1] ? 'UNIQUE ' : ''}INDEX ${ident(name.startsWith(`${table}__`) ? name : `${table}__${name}`, 'sqlite')} ON ${ident(table, 'sqlite')} (${parts.map((p) => ident(pgName(p), 'sqlite')).join(', ')});`
			);
			state.indexes++;
			continue;
		}
		if (/^(COPY|INSERT)\b/i.test(sql)) continue;
		if (
			/^(SET|SELECT\s+pg_catalog\.(set_config|setval)|CREATE\s+SCHEMA|ALTER\s+SCHEMA|COMMENT\s+ON|GRANT|REVOKE|ALTER\s+DEFAULT\s+PRIVILEGES|CREATE\s+EXTENSION|ALTER\s+EXTENSION|CREATE\s+SEQUENCE|ALTER\s+SEQUENCE|ALTER\s+(FUNCTION|PROCEDURE|AGGREGATE)|DROP\s+(INDEX|TABLE|SEQUENCE|FUNCTION|PROCEDURE|AGGREGATE|EXTENSION)|BEGIN|COMMIT|\\connect|\\restrict|\\unrestrict)\b/i.test(
				sql
			)
		) {
			continue;
		}
		if (/^CREATE\s+(OR\s+REPLACE\s+)?(FUNCTION|PROCEDURE|AGGREGATE)\b/i.test(sql)) {
			// Drupal's pgsql driver installs compatibility functions (`greatest`, `rand`, `concat`, ...);
			// the SQLite driver registers its own, so these carry nothing a site's data depends on
			const fn =
				/(?:FUNCTION|PROCEDURE|AGGREGATE)\s+((?:"(?:[^"]|"")*"|[\w.])+)/i.exec(sql)?.[1] ??
				'?';
			state.lossy.push(`dropped the function ${pgName(fn)}; its body is PL/pgSQL`);
			continue;
		}
		unsupported(state, sql, 'unrecognised statement');
	}

	const schemaOut: string[] = [];
	for (const name of order) {
		const table = tables.get(name) as PgTable;
		const serialPk =
			table.primary?.length === 1 && table.serial.has(table.primary[0] as string)
				? (table.primary[0] as string)
				: null;
		for (const col of table.serial) {
			if (col !== serialPk)
				state.lossy.push(
					`${name}.${col}: a sequence default that is not the whole primary key became a plain INTEGER`
				);
		}
		const lines = table.columns.map((c) =>
			c.name === serialPk
				? `${ident(c.name, 'sqlite')} INTEGER PRIMARY KEY AUTOINCREMENT`
				: `${ident(c.name, 'sqlite')} ${c.type}${c.rest === '' ? '' : ` ${c.rest}`}`
		);
		if (table.primary && serialPk === null) {
			lines.push(`PRIMARY KEY (${table.primary.map((c) => ident(c, 'sqlite')).join(', ')})`);
		}
		for (const cols of table.unique)
			lines.push(`UNIQUE (${cols.map((c) => ident(c, 'sqlite')).join(', ')})`);
		schemaOut.push(
			`DROP TABLE IF EXISTS ${ident(name, 'sqlite')};`,
			`CREATE TABLE ${ident(name, 'sqlite')} (\n\t${lines.join(',\n\t')}\n);`
		);
		state.schema.set(name, {
			name,
			columns: new Map(table.columns.map((c) => [c.name, c.type]))
		});
		state.tables.push(name);
	}

	for (const { sql, copy } of statements) {
		if (copy) {
			const m =
				/^COPY\s+((?:"(?:[^"]|"")*"|[\w.])+)\s*(?:\(([^)]*)\))?\s+FROM\s+stdin$/i.exec(sql);
			const name = pgName(m?.[1] ?? '');
			const table = tables.get(name);
			const cols = m?.[2]
				? splitTopLevel(m[2], 'pgsql').map(pgName)
				: (table?.columns.map((c) => c.name) ?? []);
			const types = cols.map((c) => table?.columns.find((x) => x.name === c)?.type);
			const head = `INSERT INTO ${ident(name, 'sqlite')} (${cols.map((c) => ident(c, 'sqlite')).join(', ')}) VALUES`;
			for (const line of copy) {
				const values = line
					.split('\t')
					.map((field, k) => sqliteValue(decodeCopyField(field), types[k]));
				state.rows++;
				const stmt = `${head} (${values.join(', ')});`;
				if (keepWidth(state, name, stmt)) data.push(stmt);
			}
			continue;
		}
		const insert =
			/^INSERT\s+INTO\s+((?:"(?:[^"]|"")*"|[\w.])+)\s*(?:\(([^)]*)\))?\s*VALUES\s*([\s\S]*)$/i.exec(
				sql
			);
		if (!insert) continue;
		const name = pgName(insert[1] as string);
		const table = tables.get(name);
		const cols = insert[2]
			? splitTopLevel(insert[2], 'pgsql').map(pgName)
			: (table?.columns.map((c) => c.name) ?? []);
		const types = cols.map((c) => table?.columns.find((x) => x.name === c)?.type);
		const head = `INSERT INTO ${ident(name, 'sqlite')} (${cols.map((c) => ident(c, 'sqlite')).join(', ')}) VALUES`;
		for (const group of splitTopLevel(insert[3] as string, 'pgsql')) {
			const inner = group.trim().replace(/^\(/, '').replace(/\)$/, '');
			const values = splitTopLevel(inner, 'pgsql').map((v, k) => pgValue(v, types[k], sql));
			state.rows++;
			const stmt = `${head} (${values.join(', ')});`;
			if (keepWidth(state, name, stmt)) data.push(stmt);
		}
	}
	return { schema: schemaOut, data, indexes };
}

// #endregion

/**
 * Converts a whole dump between MySQL and SQLite, or from a PostgreSQL pg_dump into SQLite.
 *
 * Refuses rather than guesses. Anything it cannot represent is a `ConvertError` naming the statement,
 * and `--skip-unsupported` downgrades that to a recorded skip; a converter that silently dropped a
 * trigger would produce a dump that restores cleanly and behaves differently, which is the worst of
 * the three outcomes.
 */
export function convertDump(input: string, opts: ConvertOptions): ConvertResult {
	if (opts.from === opts.to) {
		throw refuse(`from and to are both ${opts.from}; there is nothing to convert`);
	}
	const to = opts.to;
	const state = newState(opts);

	if (opts.from === 'pgsql' && to !== 'sqlite') {
		throw refuse('a PostgreSQL dump converts to sqlite only');
	}
	if (to === 'pgsql') throw refuse('pgsql is a source dialect only; convert to sqlite or mysql');
	const out: string[] = [];
	if (opts.from === 'pgsql') {
		const parts = convertPg(state, input);
		out.push(...parts.schema, ...parts.data, ...parts.indexes);
	}
	const statements = opts.from === 'pgsql' ? [] : splitStatements(input, opts.from === 'mysql');
	// mysqldump writes a plain table ahead of each view under the view's name; that table is not created
	const views = new Set(
		statements
			.map((s) => /^CREATE\b[^(]*?\bVIEW\s+[`"]?([^`"\s(]+)/i.exec(s)?.[1])
			.filter((name): name is string => name !== undefined)
	);
	for (const statement of statements) {
		if (NOISE.test(statement)) continue;

		if (/^CREATE\s+(TEMPORARY\s+)?TABLE\b/i.test(statement)) {
			const name =
				/^CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?([^`"\s(]+)/i.exec(
					statement
				)?.[1];
			if (name !== undefined && views.has(name)) {
				state.lossy.push(
					`${name}: the placeholder table for view ${name} was not created; the view is reported`
				);
				continue;
			}
			out.push(...convertCreateTable(state, statement, to));
			continue;
		}
		if (/^INSERT\b|^REPLACE\b/i.test(statement)) {
			out.push(...convertInsert(state, statement, to));
			continue;
		}
		if (/^DROP\s+(TABLE|INDEX|VIEW)\b/i.test(statement)) {
			if (!DROP_STATEMENT.test(statement)) {
				unsupported(state, statement, 'DROP with a form this converter does not read');
				continue;
			}
			out.push(`${rewriteIdentifiers(statement, to)};`);
			continue;
		}
		if (/^CREATE\s+(UNIQUE\s+)?INDEX\b/i.test(statement)) {
			const index = convertStandaloneIndex(state, statement, to);
			if (index === null) {
				unsupported(
					state,
					statement,
					'CREATE INDEX with an expression, partial or USING clause is not converted'
				);
				continue;
			}
			out.push(`${index};`);
			state.indexes++;
			continue;
		}
		const routine = /^CREATE\b[^(]*?\b(TRIGGER|VIEW|PROCEDURE|FUNCTION|EVENT)\b/i.exec(
			statement
		);
		if (routine !== null) {
			unsupported(
				state,
				statement,
				`${routine[1]?.toUpperCase()} is not converted; its body is dialect-specific`
			);
			continue;
		}
		if (/^ALTER\s+TABLE\b/i.test(statement)) {
			unsupported(
				state,
				statement,
				'ALTER TABLE is not converted; SQLite supports only a subset and the difference is silent'
			);
			continue;
		}
		unsupported(state, statement, 'unrecognised statement');
	}

	// A MySQL dump MUST declare its charset. Without it the client connects on its own default --
	// latin1 on a stock MariaDB build -- and every 4-byte character is refused with
	// `Incorrect string value`, or silently mangled on a non-strict server. mysqldump emits the same
	// line for the same reason; the e2e lane found it by restoring an emoji.
	if (to === 'mysql' && out.length > 0) out.unshift('SET NAMES utf8mb4;');

	const sql = out.join('\n');
	return {
		sql: sql === '' ? '' : `${sql}\n`,
		statements: out.length,
		...summary(state)
	};
}

/** the statements of a converted pg_dump, split by where they must replay */
interface PgParts {
	schema: string[];
	data: string[];
	indexes: string[];
}

export interface ConvertPgPartsResult extends Omit<ConvertResult, 'sql' | 'statements'> {
	/** the `CREATE TABLE` statements; they replay first */
	schemaSql: string;
	/** the row inserts */
	dataSql: string;
	/** the `CREATE INDEX` statements; they replay last */
	indexSql: string;
}

/**
 * Converts a plain-format pg_dump into SQLite in three parts instead of one string.
 *
 * A caller that holds a large dump in pieces cannot hand `convertDump` the whole thing: pg_dump puts
 * every `CREATE TABLE` ahead of the data and every key after it, and `COPY` rows are typed by the
 * table they land in. It converts the statements that are not data once, to get the tables and the
 * indexes, and then each piece of data together with those statements, keeping only `data`.
 */
export function convertPgParts(
	input: string,
	opts: Pick<ConvertOptions, 'skipUnsupported' | 'maxStatementChars'> = {}
): ConvertPgPartsResult {
	const state = newState({ from: 'pgsql', to: 'sqlite', ...opts });
	const parts = convertPg(state, input);
	const text = (lines: string[]) => (lines.length === 0 ? '' : `${lines.join('\n')}\n`);
	return {
		schemaSql: text(parts.schema),
		dataSql: text(parts.data),
		indexSql: text(parts.indexes),
		...summary(state)
	};
}

function summary(state: ConvertState) {
	return {
		tables: state.tables,
		indexes: state.indexes,
		rows: state.rows,
		skipped: state.skipped,
		lossy: state.lossy,
		maxStatementChars: state.maxStatementChars,
		overLimit: [...state.overLimit]
			.map(([table, m]) => ({ table, ...m }))
			.sort((a, b) => b.widest - a.widest)
	};
}

function newState(opts: ConvertOptions): ConvertState {
	const to = opts.to;
	return {
		opts: {
			...opts,
			splitRows: opts.splitRows ?? to === 'sqlite',
			skipUnsupported: opts.skipUnsupported ?? false
		},
		schema: new Map(),
		skipped: [],
		lossy: [],
		tables: [],
		indexes: 0,
		rows: 0,
		maxStatementChars: 0,
		overLimit: new Map(),
		// 0 or a negative value turns the ceiling off explicitly; absent means the target's default
		limit:
			opts.maxStatementChars === undefined
				? to === 'sqlite'
					? DO_STATEMENT_CHARS
					: null
				: opts.maxStatementChars > 0
					? opts.maxStatementChars
					: null
	};
}
