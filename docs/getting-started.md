# Getting Started

anachron needs PHP 8.3 or newer. Follow the section for the CMS the site runs: [Drupal](#drupal), [Joomla](#joomla) or [WordPress](#wordpress). Read [Refusals](refusals.md) for what behaves differently on each.

## Drupal

anachron runs a Drupal 7 module or theme on Drupal 11 without a rewrite, and it runs code that declares a newer core than the site on an older one, such as Drupal 11.5 classes on 11.4. The module still needs an `.info.yml` file, and the site needs to opt in to loading code that declares an older core.

1. Create a Drupal 11 site.
2. Add the package.
3. Copy the Drupal 7 modules and themes into the site.
4. Convert each `.info` file to `.info.yml`.
5. Turn on the legacy switches.
6. Enable the modules and migrate the data.

```sh
composer create-project drupal/recommended-project drupal
cd drupal
composer require drupflare/anachron
```

### Info Files

Rename `NAME.info` to `NAME.info.yml` and add `type`. With `anachron_ignore_core_requirement` on, an extension needs no `core_version_requirement`, and one that declares an older core still enables. The declared value stays in `anachron_core_requirement` on the extension's info array.

For a module:

```yaml
name: Example
type: module
```

A theme gets `type: theme`. Rename `template.php` to `THEME_NAME.theme`. Declare an asset library for the `stylesheets` the old `.info` file listed and attach it with a `libraries` entry.

#### Converting a Tree

`bin/convert-info.php` does the info step for a whole tree, such as a Drupal 7 distribution's profile directory.

```sh
php bin/convert-info.php profiles/example converted/example
```

It copies the source to the output directory and writes an `.info.yml` beside every `.info` file that has none. The `.info` files stay, because the layer reads their `files[]` lists. A JSON report on standard output lists each extension with its type, its dependencies and what the conversion dropped.

The type is `profile` when a `.profile` file sits beside the info file, `module` when a `.module` does, and `theme` when the info file has `engine`, `regions`, `stylesheets` or `base theme`. A theme with `template.php` and no `.theme` file gets a `NAME.theme` that requires it.

Dependencies lose their version constraints, because no extension here carries a Drupal 7 version. A dependency on `list` becomes `options` and one on `menu` becomes `menu_ui`. A dependency on a core module Drupal 11 removed (`number`, `field_sql_storage`, `overlay`, `color` and the others in `LegacyInfoConverter::REMOVED`) is dropped and reported. `stylesheets` and `scripts` are dropped and reported; declare a library for them by hand.

The script also wraps each top level `NAME_hook_info()` in `.module`, `.inc`, `.install`, `.profile` and `.theme` files. Drupal 7 read each entry's `group` with `isset()`, so an implementation could answer `'apps_server' => ''`. Drupal 11 indexes `$info['group']` while it compiles the container, and a string entry is a fatal that stops the site booting. The original function is renamed with an `_unnormalised` suffix and the wrapper under the old name returns every entry as an array with a string `group`. The report lists the files it wrapped under `hookInfoWrapped`.

A Drupal 7 contrib module that shares its machine name with a Drupal 11 core module, such as `views`, `media` or `link`, would shadow the core module if it were copied into a site. By default the script does not know the target's module list and converts it anyway, so the delivery step has to leave those out. With `--rename-core-collisions --collisions=<module>=<collisions.tsv>`, a module in `ModuleAliases::TABLE` is copied under its `anachron_` name and its colliding functions are renamed. A module that shares its directory with another aliased module, such as the `views` package, is not moved and is reported under `coreCollisionSkipped`. While the alias module is installed, the site resolves the Drupal 7 name to the alias. While it is not, the name keeps its core meaning (`ModuleAliases`).

### Switches

The switches are off by default, and a site that loads the package behaves like stock Drupal 11.

| key                                        | effect                                                                                                                                             |
| ------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------- |
| `anachron_ignore_core_requirement`         | enables extensions whose `core_version_requirement` excludes Drupal 11                                                                             |
| `anachron_ignore_newer_equivalent_updates` | drops equivalent-update records that a newer core minor wrote, so the update check does not refuse the host's own updates                          |
| `anachron_legacy_field_access`             | lets field items take Drupal 7 array access such as `$item['value']`                                                                               |
| `anachron_log_compatibility`               | `refused` (the default) logs each refused shim to the `anachron` channel at notice level, `all` adds the others at debug level, `off` logs nothing |
| `anachron_trace_phases`                    | logs the time and memory of each phase of a menu rebuild and of slow hooks to the `anachron` channel at notice level and to `error_log`            |

`anachron_ignore_core_requirement` can be set in `settings.php`. The package replaces core's info parser when Composer's autoloader loads it, and the parser reads the switch each time it parses a file. An installer that runs before `settings.php` exists sets `$GLOBALS['conf']` from the script that starts it.

```php
$GLOBALS['conf']['anachron_ignore_core_requirement'] = true;
```

`anachron_legacy_field_access` is read when the container builds, so `$GLOBALS['conf']` and `settings.php` both work.

```php
$settings['anachron_legacy_field_access'] = true;
```

Passing the version check says nothing about whether the code works. See [Caveats](caveats.md).

### Converting a Site's Database

`bin/convert-site.php` converts a Drupal 7 to 12 database into a freshly installed site. [Database Conversion](conversion.md) covers its options, report, settings and stored state.

## Joomla

anachron runs extensions written for Joomla 3 on Joomla 4 to 6, and runs Joomla 3.10, 4.4 and 5.4 cores on PHP 8.5.

1. Add the package with Composer. It also installs `drupal/core`, which a Joomla site does not use.
2. Require `src/Joomla/bootstrap.php` at the end of the site's `libraries/bootstrap.php`, after Composer's autoloader.
3. Rewrite each older extension, then install the rewritten copy.

```php
require_once '/path/to/vendor/autoload.php';
require_once '/path/to/vendor/drupflare/anachron/src/Joomla/bootstrap.php';
```

```sh
php bin/rewrite-syntax.php com_example com_example-rewritten --joomla
```

A core that runs on PHP 8.5 ahead of its own release is rewritten too, with `--php-only`, and needs `src/Php/polyfills.php` loaded before every request, installer included.

```ini
auto_prepend_file=/path/to/anachron/src/Php/polyfills.php
```

The [Joomla caveats](caveats.md#joomla) cover `sql_mode`, the reported version and Joomla 4.4 URLs.

## WordPress

anachron rewrites WordPress's PHP so that older cores and plugins run on PHP 8. It adds no WordPress functions.

1. Rewrite the core and each plugin into new directories.
2. Load the polyfills before every request.
3. Turn error display off; see [Errors on the Page](caveats.md#errors-on-the-page).

```sh
php bin/rewrite-syntax.php wordpress wordpress-rewritten --php-only
php bin/rewrite-syntax.php my-plugin my-plugin-rewritten --php-only
```

```ini
auto_prepend_file=/path/to/anachron/src/Php/polyfills.php
display_errors=0
```
