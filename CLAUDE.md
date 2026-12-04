# Rules Engine

`leeovery/rules-engine` is a Laravel package. It resolves values from named rule sets against facts. Each rule set is published as immutable, numbered versions, which can carry an effective date, so a past lookup can be reproduced exactly. The package is public on Packagist, and more than one app depends on it.

`README.md` is the package's documentation. Read its Core Concepts before changing anything.

## Commands

- `composer ci` runs Pint in check mode, PHPStan at level 8 with strict rules, and Pest. It takes seconds: run it before reporting any change done.
- `composer test` runs Pest alone, `composer analyse` PHPStan alone, `composer format` fixes the code style, and `composer refactor` runs Rector.
- Tests run on in-memory SQLite. CI runs them on PHP 8.4 and 8.5, at the lowest and the newest dependencies, on SQLite and again on Postgres 17.
- The row-locking tests run only on Postgres, and skip on SQLite. Run them by setting `DB_CONNECTION=pgsql` and the `DB_*` connection variables, as `.github/workflows/tests.yml` does.

## How it fits together

**Publishing.**
- `RulesEngine::ruleSet()` returns a `PendingRuleSet`, which holds either a complete list of rules or edits to the version in force.
- `VersionDrafter` works out the next version as a `DraftVersion`, with its `RuleSetChanges`. `preview()` stops there.
- `PublishRuleSetVersionAction` locks the rule set's row, writes the version and its rules, and fires `RuleSetVersionPublished` inside the transaction. The lock queues concurrent publishes of one set, so each drafts from the version committed before it.

**Resolving.**
- `RulesEngine::for()` returns a `PendingRule`, which holds the facts, `asOf()`, `knownAt()`, `atVersion()` and the cache time.
- `VersionSelector` picks the version, and is never cached, so a new version takes effect at once.
- `RuleMatcher` scores each rule's condition with `ConditionEvaluator`, and returns a `RuleMatchCollection`, best first. Matches are cached as arrays, keyed by the version's id and the facts.

**Conditions.**
- `Condition` and `ConditionBuilder` build clauses, the way a query builder builds `where()` clauses.
- `ConditionParser` turns them to and from JSON, and `ConditionCast` stores them.
- `Rule::hashCondition()` hashes that JSON. No two rules in a version may share a condition.

**Models.** `RuleSet`, `RuleSetVersion` and `Rule`. Versions and rules use the `Immutable` trait, which refuses every update and delete.

## What must stay true

- **Nothing published changes.** A version and its rules are never updated or deleted. Every change publishes a new version.
- **Stored data is a contract.** Every condition an earlier release could store must keep exactly its JSON and its `condition_hash`, and every stored value must read back the same. A new option is stored only when it's used, as an unscored group stores `"scored": false` and a plain clause stores nothing new. Add a test that pins a 1.0 hash whenever the stored format grows.
- **The schema grows by new migrations.** Apps have run the released migrations, so those never change.
- **Scoring decides which rule wins** in every app using the package. A change to how conditions score changes their answers, so it's a breaking change unless an app opts in to it.

## Writing code here

- **Change it only for what's generic.** Several apps share this package, so a change has to suit anyone using a rules engine, never one app's needs. An app's own rules belong in the app.
- **Lee sees every change first,** as a pull request.
- **The architecture tests** in `tests/Architecture/GeneralTest.php` hold the code to its shape:
  - strict types in every file, and no `dd`, `dump` or `ray`;
  - actions invokable, named `…Action`;
  - events final and readonly, fired at once inside the transaction, never queued;
  - exceptions final and named `…Exception`, with a refused publish extending `InvalidArgumentException`;
  - value classes final and readonly.
- **Exceptions are built by named static constructors,** such as `NoMatchingRuleException::forRuleSet()`, whose message names the rule set.
- **Comments are rare.** Write one only for what the code can't say, such as why a lock or a cache works the way it does.
- **Tests:**
  - `tests/Unit` holds classes tested on their own;
  - `tests/Feature` holds tests through the facade, against the database, with Testbench and `RefreshDatabase`;
  - every behaviour has a test that fails without it.
- **The README changes with the code.** Any change to what the package does updates the README in the same pull request.
  - Examples there are written to be read. A closure names and types its builder, as in `fn (ConditionBuilder $condition) => $condition->where(…)`, never `$q`.
  - A long call puts one argument on each line.
- **Never edit `CHANGELOG.md`.** The release writes it.

## Releasing with mint

This repo releases with mint: `./release` runs `mint release` with the
flags you pass. Run `mint agent release` before releasing or suggesting a
release, and `mint agent` for mint's other guides.

The person releases this repo. When changes worth releasing have landed, say so and hand over the release command. Release only when the person asks you to.
