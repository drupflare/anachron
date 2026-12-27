# Port Rules

When a legacy site and a current core disagree, anachron aims for the legacy behavior. In a few narrow cases it chooses the safe behavior over the exact one, and each of those choices is a row in [Refusals](refusals.md). These rules apply to every CMS anachron supports, so the WordPress and Joomla adapters follow them and add their own rows.

## The rules

1. **An access check that cannot run is a denial.** A missing or untranslatable callback never opens a page, a route or an action. Drupal 7 and Drupal 11 both fail closed on a missing access rule, and the port keeps that.
2. **No code is built from a string at run time.** A `create_function()` call with literal arguments becomes a closure with the same code, and so does one whose body interpolates plain variables into its single-quoted string literals, because the closure captures them. A call built any other way goes to `legacy_create_function()`, which reads two fixed shapes itself, a gettext plural rule and a literal prefix, and throws for the rest, because the other choice is `eval`.
3. **A callback named by data is called only if it is not a core or internal function.** A render array or a route built from user input must not reach `system()` or a core helper. Callbacks outside core, and method callbacks, run.
4. **A record the core locks stays.** Deleting the anonymous or authenticated role reports zero rows removed.
5. **A credential is not handed to module code.** The global user object does not expose the password hash.
6. **A refusal is recorded and never fatal.** The call answers nothing, the reason goes to the shim record and to `refusals.md`, and the page still renders. A function PHP removed that anachron cannot stand in for, such as a `create_function()` body outside the two shapes above, is the exception: there is nothing to answer for it, so reaching the call is an error.
7. **An unknown answer is omitted.** When no safe translation exists, anachron answers nothing and says so. It does not make up a value that could pass for a real one.

## What these rules do not cover

A rule applies only where a wrong guess can open access, run injected code or expose a credential. Anywhere else the goal is the legacy behavior, and a difference is a gap to close, not a policy.

The access rules mean some legacy pages answer "forbidden" where the legacy site answered "allowed". That is the intended cost. If a refusal blocks something a site needs, the fix belongs in the legacy module or in an explicit access rule for the new core, not in a looser default here.
