# 🕰️ anachron

> Runs legacy Drupal, Joomla and PHP code on a current platform

[![Build](https://github.com/drupflare/anachron/actions/workflows/build.yml/badge.svg)](https://github.com/drupflare/anachron/actions/workflows/build.yml)
[![Coverage](https://github.com/drupflare/anachron/actions/workflows/coverage.yml/badge.svg)](https://github.com/drupflare/anachron/actions/workflows/coverage.yml)
[![Prettier](https://github.com/drupflare/anachron/actions/workflows/prettier.yml/badge.svg)](https://github.com/drupflare/anachron/actions/workflows/prettier.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Old modules keep calling the functions and hooks they were written against, and anachron supplies
them on Drupal 11. It defines the functions PHP removed, adapts Drupal 7 hooks, routes, fields and
forms to their Drupal 11 equivalents, and lets a site enable extensions that declare an older core.
It also runs Joomla 3 extensions on Joomla 4 to 6, and rewrites PHP 5.6 to 7.x code, WordPress
included, so it runs on PHP 8.

> [!IMPORTANT]
> **Requires PHP 8.3 or newer and Drupal 11.3 or newer.** Every class loads against Drupal
> 11.4.11, 11.5.1 and 12.0.1. The kernel tests run on Drupal 11.4.

> [!CAUTION]
> **Passing the version check says nothing about whether the code works.** A module that enables
> can still call an API Drupal removed without a replacement. The [legacy suite](#-testing) runs
> fixture modules from Drupal 7 through 10 and reports each such API as a skipped test with its
> reason.

---

## 📋 Table of Contents

- [What It Provides](#-what-it-provides)
- [How It Loads](#-how-it-loads)
- [Installation](#-installation)
- [TypeScript Module](#-typescript-module)
- [Legacy Sites](#%EF%B8%8F-legacy-sites)
- [PHP Compatibility](#-php-compatibility)
- [Testing](#-testing)
- [Documentation](#-documentation)
- [Related Repositories](#-related-repositories)
- [Contributing](#-contributing)
- [License](#-license)

---

## 🧩 What It Provides

| Layer  | Path         | What it does                                                                        |
| ------ | ------------ | ----------------------------------------------------------------------------------- |
| PHP    | `src/Php`    | defines functions PHP removed, under their original names, when the host lacks them |
| PHP    | `src/Php`    | rewrites removed syntax such as `$string{0}` to `$string[0]` with the PHP tokenizer |
| Drupal | `src/Drupal` | Drupal 7 functions, globals, `hook_menu`, field, block and form hooks, theme layer  |
| Drupal | `src/Drupal` | opt-in switches for the version check and for Drupal 7 field array access           |
| TS     | `ts`         | adds return types and renames core-colliding functions, in an npm package           |

`src/Php` names no CMS, so it can move to its own package. `src/Drupal` started as a copy of
[Retrofit](https://github.com/retrofit-drupal/retrofit) and is ported to Drupal 11.4 and 12.

---

## 🔧 How It Loads

Composer loads two files from `autoload.files`: `src/Php/polyfills.php`, which names no CMS, and
`src/composer.php`, which loads the layer of whichever CMS is running. On Drupal that is three files
under `src/Drupal/`; on Joomla it is `src/Joomla/bootstrap.php`; anywhere else it is nothing. A
Joomla host that boots after Composer requires `src/Joomla/bootstrap.php` itself.

Require the Joomla file before the application is built; the end of `libraries/bootstrap.php` works.
Loaded there it also gives extensions Joomla 3 behavior that lives inside Joomla's own classes:
`MenuItem::$params` can be read and written, `JFactory::getURI()`, `getXml()`, `getAcl()` and
`getEditor()` exist again, views have `assign()` and `assignRef()`, `ParseRoute` functions need not
consume their segments, the application has a document before dispatch, and the MySQL drivers default
to an empty `sql_mode`. The database then trims or converts a bad value instead of refusing the
query. On a Joomla 3 core the file adds only the PHP polyfills.

On Drupal, `bootstrap.php` registers `Drupflare\Anachron\Drupal\Provider` as a container service provider through
`$GLOBALS['conf']['container_service_providers']['retrofit']`, and the provider decorates the core
services that Drupal 7 code needs to see differently: the info parser, the menu link, local task
and local action managers, the theme registry, the library discovery, the field type manager, the
form builder, the entity type manager and the permission provider, among others.

Every function is guarded with `function_exists()`, so a function that core still defines wins.

---

## 📦 Installation

```sh
composer require drupflare/anachron
```

Copy the legacy module into the site and rename its `NAME.info` file to `NAME.info.yml`, adding
`type`. A module that declares an older core needs the version switch below to enable. The
[getting started page](docs/getting-started.md) lists the steps for modules and themes.

---

## 🧰 TypeScript Module

`@drupflare/anachron` is the npm package. It holds the delivery-time rewrites in TypeScript, so a
host that is not running PHP can prepare legacy code before it reaches a site. The PHP class
`ReturnTypeRewriter` is the reference, and the package's tests hold the TypeScript to its output
byte for byte.

```sh
bun add @drupflare/anachron
```

```ts
import { rewriteSource } from '@drupflare/anachron';

const source = `<?php
class Rows implements Countable {
	public function count() { return 0; }
}
`;

const { code, added } = rewriteSource(source);
// code now declares count(): int, and added is 1
```

`addReturnTypes` does the same for every file of a delivery and reports what it changed and what
it left alone. `renameCollisions` renames the functions a legacy module defines under a name
Drupal 11 core already defines, together with their calls and the strings that name them as
callbacks. The [TypeScript page](docs/typescript.md) lists the exports.

`@drupflare/anachron/db` converts MySQL and PostgreSQL dumps to SQLite, for bringing an existing
site's data across.

---

## ⚙️ Legacy Sites

Two switches are off by default, so a site that loads the package behaves like stock Drupal 11.

| key                                | effect                                                                 |
| ---------------------------------- | ---------------------------------------------------------------------- |
| `anachron_ignore_core_requirement` | enables extensions whose `core_version_requirement` excludes Drupal 11 |
| `anachron_legacy_field_access`     | lets field items take Drupal 7 array access such as `$item['value']`   |

With the version switch on, an extension needs no `core_version_requirement`. The declared value
stays in `anachron_core_requirement` on the extension's info array, so a report can say how many
extensions ran past what they declared.

Both switches can be set in `settings.php`. An installer that runs before that file exists sets
`$GLOBALS['conf']` from the script that starts it.

```php
$settings['anachron_ignore_core_requirement'] = true;
$settings['anachron_legacy_field_access'] = true;
```

Wrapping a field item hides the interfaces of the item underneath, which is why the field switch
is opt-in.

---

## 🐘 PHP Compatibility

`src/Php` defines functions that PHP removed, only when the host has not defined them.

| function                     | behavior                                                                    |
| ---------------------------- | --------------------------------------------------------------------------- |
| `each()`                     | returns the current key and value, advances the pointer, false past the end |
| `get_magic_quotes_gpc()`     | false                                                                       |
| `get_magic_quotes_runtime()` | false                                                                       |
| `set_magic_quotes_runtime()` | true when asked to disable, false when asked to enable                      |

`create_function()` and the `mysql_*` family are not defined. The first needs `eval`, and the
second needs a database connection the host owns. The rewriter turns a `create_function()` call with
literal arguments into a closure. Any other call goes to `legacy_create_function()`, which reads a
gettext plural rule or a literal prefix without `eval` and throws for anything else.

`Drupflare\Anachron\Php\SyntaxRewriter::rewrite()` takes PHP source and returns it with removed
syntax replaced. It uses `token_get_all()` alone and keeps the line count.
[Delivery Tools](docs/delivery.md#rewrite-syntaxphp) lists what it changes.

---

## 🧪 Testing

PHPUnit has three suites.

| suite         | what it covers                                                           |
| ------------- | ------------------------------------------------------------------------ |
| `unit`        | the PHP layer, the rewriter and the Drupal layer's classes in isolation  |
| `integration` | the Drupal layer inside a kernel test, with the container and a database |
| `legacy-*`    | old code on a current core, one suite each for Drupal, Joomla, WordPress |

```sh
composer install
./vendor/bin/phpunit --testsuite unit,integration
./vendor/bin/phpunit --testsuite legacy-drupal --display-skipped
./vendor/bin/phpunit --testsuite legacy-wordpress
JOOMLA_ROOT=/path/to/joomla ./vendor/bin/phpunit --testsuite legacy-joomla
```

`bun run scripts/joomla/rows.ts` and `bun run scripts/wordpress/rows.ts` start a real site in
Docker and request its pages.

`bun test tests/ts` runs the TypeScript module's tests. They compare the rewrite with answers
recorded from the PHP class, and `bun run gen:check` fails when the recorded answers or the
generated core table no longer match PHP.

`php tests/load-classes.php <root> [--cms drupal|joomla|wordpress]` loads every class against a CMS
tree, one process per class, because a class that extends something core removed passes a lint run
and fatals on first use. CI runs it against Drupal 11.4.11, 11.5.1 and 12.0.1, Joomla 3.10.12,
4.4.14, 5.4.12 and 6.2.0, and WordPress 4.7.40, 4.9.36, 5.9.21, 6.9.12 and 7.2.

---

## 📚 Documentation

- [Documentation](docs/README.md): getting started, return types, claims, caveats and refusals
- [Technical Report](TECHNICAL_REPORT.md): what the legacy code looks like, and what each count and timing measured
- [Security Policy](SECURITY.md): what counts as a vulnerability and how to report one
- API reference: built from the source docblocks with `bun run docs`

---

## 🔗 Related Repositories

| Repository                                                      | What it is                                                                          |
| --------------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| [`drupflare/worker`](https://github.com/drupflare/worker)       | the site: the Worker, the Durable Object and the batches anachron is tested against |
| [`drupflare/drupflare`](https://github.com/drupflare/drupflare) | the Drupal module that satisfies platform needs with Workers bindings               |
| [`drupflare/rom`](https://github.com/drupflare/rom)             | the Drupal 11 database driver for Durable Object SQLite                             |

anachron does not require any of them. It runs on any Drupal 11 site.

---

## 🤝 Contributing

```sh
composer install
bun install

bun run lint      # php -l over every file
bun run lint:php  # phpcs
bun run analyze   # phpstan level 5
bun run test      # phpunit, the tooling tests, then the TypeScript tests
bun run build     # tsc into dist/
bun run gen:check # generated table and goldens against PHP
bun run test:classes /path/to/drupal
bun run boundary # src/Php may not name a CMS
bun run docs     # the docs site into typedoc/
bun run prettier:check
```

Files copied from other projects carry their own notice in `NOTICE`. `bun run import:retrofit`
refuses a second run, so change the copied files in place.

---

## 📄 License

MIT (c) Gregory Mitchell 2026. See [LICENSE](LICENSE). Retrofit's MIT notice is in
[NOTICE](NOTICE).
