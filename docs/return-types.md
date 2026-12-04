# Return Types

Drupal 11 core declares return types on methods that older modules override without one. PHP checks the override when the class loads, so a module that declares `count()` where core now says `count(): int` fails with "Declaration of ... must be compatible" and cannot be enabled. The fault is in the module's own methods, so a polyfill cannot help.

`ReturnTypeRewriter` adds the missing type. `CoreReturnTypes` holds the table of Drupal signatures.

## What It Changes

The rewriter reads PHP with `token_get_all()`. For each class method whose name and parameter count match the table, it inserts the return type after the parameter list:

```php
public function getIterator() {
```

becomes

```php
public function getIterator(): \ArrayIterator {
```

Nothing else moves. Parameter types, bodies, comments and line numbers stay as they were, and a second run changes nothing.

A method is covered when its class chain reaches a class in the table, or the class implements `ArrayAccess`, `Iterator`, `IteratorAggregate`, `Countable` or `JsonSerializable` and every ancestor is known. The chain can run through other classes of the same module, because the command line tool indexes the whole module first.

The type is the one core declares, because a subclass must return a subtype. `ItemList` and `Map` declare `getIterator(): \ArrayIterator`, so the added type is `\ArrayIterator` and not the wider `\Traversable` that `IteratorAggregate` alone would suggest. `Map` does not implement `ArrayAccess` or `Countable`, so a `Map` subclass gains a type on `getIterator()` only.

The table covers these core classes: `ItemList`, `Map`, `ArrayElement`, `ContentEntityBase`, `EntityAdapter`, `LazyRouteCollection`, `DataDefinition`, `AttributeArray`, `Attribute`, `DeprecatedArray`, `LazyPluginCollection`, `GeneratedLink`, `FormattableMarkup`, `HtmlEscapedText`, `TranslatableMarkup`, `Condition`, `Insert`, `StatementBase`, and the serialization module's `ComplexDataNormalizer` and `ListNormalizer`. A unit test reads each entry against the installed core. A short list of core subclasses (`FieldItemList`, `FieldItemBase`, `FieldItemNormalizer` and a few others) lets a chain pass through them.

## What It Narrows

A method that already has a return type can still be wrong, because a child's type must be a subtype of its parent's. Code written against an older core often declares a wide union such as `ArrayObject|array|string|int|float|bool|null` on `normalize()`, where Drupal 11 declares `array`. PHP rejects that when the class loads.

When the chain gives a parent type of `array`, `bool`, `int` or `string` and the declared type is `mixed`, a nullable form, or a union that contains the parent type, the rewriter replaces the declared type with the parent's. It does so only when it can show from the tokens that the method returns the parent's type already, so the change cannot alter a returned value. Every `return` must be one of these:

- an array literal, `[...]` or `array(...)` (a literal of the scalar type for `bool`, `int` and `string`)
- a cast to the type of a value with no operator in it, such as `(array) $object->items`
- a call to a core function that always returns an array, such as `array_merge()`, `array_values()` or `array_map()`
- `parent::<the same method>(...)`, when no class of the module sits between this class and the core class
- a variable that is not a parameter, is assigned only from the forms above, and is otherwise used only as an element (`$v['a'] = ...`), in `isset()`, `empty()`, `count()` or `is_array()`, or as the returned value

The body must also end in a `return` or a `throw` and must not be a generator. Anything else is refused by name with the method, its line and the line of the return that failed the check, for example "the declared type ArrayObject|array|string|int|float|bool|null is wider than the parent type array and the return on line 8 is not shown to be array". A declared type that is the same as the parent's, narrower, or unrelated is left alone without a report.

## What It Refuses

A method the table names is left alone, and reported with its class, line and reason, in these cases:

| case                                                        | reason reported                         |
| ----------------------------------------------------------- | --------------------------------------- |
| the body has `return;` and the type needs a value           | a bare return                           |
| the body returns a literal of another type, such as `null`  | the literal's type                      |
| the body is a generator and the type is not `\Traversable`  | a generator                             |
| the body never returns and never throws                     | no return                               |
| a `void` method returns a value                             | a value under `void`                    |
| the method takes a different number of parameters than core | the two counts                          |
| the method is not public                                    | not public                              |
| the chain leaves the module through a class the table lacks | the ancestor, or the interface, by name |

A method that is static is skipped without a report, and so is one whose return type is already the parent's, narrower, or unrelated; a wider one is narrowed or refused as described above. A `count()` on a class that implements nothing countable is not a candidate and is not reported either.

Adding a type where the body can return something else would trade a load-time fatal for a `TypeError` at call time, so the rewriter reports these and leaves the decision to a person.

## Why Not ReturnTypeWillChange

`#[\ReturnTypeWillChange]` silences the deprecation PHP raises for its own internal methods. A parent that is userland code, which includes every Drupal core class, has a real return type, and the attribute does nothing for it. The unit test `testReturnTypeWillChangeDoesNotSatisfyAUserlandParent` runs that case and expects the fatal.

## Running It

```sh
php bin/rewrite-return-types.php <module directory> <output directory>
```

The tool copies the module to the output directory, rewrites the PHP files in the copy, and prints a JSON report with the files it changed and every refusal. The source directory is only read. The output directory must be empty or absent.

The corpus runner calls the tool before it uploads a module, so an anachron run needs no manual edit. Set `ANACHRON_RETURN_TYPES=off` in its environment to upload the module as written.

The worker applies the same rewrite when it stores a module's files, whichever route delivered them (`/install`, `/install-lock`, `/modify` or `/git`). It runs a TypeScript port of the rewriter, since a Worker has no tokenizer to call, and a test holds the port to this class's output byte for byte. `ANACHRON_RETURN_TYPES=off` on the worker stores files as delivered. The rewrite is idempotent, so a module the corpus runner already rewrote passes through unchanged.

## Limits

- A method that returns on some paths and falls off the end on others is not detected. The body check reads `return` statements and does not follow control flow.
- A class between the module's method and the table that already declares a different return type can still fail. Load the classes against the target core with `php tests/load-classes.php` to find it.
- Generated proxy classes that `return` the result of a method core now declares `void` need the `return` removed, not a type added. The rewriter refuses them.
- The narrowing check reads tokens. A return it cannot classify (a property, a method call, a ternary) is refused even when it happens to be an array. A body that ends in an `if` and `else` that both return is refused for the same reason.
- Parameter types and implicit nullable defaults are not touched. A wide return type is narrowed only to `array`, `bool`, `int` or `string`.
