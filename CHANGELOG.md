# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [5.5.0] - 2026-12-20

### Added
- The SDK matches hashed identifiers. When the rules file lists the identifiers of its segment and context rules as digests, which it says with an `identifier_hash` marker, the SDK hashes the identifier of your context the same way (SHA-256 of the salt, a colon and the identifier, as lowercase hex) and compares digests. Rules files without the marker work as before, and percentage rollouts still bucket on the raw identifier. A marker the SDK can't use, such as an unknown algorithm or a missing salt, makes every segment and context rule not match, `notequal` and `notin` included, and logs one warning; attribute rules, rollouts and the flags' own values still work. The README has a "Hashed Identifiers" section, including what hashing does not protect. ([ZEN-2249](https://linear.app/zenmanage/issue/ZEN-2249))

### Changed
- The SDK caches its rules under a new key, `zenmanage_rules_v2`, together with the hashing marker. The first load after upgrading fetches the rules once, because a cache written by an older release is not read. A cache written by this release is not read by an older one, which keeps an app that goes back from comparing raw identifiers with digests. If you use a custom cache that expects the key `zenmanage_rules`, update it. ([ZEN-2249](https://linear.app/zenmanage/issue/ZEN-2249))

### Fixed
- A flag whose value the SDK can't read is now treated as missing. A string flag whose value is `{"duration": "PT5S"}` made `single()` serve `""`, and `all()` list the flag, instead of your default. Now `single()` serves your default and `all()` leaves the flag out. That also covers a value of another type and a value of the wrong shape under the flag's own type, such as an object under `string`. The value is checked after the rollout and the rules have chosen it, so this holds for the flag's own value, for the value of a rule that matches and for the rollout's value. Only a context that is served such a value is affected: it is not served the rule after it or the flag's own value, and every other context is served as before. A flag with an unreadable own value still serves a readable value from a matching rule or rollout. A rule with nothing in its value is skipped, as a flag with nothing in its value is missing. The flag's key is logged at debug level. ([ZEN-2726](https://linear.app/zenmanage/issue/ZEN-2726))

## [5.4.2] - 2026-12-14

### Fixed
- A targeting rule with a comparer this release doesn't know no longer makes `single()` and `all()` throw. The rule never matches, negated or not, and later rules still apply. ([ZEN-2588](https://linear.app/zenmanage/issue/ZEN-2588))
- A flag with no `type`, or with no value to serve (no `target`, or a `target` of `[]`), is now treated as missing: `single()` serves your default and `all()` leaves it out. Before, it was served as an empty string, or taken to be a boolean. A running rollout on such a flag still serves the contexts in it. ([ZEN-2589](https://linear.app/zenmanage/issue/ZEN-2589))
- A rollout percentage outside 0 to 100 no longer makes `single()` and `all()` throw. Below 0 includes nobody, and above 100 includes everyone with an identifier. ([ZEN-2590](https://linear.app/zenmanage/issue/ZEN-2590))

## [5.4.1] - 2026-12-13

### Fixed
- A request for rules that answers 401, 403 or 404 is no longer retried. It was made 3 times before the SDK gave up, on every flag read while the problem lasted. 429, 5xx and network errors still get 3 attempts. ([ZEN-2545](https://linear.app/zenmanage/issue/ZEN-2545))

## [5.4.0] - 2026-12-12

### Added
- `Zenmanage::flushUsageReports()` sends the queued usage reports now. Queue workers and other long-running processes should call it between pieces of work. ([ZEN-2546](https://linear.app/zenmanage/issue/ZEN-2546))

### Fixed
- A slow or failing usage report no longer delays `single()`, which could wait more than 30 seconds for it. `single()` and `reportUsage()` now queue the report, and it is sent when the script ends. Under PHP-FPM and LiteSpeed the response is finished and the session closed first. Each attempt now times out after 5 seconds instead of 10. If the API is unavailable or rejects your key, the rest of the queue is dropped. The queue holds 1000 reports for each client. ([ZEN-2546](https://linear.app/zenmanage/issue/ZEN-2546))

## [5.3.0] - 2026-12-09

### Security
- The API key is no longer sent when the rules file is downloaded from the CDN. Only requests to the API carry it. If you pass your own Guzzle client to `ApiClient`, you no longer need to set `X-ZEN-API-KEY` on it.

### Fixed
- A path on a custom API endpoint is no longer dropped. With the endpoint set to `http://host/prefix`, rules and usage requests now go to `http://host/prefix/v1/...` instead of `http://host/v1/...`, with or without a trailing slash. If your endpoint has a path the SDK was ignoring, remove it or make sure that path serves the API before upgrading.

## [5.2.3] - 2026-12-04

### Fixed
Negated targeting rules are now the exact opposite of their positive form. Some contexts will receive different values after upgrading, so check your `notequal`, `notin`, `notcontains`, `notstartswith`, `notendswith` and `notregex` rules first.

- Attribute `notin` rules no longer match when any value of the attribute is in the list. Previously one value outside the list was enough.
- Attribute `notequal`, `notin`, `notcontains`, `notstartswith`, `notendswith` and `notregex` rules now match a context that doesn't have the attribute. Previously they did not match. `notin` also matches an attribute that is present with no values. A rule with no condition values behaves as before.
- Context `notin` and `notequal` rules now match when no target applies to the context's type, such as an organization when only users are listed. Previously they did not match.
- Context and segment rules no longer match a context whose identifier is an empty string.
- Context `equal` and `notequal` rules compare identifiers exactly, as segment rules do, so `1e3` is no longer treated as a listed `1000`.
- A context or segment target written as a plain string now applies to every context type. Previously it applied to none, so a segment `notin` rule could match a context it listed.
- A context rule entry without an identifier is no longer counted as a target. A context or segment rule whose values are a single object, not a list, matches nothing.
- A rule with a value that can't be read, beside others that can, now evaluates the same before and after it is cached.

## [5.2.2] - 2026-11-29

### Fixed
Some contexts will receive different values after upgrading, because these targeting rules were evaluated wrongly. Check your `in`, `notin`, `notequal`, `isnull` and `notnull` rules first.

- Context and segment `in` rules now match listed contexts and segment members. Previously they never matched.
- Context and segment `notin` rules no longer match the contexts they exclude.
- Context and segment `notequal` rules with two or more values (including a segment with two or more members) no longer match a context that is one of them.
- Segment `notin` and `notequal` rules now match when the segment has no members, or none of the context's type. Previously they did not match. A segment rule whose member list is missing or can't be read matches nothing.
- Segment `equal` and `notequal` rules compare identifiers exactly, so `1e3` is no longer a member of a segment that lists `1000`.
- Attribute `isnull` rules now match when the attribute is missing or has no values. Previously they never matched.
- Attribute `notnull` rules no longer match an attribute that has no values.

## [5.2.1] - 2026-10-30

### Changed
- `FlagManager::single()` now looks up a flag by key directly instead of linearly scanning the loaded flag list, and `all()` reuses the same key-indexed map instead of building its own — no behavior change, `all()`'s result order is unaffected.
- The `guzzlehttp/guzzle` constraint is widened from `^7.0` to `^7.0 || ^8.0`, so apps can run Guzzle 8.

### Fixed
- `FileSystemCache::get()` no longer treats a cache entry written without a TTL (i.e. one that should never expire) as a cache miss — previously any entry stored via `set()` with `$ttl = null` was always reported as missing.

## [5.2.0] - 2026-09-23

### Added
- `Flag::asJson(): array` — the SDK now supports the `json` flag type, exposing structured (object/array) flag values alongside the existing `asBool()`/`asString()`/`asNumber()` accessors. Array/object default values passed to `single()` or `DefaultsCollection` are now typed as `json` (previously stringified). See the README's "Value Types & Cross-Type Coercion" section for the full coercion reference.

## [5.1.4] - 2026-09-23

### Fixed
- `FlagManager::all()` and `FlagManager::single()` now treat a flag with a `type` this SDK release doesn't recognize (e.g. a future `json` flag type) as if it weren't present in the rules payload, falling back to the caller's inline default or `DefaultsCollection` entry and logging a warning — previously an unrecognized type flag would be evaluated anyway and its value wrapper silently mis-parsed (e.g. `asString()` returning `''` instead of the configured default). Every other flag in the same payload continues to evaluate normally. This is a forward-compatibility fix ahead of the API's upcoming `json` flag type.

## [5.1.3] - 2026-08-16

### Fixed
- `FlagManager::all()` now falls back to the configured `DefaultsCollection` on a per-key basis — previously a `DefaultsCollection` set via `withDefaults()` was silently ignored by `all()`, so a total rule-loading failure returned an empty array instead of the configured defaults.
- `FlagManager::single()` now falls back to defaults the same way when rule-loading fails outright — previously it would throw instead of consulting the inline default or `DefaultsCollection` entry, unlike its existing not-found fallback path.

## [5.1.2] - 2026-08-05

### Fixed
- `FlagManager::single()` now reports the effective default value (inline parameter, falling back to a `DefaultsCollection` entry) on every usage report, including when the flag is found and evaluated normally — previously the default was only sent on the fallback paths.

## [5.1.1] - 2026-08-05

### Changed
- Renamed SDK request headers to use a consistent `X-ZEN-` prefix, matching the server-side convention:
  - `X-API-Key` → `X-ZEN-API-KEY`
  - `X-ZENMANAGE-CONTEXT` → `X-ZEN-CONTEXT`
  - `X-Default-Value` → `X-ZEN-DEFAULT-VALUE`
  - The API still accepts the old header names as legacy aliases, so this is non-breaking.

## [5.0.0] - 2026-05-29

### Changed
- Minimum PHP version raised to **8.1** — PHP 8.0 is no longer supported

### Removed
- PHP 8.0 support

## [2.0.0] - 2026-01-15

### Added
- Complete rewrite of the PHP SDK with modern architecture
- Local rule evaluation with zero per-flag API calls
- Multiple cache backend support (in-memory, filesystem, null)
- Fluent configuration builder with environment variable support
- Context-based flag evaluation with first-class `identifier`, `name`, and `type` properties
- Three rule selector types for advanced targeting:
  - **Segment selector** - Match specific context identifiers
  - **Context selector** - Same as segment (alternative name)
  - **Attribute selector** - Match additional context attributes (plan, country, role, etc.)
- Support for all comparison operators (equal, contains, starts_with, regex, etc.)
- Context tracking - automatically sends context to API when fetching rules for analytics
- PSR-3 compliant logging
- PSR-4 autoloading
- PSR-12 coding standards
- Full PHP 8.0+ type hints and strict typing
- Comprehensive exception hierarchy
- Rule evaluation engine with operator strategies
- API client with retry logic and exponential backoff
- Value objects for type-safe data handling
- Dependency injection throughout for testability
- Comprehensive test suite (57 tests, 108 assertions)
- Context and Attribute classes match API entity structure for seamless interoperability

### Changed
- Replaced per-flag API calls with single rules fetch
- Improved performance with local evaluation
- Enhanced type safety with strict typing
- Context now requires `type` parameter and supports optional `identifier` and `name` as first-class properties
- Context structure now matches API format:
  - Property renamed: `id` → `identifier`
  - Attributes now structured as `['key' => 'string', 'values' => ['value1', 'value2']]`
  - JSON serialization format updated to match API expectations
- Attribute class updated:
  - Properties renamed: `type` → `key`, `identifier` → `values` (array)
  - Now supports multiple values per attribute key
  - Matching logic updated to check all values

### Technical Details
- **Architecture**: Clean, SOLID-compliant design
- **Caching**: Configurable TTL and multiple backends
- **Evaluation**: Local rule engine with operator patterns
- **Testing**: Designed for easy mocking and testing
- **Documentation**: Comprehensive inline docs and examples
