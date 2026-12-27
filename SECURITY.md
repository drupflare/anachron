# Security Policy

## Reporting a Vulnerability

Use GitHub's private vulnerability reporting on this repository. Do not open a public issue.

Send the code that triggers it, the CMS and PHP versions, the switches or rewrite flags in use, and the request or call that shows the problem.

## Supported Versions

Only the latest release receives fixes.

## In Scope

A report is in scope when legacy code gains access it did not have on the release it was written for, or when anachron weakens a check the current platform makes on its own. [Restored Behavior](#restored-behavior) lists the exceptions.

- A route or permission that turns from denied to allowed. A Drupal 7 menu item with no access rule must stay denied, and so must an access callback the layer cannot translate. `node_access()` returns false for an operation it cannot map.
- A request-scoped value that survives into the next request in a PHP process that stays alive, such as `$user` or `$language`.
- A legacy function, class or call that skips escaping, input filtering, token validation or an access check that the original or the current platform performs.
- A source rewrite, class alias or class patch that changes what code runs beyond what the documentation says, in PHP or in the TypeScript package.
- A polyfill that evaluates input as code.
- A `bin/` script or the database converter that writes outside its output, or gives an account access it did not have on the source site.

## Restored Behavior

Old code expects the behavior of the release it was written for, and anachron restores some of it. Each item below is documented and is not a vulnerability on its own. Check whether your code depends on it.

- **PHP 7 comparisons.** In rewritten WordPress, Joomla and Drupal 7 code, a non-numeric string equals the number 0 again. `$token == 'secret'` is true when `$token` is the integer 0, and `$role == 0` is true when `$role` is `'admin'`. PHP 8 made both false. A loose comparison on request data or decoded JSON keeps the old weakness; `===` is not affected. [Caveats](docs/caveats.md#comparisons-on-php-8) says which comparisons are rewritten.
- **Empty `sql_mode` on Joomla.** A site that loads the Joomla bootstrap has MySQL trim or convert a value that does not fit, where strict mode refuses the query.
- **Drupal 7 render callbacks.** A procedural `#pre_render`, `#post_render`, `#access_callback` or `#lazy_builder` name outside Drupal's `core` directory is called, as Drupal 7 did. A render array built from user input can name such a function.
- **The `!` placeholder.** `t()`, `format_string()` and `watchdog()` insert a `!` value without escaping, as Drupal 7 did.

## Out of Scope

- A vulnerability in the legacy code itself. anachron runs the code it is given.
- A vulnerability in a CMS core, PHP or a Composer dependency. Report those to the project that owns them.
- The declared effect of `anachron_ignore_core_requirement`: an extension that declares an older core is enabled.

## Properties Worth Checking

The [Technical Report](TECHNICAL_REPORT.md#security-properties) records what Drupal 7 and Drupal 11 each do about access defaults, password hashes, code execution, stream wrappers, unserialize, SQL and request state.

anachron does not provide Drupal 7's PHP input filter, which calls `eval`, and it does not define `create_function()`. `legacy_create_function()` reads a gettext plural rule or a literal prefix without `eval` and throws for anything else. The one `eval` in the shipped PHP is in `src/Joomla/CorePatch.php`, which evaluates the site's own Joomla class file with a patch applied.
