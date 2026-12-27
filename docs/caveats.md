# Caveats

## PHP

### Errors on the Page

Old code raises warnings and deprecations on PHP 8 while it runs, and no source rewrite removes them all. WordPress 4.x and Joomla 3 raise them on an ordinary request. A site that displays errors prints them ahead of the headers, so logins fail. Turn error display off and read them from the log.

### Comparisons on PHP 8

PHP 8 compares a number with a non-numeric string as two strings, so `'' < 0` became true and `'' == 0` false. For WordPress, Joomla and Drupal 7 code the rewrite restores the PHP 7 answer where one side is a variable or a call and the other is a number literal, or, for `==` and `!=`, a string literal that is not numeric. A comparison between two variables, a `switch` and a loose `in_array()` follow PHP 8, as does all code written for Drupal 8 or later.

## Drupal

### Passing the Version Check

A module that enables is not a module that works. `anachron_ignore_core_requirement` removes the version refusal and nothing else. Code that calls an API with no replacement fails when it runs, unless [Refusals](refusals.md) lists the API with a different result. The `legacy` test suite lists each such API as a skipped test with its reason.

### Escaped Output

Drupal 7 had mechanisms for filtering user input by hand. Twig removed them because it escapes automatically. A PHPTemplate file that prints a value containing user input may not filter it. See [retrofit-drupal/retrofit#15](https://github.com/retrofit-drupal/retrofit/issues/15).

### Placeholders in `t()`

Drupal 11 drops the `!` placeholder. In `t()`, `format_string()` and `watchdog()` the layer inserts a `!` value as it is, without escaping, as Drupal 7 did, so the module's own sanitizing still decides what reaches the page. Changing a placeholder to `@` escapes the value, and to `%` also wraps it in `<em>`; do that for any value that can hold user input.

### Namespaced Functions

See [Namespaced Functions](namespaced-functions.md).

### Persistent Interpreters

A host that keeps PHP alive between requests must reset what the layer adds. `$user`, `$language`, `$language_content` and `$language_url` outlive a request unless their setters carry the `drupflare.reset` tag, which they do. A host that resets tagged services between requests clears them.

## Joomla

`src/Joomla/bootstrap.php` has to load before the application is built. Loaded later, it cannot change a database driver or a menu item class that Joomla has already declared.

It sets an empty `sql_mode`, as Joomla 3 did, on every Joomla 4 to 6 site it loads on, whether or not a Joomla 3 extension is installed. MySQL then trims or converts a bad value instead of refusing the query. A host that replaces Joomla's MySQL driver keeps its own behavior.

A package written for Joomla 3 is told it runs on 3.10.12, and a later package's installer is told the running minor at patch 99. `Joomla\CMS\Version` answers truthfully. A package whose manifest looks like Joomla 3 but names a `Joomla\Database` class is treated as a later one.

On a Joomla 3 core the bootstrap adds only the PHP polyfills.

Joomla 4.4 merges the home menu item's view into a URL that has no `Itemid`, so a component URL that names no view can answer "View not found". Joomla 5.4 does not.

## WordPress

anachron rewrites PHP for WordPress and supplies no WordPress functions. A plugin that needs a newer WordPress than the site runs is not helped. An older core has to be rewritten as well as its plugins: WordPress 4.x does not compile on PHP 8 as shipped.
