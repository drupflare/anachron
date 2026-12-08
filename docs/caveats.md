# Caveats

## Passing the Version Check

A module that enables is not a module that works. `anachron_ignore_core_requirement` removes the version refusal and nothing else. Code that calls an API with no replacement fails when it runs, unless [Refusals](refusals.md) lists the API with a different result. The `legacy` test suite lists each such API as a skipped test with its reason.

## Escaped Output

Drupal 7 had mechanisms for filtering user input by hand. Twig removed them because it escapes automatically. A PHPTemplate file that prints a value containing user input may not filter it. See [retrofit-drupal/retrofit#15](https://github.com/retrofit-drupal/retrofit/issues/15).

## Placeholders in `t()`

Drupal 11 drops the `!` placeholder. In `t()`, `format_string()` and `watchdog()` the layer inserts a `!` value as it is, without escaping, as Drupal 7 did, so the module's own sanitizing still decides what reaches the page. Changing a placeholder to `@` escapes the value, and to `%` also wraps it in `<em>`; do that for any value that can hold user input.

## Namespaced Functions

See [Namespaced Functions](namespaced-functions.md).

## Persistent Interpreters

A host that keeps PHP alive between requests must reset what the layer adds. `$user`, `$language`, `$language_content` and `$language_url` outlive a request unless their setters carry the `drupflare.reset` tag, which they do. A host that resets tagged services between requests clears them.
