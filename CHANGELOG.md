# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.3.0] - 2026-12-14

✨ Added
- `restoreRule()` brings a removed rule back under its own uuid — it returns as the latest version that held it stored it (in a dated set, as it was on the effective date), at the end or placed with `before` or `after`.

## [1.2.0] - 2026-12-10

✨ Added
- `allowEmpty()` on rule set publishing — lets a set be published with no rules, for apps where users own and delete their rules; lookups against an empty version match nothing.

🔧 Changed
- Publishing an empty builder, with no rules, edits or revert, is now refused once the set has a version, even with `allowEmpty()` — so a loop that removes nothing can't empty a set by accident.

## [1.1.0] - 2026-12-04

✨ Added

- Unscored condition groups — `unscored()` and `orUnscored()` add a group that must match but adds nothing to the score, so a rule can be narrowed without outranking equally specific rules.

## [1.0.0] - 2026-09-29

Initial release.
