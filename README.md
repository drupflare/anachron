# 🕰️ anachron

> Runs legacy Drupal, Joomla, WordPress and PHP code on current platforms

[![Build](https://github.com/drupflare/anachron/actions/workflows/build.yml/badge.svg)](https://github.com/drupflare/anachron/actions/workflows/build.yml)
[![Coverage](https://github.com/drupflare/anachron/actions/workflows/coverage.yml/badge.svg)](https://github.com/drupflare/anachron/actions/workflows/coverage.yml)
[![Prettier](https://github.com/drupflare/anachron/actions/workflows/prettier.yml/badge.svg)](https://github.com/drupflare/anachron/actions/workflows/prettier.yml)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

Old code keeps calling the functions, hooks and classes it was written against, and anachron supplies
them on the newer platform. It works the other way too: newer APIs reach an older platform, so the
Drupal 11.5 classes load on a 11.4 site. It rewrites PHP 5.6 to 7.x source so it runs on PHP 8, adapts
Drupal 7 hooks and APIs to Drupal 11, and brings Joomla 3 extensions onto Joomla 4 to 6. WordPress code
gets the PHP rewrite.

> [!CAUTION]
> **Loading is not the same as working.** An extension can still call an API that was removed without
> a replacement. [Refusals](docs/refusals.md) lists every known difference from the original release,
> and [Caveats](docs/caveats.md) covers the behavior a host has to know about.

---

## 📋 Table of Contents

- [Compatibility](#-compatibility)
- [Tested](#-tested)
- [Installation](#-installation)
- [How It Loads](#-how-it-loads)
- [Drupal Switches](#%EF%B8%8F-drupal-switches)
- [PHP Compatibility](#-php-compatibility)
- [TypeScript Module](#-typescript-module)
- [Testing](#-testing)
- [Documentation](#-documentation)
- [Related Repositories](#-related-repositories)
- [Contributing](#-contributing)
- [License](#-license)

---

## 🧩 Compatibility

| Code                       | Written for               | Runs on             | What anachron does                                  |
| -------------------------- | ------------------------- | ------------------- | --------------------------------------------------- |
| Drupal modules and themes  | Drupal 7, 8, 9, 10 and 11 | Drupal 11.3+ and 12 | hook, route, field, block, form and theme bridges   |
| Joomla extensions          | Joomla 3, 4 and 5         | Joomla 4, 5 and 6   | removed classes and calls, install SQL, PHP rewrite |
| Joomla core                | Joomla 3.10, 4.4 and 5.4  | PHP 8.5             | PHP rewrite                                         |
| WordPress core and plugins | WordPress 4.7 to 7.2      | PHP 8.5             | PHP rewrite; no WordPress functions are added       |
| PHP libraries and scripts  | PHP 5.6 to 7.x            | PHP 8.3+            | removed functions and syntax, changed comparisons   |

anachron needs PHP 8.3 or newer. The Composer package requires `drupal/core` 11.3 or newer, so it
installs Drupal's core on a Joomla or WordPress project too.

---

## ✅ Tested

CI runs these on every commit.

- **Mixed Drupal versions.** Fixture modules written for Drupal 7, 8, 9, 10 and 11 answer on one site.
- **Class loading.** Every class loads against Drupal 11.4.11, 11.5.1 and 12.0.1, Joomla 3.10.12,
  4.4.14, 5.4.12 and 6.2.0, and WordPress 4.7.40, 4.9.36, 5.9.21, 6.9.12 and 7.2.
- **Real Joomla sites.** K2, JEA, Testimonials, Weblinks and a fixture component install and render on
  Joomla 5.4 and 6.2. On Joomla 4.4, K2, JEA and the fixture pass; Testimonials and Weblinks hit
  limits of Joomla 4.4 itself.
- **Side-by-side sites.** WordPress 4.7, 4.9, 5.9, 6.9 and 7.2, and Joomla 3.10, 4.4 and 5.4, are each
  installed twice: the shipped code on an older PHP and the rewritten code on PHP 8.5. The same pages
  are read from both, signed out and as an administrator, and their visible text has to match.
- **PHP behavior.** Cases run on PHP 5.6 through 8.4 natively and through anachron on 8.5, and the
  output has to match or be listed as a known difference.

The side-by-side comparison reads pages and signs in. It does not compare form submissions.

---

## 📦 Installation

### Drupal

```sh
composer require drupflare/anachron
```

Copy the legacy module into the site and rename its `NAME.info` file to `NAME.info.yml`, adding
`type`. A module that declares an older core needs the version switch below to enable.

### Joomla

Require `src/Joomla/bootstrap.php` at the end of the site's `libraries/bootstrap.php`, with
Composer's autoloader loaded. Rewrite an older extension before installing it:

```sh
php bin/rewrite-syntax.php com_example com_example-rewritten --joomla
```

### WordPress

Rewrite the core and the plugins, and load the polyfills before every request:

```sh
php bin/rewrite-syntax.php wordpress wordpress-rewritten --php-only
```

```ini
auto_prepend_file=/path/to/anachron/src/Php/polyfills.php
```

[Getting Started](docs/getting-started.md) has the full steps for each.

---

## 🔧 How It Loads

Composer loads two files from `autoload.files`: `src/Php/polyfills.php`, which names no CMS, and
`src/composer.php`, which loads the layer of whichever CMS is running. On Drupal that is three files
under `src/Drupal/`; on Joomla it is `src/Joomla/bootstrap.php`; anywhere else it is nothing.

| Layer  | Path         | What it does                                                              |
| ------ | ------------ | ------------------------------------------------------------------------- |
| PHP    | `src/Php`    | defines functions PHP removed and rewrites removed or changed syntax      |
| Drupal | `src/Drupal` | Drupal 7 functions, globals, `hook_menu`, field, block, form, theme layer |
| Joomla | `src/Joomla` | Joomla 3 classes, call and SQL rewrites, patches to Joomla's own classes  |
| TS     | `ts`         | the same source rewrites for a host that is not running PHP               |

On Joomla, the bootstrap restores behavior that lives inside Joomla's own classes, such as writable
`MenuItem::$params` and `JFactory::getURI()`, and sets an empty `sql_mode` as Joomla 3 did. On Drupal,
a service provider decorates the core services that Drupal 7 code has to see differently. Every
function is guarded with `function_exists()`, so one that the platform still defines wins.

The Drupal layer started as a copy of [Retrofit](https://github.com/retrofit-drupal/retrofit) and is
ported to Drupal 11.4 and 12.

---

## ⚙️ Drupal Switches

Two switches are off by default, so a site that loads the package behaves like stock Drupal.

| key                                | effect                                                                 |
| ---------------------------------- | ---------------------------------------------------------------------- |
| `anachron_ignore_core_requirement` | enables extensions whose `core_version_requirement` excludes Drupal 11 |
| `anachron_legacy_field_access`     | lets field items take Drupal 7 array access such as `$item['value']`   |

```php
$settings['anachron_ignore_core_requirement'] = true;
$settings['anachron_legacy_field_access'] = true;
```

With the version switch on, the declared value stays in `anachron_core_requirement` on the
extension's info array, so a report can say which extensions ran past what they declared. An installer
that runs before `settings.php` exists sets `$GLOBALS['conf']` from the script that starts it.

---

## 🐘 PHP Compatibility

`src/Php` defines functions that PHP removed, such as `each()` and `get_magic_quotes_gpc()`, only when
the host has not defined them. `Drupflare\Anachron\Php\SyntaxRewriter::rewrite()` takes PHP source and
returns it with removed syntax replaced, keeping the line count.
[Delivery Tools](docs/delivery.md#rewrite-syntaxphp) lists what it changes.

`create_function()` and the `mysql_*` family are not defined. The first needs `eval`, and the second
needs a database connection the host owns. The rewriter turns a `create_function()` call with literal
arguments into a closure. Any other call reads a gettext plural rule or a literal prefix, and throws
for the rest.

---

## 🧰 TypeScript Module

`@drupflare/anachron` is the npm package. It holds the delivery-time rewrites in TypeScript, so a host
that is not running PHP can prepare legacy code before it reaches a site. The package's tests hold it
to the PHP classes' output byte for byte.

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

`@drupflare/anachron/db` converts MySQL and PostgreSQL dumps to SQLite, for bringing an existing
site's data across. The [TypeScript page](docs/typescript.md) lists the exports.

---

## 🧪 Testing

PHPUnit has three groups of suites.

| suite         | what it covers                                                           |
| ------------- | ------------------------------------------------------------------------ |
| `unit`        | the PHP layer, the rewriter and each CMS layer's classes in isolation    |
| `integration` | the Drupal layer inside a kernel test, with the container and a database |
| `legacy-*`    | old code on a current core, one suite each for Drupal, Joomla, WordPress |

```sh
composer install
./vendor/bin/phpunit --testsuite unit,integration
./vendor/bin/phpunit --testsuite legacy-drupal --display-skipped
./vendor/bin/phpunit --testsuite legacy-wordpress
JOOMLA_ROOT=/path/to/joomla ./vendor/bin/phpunit --testsuite legacy-joomla
```

These need Docker:

```sh
bun run scripts/joomla/rows.ts --third-party       # extensions on a real Joomla site
bun run scripts/wordpress/rows.ts                  # plugins on a real WordPress site
bun run scripts/differential/sites.ts --cms joomla # shipped and rewritten sites, side by side
```

`bun test tests/ts` runs the TypeScript tests, and
`php tests/load-classes.php <root> [--cms drupal|joomla|wordpress]` loads every class against a CMS
tree.

---

## 📚 Documentation

| Page                                                 | What it covers                                              |
| ---------------------------------------------------- | ----------------------------------------------------------- |
| [Getting Started](docs/getting-started.md)           | setup for Drupal, Joomla and WordPress                      |
| [Refusals](docs/refusals.md)                         | every difference from the original release, with the reason |
| [Caveats](docs/caveats.md)                           | behavior a host or module author has to know about          |
| [Claims](docs/claims.md)                             | what is claimed for legacy code, with the evidence          |
| [Port Rules](docs/port-rules.md)                     | where safety wins over exact behavior                       |
| [Database Conversion](docs/conversion.md)            | converting a Drupal 7 to 12 database into a new site        |
| [Delivery Tools](docs/delivery.md)                   | the `bin/` scripts that convert, rewrite and scan a tree    |
| [TypeScript Package](docs/typescript.md)             | the npm package and its exports                             |
| [Return Types](docs/return-types.md)                 | the return type rewrite                                     |
| [Namespaced Functions](docs/namespaced-functions.md) | functions that live under anachron's namespace              |
| [Technical Report](TECHNICAL_REPORT.md)              | what the legacy code looks like, and what was measured      |

[Security Policy](SECURITY.md) says how to report a vulnerability. `bun run docs` builds the site and
the API reference.

---

## 🔗 Related Repositories

| Repository                                                      | What it is                                                            |
| --------------------------------------------------------------- | --------------------------------------------------------------------- |
| [`drupflare/worker`](https://github.com/drupflare/worker)       | the site: the Worker and Durable Object that anachron is tested on    |
| [`drupflare/drupflare`](https://github.com/drupflare/drupflare) | the Drupal module that satisfies platform needs with Workers bindings |
| [`drupflare/rom`](https://github.com/drupflare/rom)             | the Drupal database driver for Durable Object SQLite                  |

anachron does not require any of them.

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

Files copied from other projects carry their own notice in `NOTICE`. `bun run import:retrofit` refuses
a second run, so change the copied files in place.

---

## 📄 License

MIT (c) Gregory Mitchell 2026. See [LICENSE](LICENSE). Retrofit's MIT notice is in [NOTICE](NOTICE).
