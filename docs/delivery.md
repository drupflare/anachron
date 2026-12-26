# Delivery Tools

Four PHP scripts under `bin/` prepare a legacy tree before a site loads it. Three copy a directory and change the copy. The fourth reads a directory and reports. None of them writes to its source.

Each copying script takes a source directory and an output directory, refuses to write into an output directory that already has files, and prints a JSON report on standard output. A bad argument exits with status 2 and a usage line on standard error. The scripts load the classes they need from `src/`, so they run from a checkout without the Composer autoloader.

## convert-info.php

```sh
php bin/convert-info.php <source directory> <output directory>
```

Copies a Drupal 7 tree and writes a `NAME.info.yml` beside every `NAME.info` file that has none. The `.info` files stay, because the Drupal layer reads their `files[]` lists. The script picks `module`, `theme` or `profile` from the files beside the info file and the keys in it, converts the dependencies, and drops what Drupal 11 cannot use. A dependency on a core module Drupal 11 renamed is mapped, one on a removed core module is dropped, and a version constraint on a dependency is cut. A theme with a `template.php` and no `NAME.theme` gets a `NAME.theme` that requires `template.php`, so a module that includes `template.php` itself does not declare its functions twice.

It also wraps each top-level `NAME_hook_info` function in the module's PHP files. The original keeps its body under a new name, and a wrapper with the old name passes the answer through `LegacyHookInfo::normalise()`, because Drupal 11 fails on an entry that Drupal 7 accepted.

The report lists the number of files, the files whose `hook_hook_info` was wrapped, and for each converted extension its name, path, type, dependencies and what the conversion dropped.

Two flags move a module that shares its machine name with a core module of Drupal 11.

```sh
php bin/convert-info.php <source> <output> \
  --rename-core-collisions \
  --collisions=views=views-collisions.tsv
```

With `--rename-core-collisions`, a module named in `ModuleAliases::TABLE` is copied under its alias, and the functions its collisions file lists as `function` rows are renamed in every runtime file of that module. The flag needs at least one `--collisions=<module>=<file>`. A module at the source root, or one that shares a directory with another aliased module, is not moved and is listed in `coreCollisionSkipped`. The report adds `coreCollisions` with what was renamed and what was refused.

## rewrite-return-types.php

```sh
php bin/rewrite-return-types.php <source directory> <output directory>
```

Copies a module directory and adds the return types a current core requires to the methods that override a typed one. It reads files ending in `php`, `module`, `inc`, `install`, `theme`, `engine` or `profile`, indexes every class in them first so a class can extend another of the same module, then rewrites each file. Other files are copied as they are. The report lists the files seen, the PHP files, the files changed and every method the rewriter refused, with the file, class, line and reason. [Return Types](return-types.md) describes the rewrite.

## rewrite-syntax.php

```sh
php bin/rewrite-syntax.php <source directory> <output directory>
```

Copies a module directory and rewrites syntax PHP removed, in the same file extensions as the return type script. It changes:

- the curly string offset, `$s{0}` and `$s {0}`, to the bracket form
- the `REQUEST_TIME` constant to a call to `\anachron_request_time()`, because a constant freezes at the first request in a process that serves many
- the `array` type of a `$form_state` parameter, which it drops, because Drupal 11 passes an object that reads like an array

A `REQUEST_TIME` that PHP evaluates at compile time, such as a parameter default, a constant declaration or a property default, stays as written and is listed under `refused`. The report lists the files seen, the PHP files, the files changed and the refused uses.

The script also rewrites forms that PHP 8.0 to 8.5 deprecate, so a legacy file compiles without a deprecation message. A parameter typed with a null default gets a nullable type. An optional parameter before a required one loses its default. `${name}` in a string becomes `{$name}`, a semicolon after `case` or `default` becomes a colon, and the casts `(boolean)`, `(integer)`, `(double)` and `(binary)` take their canonical names. Every rewrite keeps each token on its line. A class also gets `#[\AllowDynamicProperties]`, which silences the dynamic property deprecation but shows up in reflection. That one is optional: `new DeprecationRewriter(false)` leaves classes alone. What the rewrite refuses is in [Refusals](refusals.md).

## legacy-risk.php

```sh
php bin/legacy-risk.php <directory>
```

Reads a directory and counts patterns in its PHP that anachron does not make safe: `eval`, shell commands, `unserialize`, `extract`, request input read directly or echoed unescaped, and a `db_query`, `db_query_range` or `db_query_temporary` call whose query string is built by concatenation or interpolation. The report lists the files scanned, a count per pattern and the first five locations of each. The count is for review and is not a list of vulnerabilities.

## The TypeScript Module

The [TypeScript package](typescript.md) repeats two pieces of this work for code that delivers files where PHP is not available. `rewriteSource` and `addReturnTypes` do what `rewrite-return-types.php` does, and `renameCollisions` does the function rename that `convert-info.php` runs with `--rename-core-collisions`. Each follows its PHP class and matches its output on the recorded cases. Use the PHP scripts on a directory on disk.

The two differ in scope from the scripts. `addReturnTypes` reads only the paths a site loads extensions from, `modules/`, `themes/` and `profiles/`, while `rewrite-return-types.php` reads every file with a PHP extension. `renameCollisions` renames the functions in the files it is given. It does not copy a module under its alias name or read the collisions file, which `convert-info.php` does.

`rewriteDeprecations` does the deprecation rewrite of `rewrite-syntax.php` and follows `DeprecationRewriter` the same way. The `.info` conversion, the curly offset and `REQUEST_TIME` rewrites and the risk count have no TypeScript counterpart. Run those scripts with PHP.
