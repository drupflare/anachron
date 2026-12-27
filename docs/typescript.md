# TypeScript Package

`@drupflare/anachron` is the TypeScript half of anachron. It ports two PHP rewrites to code that runs where PHP does not, such as a Worker that delivers module files to a site. One adds the return types a current Drupal core requires to the methods of legacy modules. The other renames functions a module defines under a name the host already defines. The PHP classes `ReturnTypeRewriter` and `CollisionRenamer` are the references, and the package is held to their output byte for byte. [Return Types](return-types.md) describes what the first rewrite changes and refuses.

```sh
npm install @drupflare/anachron
```

The package is ESM only and has one entry point, `@drupflare/anachron`.

## One Call

`adaptTree(files, options?)` brings the modules, themes and profiles of a Drupal 7 to 12 site onto the shipped core. It converts Drupal 7 `.info` files, renames the modules whose names Drupal 11 core now uses, rewrites removed syntax and adds return types. A Drupal 7 caller outside an alias directory calls a core name that a renamed module also declares through `anachron_via_NAME`, which runs the renamed function when a module provides it and core's function otherwise.

```ts
import { adaptTree } from '@drupflare/anachron';

const { files, switches, report } = adaptTree(source, { composerLock });
```

`source` maps each path to the file's content as one string. Pass every file of the extensions, binaries included, and no core or vendor files. The call returns a new map and leaves `source` alone.

An extension whose `core_version_requirement` admits only Drupal 11 or later (`^11`, `>=11`, `^11 || ^12`) comes back byte for byte. Its classes still count as parents when a rewritten module extends them.

| Result     | What it is                                                                  |
| ---------- | --------------------------------------------------------------------------- |
| `files`    | every file, at its new path if a module was renamed                         |
| `core`     | the `drupal/core` version of `composerLock`, or null without one            |
| `switches` | the `$settings` keys the site must set to `true`                            |
| `report`   | what changed and what was refused, under `info`, `syntax` and `returnTypes` |

With `composerLock`, the call throws when its `drupal/core` is outside `^11.3 || ^12`. The same input always gives the same output for one `LOAD_VERSION`, so use it in a cache key.

The site that runs the result also needs anachron's PHP package: `src/`, `bin/` and `composer.json` from this npm package.

## Exports

| Export                                                                                    | What it is                                                                        |
| ----------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------- |
| `rewriteSource(code, index?, refusals?, table?)`                                          | rewrites one PHP source and returns `{ code, added }`                             |
| `indexClasses(code)`                                                                      | maps each named class a source declares to its parent and interfaces              |
| `addReturnTypes(files, report, held?, table?)`                                            | rewrites the extension files of a delivery, indexing the whole module first       |
| `emptyReport()`, `addWritten(into, from, written)`, `receiptOf(report)`                   | build, merge and summarize the report `addReturnTypes` fills                      |
| `REFUSALS_LISTED`                                                                         | the number of refusals a receipt lists, 25                                        |
| `returnTypesOff(env)`                                                                     | true when `env.ANACHRON_RETURN_TYPES` is `off`, which switches the rewrite off    |
| `CORE_TABLE`                                                                              | the table of core signatures the rewrite uses by default                          |
| `renameCollisions(files, names, options?)`                                                | renames the listed functions in every file of one module                          |
| `HOOK_DISPATCHERS`                                                                        | the functions whose string arguments name a hook, which the rename never changes  |
| `rewriteSyntax(source, options?)`                                                         | rewrites removed PHP syntax and returns `{ code, refused }`                       |
| `D7_ARRAY_CALLS`                                                                          | the calls `rewriteSyntax` sends to `legacy_` helpers when passed as `legacyCalls` |
| `rewriteCalls(source)`                                                                    | sends the calls Joomla 6 removed to `Joomla\Calls`                                |
| `rewriteJoomlaVersion(source, joomla3, installer?)`                                       | rewrites the version a Joomla package reads                                       |
| `isJoomlaManifest`, `isJoomla3`, `namesJoomla4`, `joomla3Governs`                         | decide whether a file belongs to a package written for Joomla 3                   |
| `rewriteDeprecations(code, options?)`                                                     | rewrites the forms PHP 8.0 to 8.5 deprecate, as `rewrite-syntax.php` does         |
| `DeprecationOptions`, `DeprecationRefused`, `DeprecationResult`                           | the types `rewriteDeprecations` takes and returns                                 |
| `tokenize(code)`                                                                          | a lossless PHP tokenizer; joining the token texts gives the input back            |
| `ClassInfo`, `ModuleSource`, `PhpToken`, `Refusal`, `ReturnTypeReport`, `ReturnTypeTable` | the types the return type functions take and return                               |
| `CollisionOptions`, `CollisionRefused`, `CollisionRenamed`, `CollisionResult`             | the types `renameCollisions` takes and returns                                    |

`rewriteSource` needs only the source. Pass `index`, a map from class name to `{ extends, implements }` built with `indexClasses`, when a class extends another class of the same module in a different file. A method the rewrite covers but cannot prove is safe stays as written, and its class, method, line and reason go into `refusals`.

`addReturnTypes` takes objects with a `path` and a `source`. It rewrites only paths under `modules/`, `themes/` or `profiles/` that end in `.php`, `.module`, `.inc`, `.install`, `.theme`, `.engine` or `.profile`, returns every file in the order it received them, and adds what it did to the report. A source with no method name the table covers is never tokenized.

`renameCollisions` takes an object that maps each path in the module to its source, and the names to rename. It renames each declaration, each plain or global-qualified call, and each string literal that names a listed function, because legacy code names callbacks with strings. The new name is `anachron_` plus the old one unless `options.prefix` says otherwise. It leaves method calls, namespaced names and strings passed to a hook dispatcher alone, and lists an import of a renamed function under `refused`.

## Examples

`rewriteSource` adds the type core declares:

```ts
import { rewriteSource } from '@drupflare/anachron';

const source = `<?php
class Rows implements \\Countable {
	public function count() {
		return 3;
	}
}
`;

const refusals = [];
const { code, added } = rewriteSource(source, new Map(), refusals);

console.log(code);
console.log(added, refusals);
```

The output has `count(): int` in place of `count()`, an `added` of 1 and no refusals. The line count does not change.

`addReturnTypes` works on a delivery and keeps a report:

```ts
import { addReturnTypes, emptyReport, receiptOf } from '@drupflare/anachron';

const files = [
  {
    path: 'modules/rows/rows.module',
    source:
      '<?php\nclass Rows implements \\Countable {\n\tpublic function count() { return 3; }\n}\n'
  },
  { path: 'modules/rows/README.txt', source: 'Rows' }
];

const report = emptyReport();
const out = addReturnTypes(files, report);

console.log(out.map((file) => file.path));
console.log(receiptOf(report));
```

Both files come back in the order given, `rows.module` with its return type added. The receipt is `{ files: 1, methods: 1, refused: 0, refusals: [] }`.

`renameCollisions` renames a function and the calls to it:

```ts
import { renameCollisions } from '@drupflare/anachron';

const files = {
  'views.module':
    '<?php\nfunction views_get_view($name) {}\nfunction views_page() { return views_get_view("a"); }\n'
};

const { files: out, renamed, refused } = renameCollisions(files, ['views_get_view']);

console.log(out['views.module']);
console.log(
  renamed.map((row) => `${row.kind} ${row.from} -> ${row.to}`),
  refused
);
```

The declaration and the call both become `anachron_views_get_view`, `renamed` lists the two rows, and `refused` is empty.

## WordPress and Joomla

The CLI's `--php-only` rewrite is one call per file:

```ts
import { D7_ARRAY_CALLS, rewriteSyntax } from '@drupflare/anachron';

const { code, refused } = rewriteSyntax(source, {
  deprecations: {},
  legacyCalls: D7_ARRAY_CALLS,
  numericComparisons: true
});
```

For a Joomla package, pass `code` on to `rewriteCalls`, then to `rewriteJoomlaVersion`. `joomla3` is what the nearest manifest says, and false for a package where any file outside `vendor/` matches `namesJoomla4`. `installer` is true for the file a manifest names in `<scriptfile>`.

## Database Dumps

`@drupflare/anachron/db` turns a MySQL or PostgreSQL dump into SQLite SQL. `convertDumpBytes` reads the charset the dump declares, and `convertPgParts` takes a PostgreSQL dump split into parts.

```ts
import { readFileSync } from 'node:fs';
import { convertDumpBytes } from '@drupflare/anachron/db';

const result = convertDumpBytes(readFileSync('dump.sql'), { from: 'mysql', to: 'sqlite' });
// result.sql is the SQLite script; result.skipped and result.lossy say what did not carry over
```

A statement wider than 100,000 characters is refused by default, which is what a Durable Object accepts. Raise `maxStatementChars` when the output is a file that `convert-site.php` will read.

## Goldens

The PHP classes decide what the right output is, so the package never states an expected result by hand. `tests/fixtures/return-types/cases.json`, `tests/fixtures/collisions/cases.json` and `tests/fixtures/deprecations/cases.json` hold the inputs. The `expected.json` beside each holds what the PHP class answered for every case, and the matching test in `tests/ts/` requires the TypeScript output to match every answer, refusals included. The table in `ts/generated/core-return-types.ts` is read from the PHP class `CoreReturnTypes` the same way.

```sh
bun run gen:check
bun run gen:return-types
bun run gen:collisions
bun run gen:deprecations
```

`gen:check` runs PHP and fails when the generated table or any `expected.json` disagrees with the PHP source. `gen:return-types`, `gen:collisions` and `gen:deprecations` rewrite those files after a change to the PHP. All four need `php` on the path.

## Building

`bun run build` compiles `ts/` into `dist/` with declarations and source maps, which is what the package publishes. The API reference is generated from the TSDoc comments in `ts/` and published with these pages.
