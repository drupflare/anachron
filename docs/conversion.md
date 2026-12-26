# Database Conversion

`bin/convert-site.php` converts a Drupal 7 to 12 database into a freshly installed site. The new site needs the old site's contrib and custom modules and themes in its tree before you run it.

```sh
php vendor/drupflare/anachron/bin/convert-site.php /srv/site/web source.sqlite
php vendor/drupflare/anachron/bin/convert-site.php --replace /srv/site/web source.sqlite
```

The source is a SQLite file. The script refuses a target that already has nodes, files or terms. With `--replace` it first deletes the target's comments, nodes, terms, media, custom blocks, menu links, aliases and file records; the files on disk stay.

It prints one JSON report and exits 0, exits 1 with `error` and `trail` when conversion stops, and exits 2 on a usage error. After converting, it runs itself again with `--rebuild` to clear caches and rebuild node access in a new process.

| report key | holds                                                        |
| ---------- | ------------------------------------------------------------ |
| `version`  | the source's Drupal major version                            |
| `modules`  | the modules enabled                                          |
| `switches` | switches the converted site must keep on                     |
| `entities` | Drupal 7: entities made, by type                             |
| `fields`   | Drupal 7: entities written, by entity type, bundle and field |
| `config`   | Drupal 8 and later: configuration objects written            |
| `tables`   | rows copied, by table                                        |
| `skipped`  | everything left behind, each with its reason                 |

## Drupal 7 Sources

`src/Drupal/Migrate/DrupalSevenContent.php` reads the core tables itself and does not use core's migration modules. It makes settings, roles, accounts, text formats, content types, vocabularies, terms, nodes with their revisions, comments, image styles, menus, menu links and custom blocks. Ids are kept.

`src/Drupal/Migrate/DrupalSevenContribData.php` then copies the tables each module's `hook_schema()` declares, the variables, the fields with their displays, and the field values.

The converter enables the source's enabled modules plus `phpass`, `block_content`, `menu_link_content`, `menu_ui` and `path_alias`. `ckeditor`, `list` and `menu` become `ckeditor5`, `options` and `menu_ui`.

These do not carry over as they were:

- A format that lost a filter, and has no filter that restricts HTML, shows its markup escaped.
- A block whose visibility was decided by PHP, or by roles that did not convert, is not placed.
- Blocks that a module provides are not placed. Only custom blocks are.

## Drupal 8 and Later Sources

`SiteConverter` enables what `core.extension` lists, writes the configuration through core's config entities, then replaces each content table with the source's rows. A CKEditor 4 editor gets a CKEditor 5 toolbar built from its text format, so its layout is not kept.

## Settings

A converted Drupal 7 site needs `anachron_ignore_core_requirement` in `settings.php`, because its modules declare no core version. The report names it under `switches`. [Switches](getting-started.md#switches) lists every key.

```php
$settings['anachron_ignore_core_requirement'] = true;
```

## Stored State

The converter adds no database tables and no configuration schema. These Drupal 7 facts have no place in Drupal 11 configuration, so they are kept in the State API:

| state key                          | holds                                        | read by                           |
| ---------------------------------- | -------------------------------------------- | --------------------------------- |
| `anachron.d7_role_ids`             | the role id each Drupal 7 role number became | `user_role_load()` given a number |
| `anachron.d7_node_base`            | the base module of each content type         | `node_hook()`                     |
| `anachron.field_settings.FIELD`    | field settings core's schema does not know   | the Drupal 7 field functions      |
| `anachron.pending_field_instances` | instances whose bundle does not exist yet    | run when the bundle is created    |

Deleting state, or copying a converted database without its `key_value` table, loses them.

## Dumps From MySQL and PostgreSQL

The npm package turns a dump into SQLite statements.

```ts
import { convertDumpBytes } from '@drupflare/anachron/db';

const { sql, skipped, lossy, overLimit } = convertDumpBytes(bytes, { from: 'mysql', to: 'sqlite' });
```

| option              | effect                                                                                        |
| ------------------- | --------------------------------------------------------------------------------------------- |
| `from`, `to`        | `mysql`, `pgsql` or `sqlite`                                                                  |
| `splitRows`         | one `INSERT` per row; on by default into SQLite                                               |
| `skipUnsupported`   | records a statement it cannot convert in `skipped` instead of refusing the dump               |
| `maxStatementChars` | refuses wider statements; 100,000 into SQLite by default, which is the Durable Object's limit |

Raise `maxStatementChars` for a source you will convert on a machine, so cache rows and large fields are not dropped. A refusal throws `ConvertError`.

## Carrying Contrib Data Alone

`DrupalSevenContribData` also runs by itself, with the old database added as a second connection.

```php
use Drupal\Core\Database\Database;
use Drupflare\Anachron\Drupal\Migrate\DrupalSevenContribData;

$carry = new DrupalSevenContribData(
  Database::getConnection('default', 'migrate'),
  Database::getConnection(),
);
$report = $carry->carry();
```

Run this way it never overwrites what the site already has.
