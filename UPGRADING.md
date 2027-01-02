# Upgrading Zenmanage PHP SDK

This guide covers notable changes between releases.

## From 5.6.0 or earlier to 5.7.0

### The rules are cached under new keys

Most apps need no change. Read on if your own code or a custom cache names the SDK's keys.

| Before | Now |
| --- | --- |
| `zenmanage_rules_v3` | `zenmanage_php_rules_v1_<hash>` |
| `zenmanage_rules_wait` | `zenmanage_php_rules_wait_v1_<hash>` |

`<hash>` stands for the API endpoint and the environment token, so several environments can share one cache. See [Custom Caches](README.md#custom-caches) for how it is made.

The first load after the upgrade asks the API. Rules that the old version saved are not used, also not in an outage, so don't upgrade while the API can't be reached. The old entries stay until they expire. In a cache directory they are two small files that you can delete.

### You can pass a cache to the configuration

`withCache()` takes your own cache, and `Psr16CacheAdapter` makes one of any PSR-16 store, such as a Redis. Building a `FlagManager` yourself still works. See [Shared Cache (Redis)](README.md#shared-cache-redis).

## From 5.5.0 or earlier to 5.6.0

Most apps need no change. Read on if you pass your own `CacheInterface` to `FlagManager`, or if you count on a copy of a flag manager to keep its values.

### A custom cache gets a longer lifetime

The SDK now keeps the rules for 30 days past the cache TTL, for requests while the API can't be reached. The `$ttl` it passes to `set()` is that much longer: 2,595,600 seconds with the default TTL of an hour.

Memcached reads a lifetime of more than 30 days as a date. If your cache calls the `Memcached` extension directly, the entry is gone at once and every request asks the API for the rules. Pass a date yourself:

```php
public function set(string $key, string $value, ?int $ttl = null): void
{
    $this->memcached->set($key, $value, $ttl === null ? 0 : time() + $ttl);
}
```

Redis, APCu, databases, and the Laravel and Symfony cache stores take the longer lifetime as it is.

### A custom cache gets new keys

The rules are stored under `zenmanage_rules_v3` instead of `zenmanage_rules_v2`, and there is a second entry, `zenmanage_rules_wait`. Change your cache only if it names the old key. Version 5.7.0 changes both keys again, see above.

### Copies no longer keep their own rules

A copy made with `withContext()` or `withDefaults()` used to keep the rules it was made with. Now a refresh or reload by any copy reaches all of them, and a process that runs for longer than the cache TTL loads the rules again. If a job needs the same value from start to end, read the flag once and keep the value.

## 3.0.0 to 3.1.0

The changes below apply when upgrading from 3.0.0 to 3.1.0.

## Usage Reporting Default Changed

### What changed

Usage reporting is now enabled by default. Previously, usage reporting was disabled unless you called `enableUsageReporting()` or set the environment variable.

### Why this matters

If you upgrade without changes, the SDK will now send usage-reporting requests to the `/v1/flags/{key}/usage` endpoint when `reportUsage()` is called (for example, when using `single()`).

### How to keep the old behavior (disabled by default)

If you want to keep usage reporting disabled, explicitly disable it in your configuration:

```php
use Zenmanage\Config\ConfigBuilder;

$config = ConfigBuilder::create()
    ->withEnvironmentToken('tok_your_token_here')
    ->withUsageReporting(false)
    ->build();
```

### New API: withUsageReporting(bool)

Use `withUsageReporting(true|false)` to control usage reporting. The old `enableUsageReporting()` and `disableUsageReporting()` methods are deprecated and will be removed in a future release.

### Environment variable

`ZENMANAGE_ENABLE_USAGE_REPORTING` still works and now overrides the default:

- `true` or `1` enables usage reporting
- `false` or `0` disables usage reporting

## Deprecated methods

- `ConfigBuilder::enableUsageReporting()`
- `ConfigBuilder::disableUsageReporting()`

Use `ConfigBuilder::withUsageReporting(bool)` instead.
