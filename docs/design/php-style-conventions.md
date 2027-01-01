# PHP style conventions

ChurchCRM's PHP style conventions, distilled from the cleanup pull requests
written by TomasVotruba. They describe the shape new and touched PHP code in
`src/` is expected to take. There is no automated formatter enforcing them;
reviewers enforce them by eye during code review, so each rule is written to
be checkable from the diff alone.

## Decision record

Decided by George, January 2027.

- **No automated formatter or fixer is adopted.** Rector and PHP-CS-Fixer
  were both considered and ruled out. The conventions below are not a tool
  configuration and must not be turned into one without a new decision.
- **Enforcement is code review.** Reviewers check changed PHP against this
  document and ask for fixes where it is not followed.
- **The only mechanical enforcement is PHPStan level 0** over `src/`
  (`phpstan.neon`), already landed via
  [#14996](https://github.com/ChurchCRM/CRM/pull/14996) and enforced in CI.
  It stays the only mechanical enforcement.

## The conventions

1. **No `else` or `elseif` after a branch that returns or throws.** Invert
   the condition into a guard clause and let the main flow continue
   unindented.
2. **Reference the current class as `self::` (and the `self` type) from
   inside it**, never by its own class name.
3. **Callables use first-class callable syntax**: `fn(...)`,
   `$obj->m(...)`, `Class::m(...)`. Never string callables or array
   callables.
4. **No dead code.** No unused imports, unused private methods or
   properties, or unused local variables. A `catch` that does not use the
   exception declares no variable: `catch (SomeException)`.
5. **Class constants carry native types**: `const string X = ...`,
   `const int X = ...`, `const array X = ...`.
6. **Closures and arrow functions carry parameter and return types**, the
   same as named functions.
7. **Docblocks carry only what the native signature cannot.** No `@param`
   or `@return` that duplicates the native signature. Array-shape types
   (`array<...>`, `list<...>`) are written in docblocks, because native
   types cannot express them. Comments that merely repeat the class or
   method name are removed.
8. **Default-value assignment uses `??=` and `??`**, not `isset(...)`
   ternaries.
9. **Use current-PHP syntax where it replaces an older idiom**: the
   nullsafe operator `?->`, `match` over a simple `switch`, `$obj::class`
   over `get_class()`, `dirname($p, $levels)` over nested `dirname()`
   calls, named arguments where they clarify (for example `previous:`),
   and an explicit `fgetcsv` escape argument.
10. **String checks use `str_starts_with()`, `str_contains()` and
    `str_ends_with()`**, never `strpos` or `substr` comparisons.
11. **Whole-array predicates use `array_any()`, `array_all()` and
    `array_find()`** instead of hand-written search loops.
12. **Array emptiness is tested with `=== []` / `!== []`**, never `empty()`
    on a value known to be an array. `empty()` remains acceptable for
    strings and mixed values.
13. **Comparisons are strict when both sides share a type**: `===` /
    `!==`, and strict `in_array`. Where `$s` is a guaranteed string,
    `strlen($s) > 0` becomes `$s !== ''`. Casts of already-typed values
    are redundant and are removed.
14. **Constructor property promotion** covers properties that are only
    assigned in the constructor. `readonly` goes on properties written
    only in the constructor, and a pure value object is a
    `readonly class`.
15. **Rethrown exceptions chain the caught exception** via the named
    argument: `throw new SomeException(..., previous: $e)`.
16. **One statement per variable.** Split chained assignments
    (`$a = $b = ...`), and collapse an if-return-false pattern into the
    boolean expression it computes, returned directly.
17. **Prefer the quote character that avoids escaping the string's
    contents**: a string containing `'` uses double quotes, and the other
    way round.
18. **PHPStan level 0 runs clean over `src/`** (`phpstan.neon`) and is
    enforced in CI. New code does not add baseline entries to get past it.

## What these conventions are not

Two merged pull requests are easy to misread as style precedent. They are
not:

- [#14996](https://github.com/ChurchCRM/CRM/pull/14996) contains genuine
  behavior changes inside a cleanup: a Vonage exception-class fix, a
  log-context key fix, and `never` return types. It is not a pure style
  precedent; its behavior changes were reviewed as behavior changes.
- [#14506](https://github.com/ChurchCRM/CRM/pull/14506) includes a public
  property rename (`PasswordChangeException::$OldOrNew` to
  `$AffectedPassword`). Renaming public API is a breaking change, not a
  style cleanup, and does not become acceptable by association with these
  conventions.
