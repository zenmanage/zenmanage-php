# Zenmanage PHP SDK

[![CI](https://github.com/zenmanage/zenmanage-php/actions/workflows/ci.yml/badge.svg)](https://github.com/zenmanage/zenmanage-php/actions/workflows/ci.yml) [![Version](https://img.shields.io/packagist/v/zenmanage/zenmanage-php)](https://packagist.org/packages/zenmanage/zenmanage-php) [![License](https://img.shields.io/github/license/zenmanage/zenmanage-php)](LICENSE) [![Codacy Badge](https://app.codacy.com/project/badge/Grade/8c017d5f901047dab45915e60df18193)](https://app.codacy.com/gh/zenmanage/zenmanage-php/dashboard?utm_source=gh&utm_medium=referral&utm_content=&utm_campaign=Badge_grade)

Add feature flags to your PHP application in minutes. Control feature rollouts, A/B test, and manage configurations without deploying code.

## Why Zenmanage?

- 🚀 **Fast**: Rules cached locally - ~1ms evaluation time
- 🎯 **Targeted**: Roll out features to specific users, organizations, or segments  
- 🛡️ **Safe**: Graceful fallbacks and error handling built-in
- 📊 **Insightful**: Automatic usage tracking (optional)
- 🧪 **Testable**: Easy to mock in tests

## Installation

```bash
composer require zenmanage/zenmanage-php
```

## Upgrading

See [UPGRADING.md](UPGRADING.md) for details on breaking changes and migration steps.

**Requirements**: PHP 8.0+

## Key Compatibility

- Supported: case-sensitive server keys prefixed with `srv_`
- Not supported in PHP SDK: client keys (`cli_`) and mobile keys (`mob_`) (initialization fails fast)


## Get Started in 60 Seconds

1. Get your server key (`srv_...`) from [zenmanage.com](https://zenmanage.com)
2. Initialize the SDK:

```php
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Zenmanage;

$zenmanage = new Zenmanage(
    ConfigBuilder::create()
    ->withEnvironmentToken('srv_your_server_key_here')
        ->build()
);
```

3. Check a feature flag:

```php
if ($zenmanage->flags()->single('new-dashboard')->isEnabled()) {
    // Show new dashboard
    return view('dashboard-v2');
}

// Show old dashboard
return view('dashboard');
```

That's it! 🎉

## Common Use Cases

### Roll Out a New Feature Gradually

```php
// Check if user has access to beta features
$context = Context::single('user', $user->id, $user->name);

$betaAccess = $zenmanage->flags()
    ->withContext($context)
    ->single('beta-program')
    ->isEnabled();

if ($betaAccess) {
    // User is in beta program
    $features = $this->getBetaFeatures();
}
```

**Note:** Call `withContext()` on the flag manager to ensure context is sent to the API when loading rules.

### A/B Testing

```php
$context = Context::fromArray([
    'type' => 'user',
    'identifier' => $user->id,
    'name' => $user->name,
    'attributes' => [
        ['key' => 'country', 'values' => [['value' => $user->country]]],
    ],
]);

$variant = $zenmanage->flags()
    ->withContext($context)
    ->single('checkout-flow')
    ->asString();

if ($variant === 'one-page') {
    return view('checkout.onepage');
} else {
    return view('checkout.multipage');
}
```

### Percentage Rollouts

Gradually roll out features to a percentage of your users. The SDK handles bucketing automatically using a deterministic CRC32B hash — no manual bucket logic needed.

```php
use Zenmanage\Flags\Context\Context;

// Just provide a context with an identifier — the SDK does the rest
$context = Context::single('user', $user->id);

$flag = $zenmanage->flags()
    ->withContext($context)
    ->single('new-checkout-flow');

if ($flag->isEnabled()) {
    // This user is in the rollout percentage
    return view('checkout.new');
}

// This user is outside the rollout
return view('checkout.classic');
```

**How it works:**
- Configure the rollout percentage (0–100%) and a unique salt in the Zenmanage dashboard
- The SDK hashes `salt:contextIdentifier` to deterministically assign each user to a bucket (0–99)
- Users whose bucket is below the percentage get the rollout value; others get the fallback
- The same user always gets the same result (deterministic), and increasing the percentage never removes previously included users
- Rollout rules can further refine targeting within the rollout group (e.g., only US users in the rollout)

> **Note:** A context `identifier` is required for bucketing. Without one, the user always receives the fallback value.

### Feature Toggles by Organization

```php
$context = Context::fromArray([
    'type' => 'organization',
    'identifier' => $user->organization->id,
    'name' => $user->organization->name,
    'attributes' => [
        ['key' => 'plan', 'values' => [['value' => $user->organization->plan]]],
    ],
]);

$advancedReports = $zenmanage->flags()
    ->withContext($context)
    ->single('advanced-reports')
    ->isEnabled();

if ($advancedReports) {
    return $this->getAdvancedReports();
}
```

### Configuration Values

```php
// Get configuration values from flags
$apiTimeout = $zenmanage->flags()
    ->single('api-timeout', 5000)  // Default 5000ms
    ->asNumber();

$maxUploadSize = $zenmanage->flags()
    ->single('max-upload-mb', 10)
    ->asNumber();

$welcomeMessage = $zenmanage->flags()
    ->single('welcome-text', 'Welcome!')
    ->asString();
```

### JSON Configuration

```php
// Structured configuration values (objects and arrays alike decode to PHP arrays)
$theme = $zenmanage->flags()
    ->single('theme-config', ['mode' => 'light', 'accent' => '#4f46e5'])
    ->asJson();

$rolloutPlan = $zenmanage->flags()
    ->single('rollout-plan', [])
    ->asJson();
```

### Kill Switch for Problem Features

```php
// Quickly disable a problematic feature via dashboard
if ($zenmanage->flags()->single('new-payment-processor', false)->isEnabled()) {
    return $this->processWithNewSystem($payment);
} else {
    return $this->processWithLegacySystem($payment);
}
```

## Setup for Your Application

### Laravel Integration

> [!TIP]
> There is an official Laravel integration on GitHub: [zenmanage/zenmanage-laravel](https://github.com/zenmanage/zenmanage-laravel). Use it to plug Zenmanage directly into your Laravel app with minimal setup.

Create a service provider to make Zenmanage available throughout your app:

```php
// app/Providers/ZenmanageServiceProvider.php
namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Zenmanage;

class ZenmanageServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->app->singleton(Zenmanage::class, function ($app) {
            return new Zenmanage(
                ConfigBuilder::create()
                    ->withEnvironmentToken(config('services.zenmanage.token'))
                    ->withCacheBackend('filesystem')
                    ->withCacheDirectory(storage_path('framework/cache/zenmanage'))
                    ->withCacheTtl(3600)
                    ->build()
            );
        });
    }
}
```

```php
// config/services.php
return [
    // ...
    'zenmanage' => [
        'token' => env('ZENMANAGE_TOKEN'),
    ],
];
```

Then use dependency injection anywhere:

```php
class DashboardController extends Controller
{
    public function __construct(private Zenmanage $zenmanage) {}

    public function index(Request $request)
    {
        $context = Context::single('user', $request->user()->email);
        
        $useNewDashboard = $this->zenmanage->flags()
            ->withContext($context)
            ->single('new-dashboard', false)
            ->isEnabled();

        return $useNewDashboard 
            ? view('dashboard-v2')
            : view('dashboard');
    }
}
```

### Symfony Integration

```yaml
# config/services.yaml
services:
    Zenmanage\Zenmanage:
        factory: ['App\Factory\ZenmanageFactory', 'create']
        arguments:
            $token: '%env(ZENMANAGE_TOKEN)%'
            $cacheDir: '%kernel.cache_dir%/zenmanage'
```

```php
// src/Factory/ZenmanageFactory.php
namespace App\Factory;

use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Zenmanage;

class ZenmanageFactory
{
    public static function create(string $token, string $cacheDir): Zenmanage
    {
        return new Zenmanage(
            ConfigBuilder::create()
                ->withEnvironmentToken($token)
                ->withCacheBackend('filesystem')
                ->withCacheDirectory($cacheDir)
                ->build()
        );
    }
}
```

### Standalone PHP Application

```php
// bootstrap.php or similar
$zenmanage = new Zenmanage(
    ConfigBuilder::create()
        ->withEnvironmentToken($_ENV['ZENMANAGE_TOKEN'])
        ->withCacheBackend('filesystem')
        ->withCacheDirectory(__DIR__ . '/cache/zenmanage')
        ->build()
);

// Make available globally (if needed)
$GLOBALS['zenmanage'] = $zenmanage;
// Or use a registry pattern, DI container, etc.
```

## Working with Contexts

Contexts let you target flags to specific users, organizations, or any custom attributes. This is how you do gradual rollouts, A/B tests, and targeted features.

### Simple Context (One Attribute)

```php
use Zenmanage\Flags\Context\Context;

// Target by user ID with name
$context = Context::single('user', $user->id, $user->name);

// Target by organization
$context = Context::single('organization', $company->id, $company->name);

// Target by user with just ID
$context = Context::single('user', $user->id);
```

### Rich Context (Multiple Attributes)

```php
$context = Context::fromArray([
    'type' => 'user',
    'identifier' => $user->id,
    'name' => $user->name,
    'attributes' => [
        ['key' => 'organization', 'values' => [['value' => $user->company->slug]]],
        ['key' => 'plan', 'values' => [['value' => $user->subscription->plan]]],
        ['key' => 'role', 'values' => [['value' => $user->role]]],
        ['key' => 'country', 'values' => [['value' => $user->country]]],
    ],
]);

$premiumFeatures = $zenmanage->flags()
    ->withContext($context)
    ->single('premium-dashboard')
    ->isEnabled();
```

**What you get:**
- `type`: Context type (user, organization, etc.)
- `identifier`: Unique identifier for targeting
- `name`: Human-readable display name
- `attributes`: Array of additional attributes for advanced targeting (plan, role, country, etc.)

**When to use contexts:**
- Rolling out to specific users (beta testers)
- Organization-based features (enterprise vs. free)
- Regional features (different countries)
- Role-based access (admins, moderators)
- Plan-based features (pro vs. basic)

### How Rule Evaluation Works

The SDK supports three types of rule selectors for targeting:

#### 1. Segment Selector

Matches against a list of specific context identifiers:

If a rule value omits `type` (or sets it to `null`), only the `identifier` is compared.

```php
// Rule: "Block these specific IPs"
// Selector: "segment", Values: [{"type": "user", "identifier": "140.248.31.37"}]

$context = Context::single('user', '140.248.31.37', 'Blocked User');
$result = $zenmanage->flags()
    ->withContext($context)
    ->single('allow-feature', true)
    ->isEnabled(); // Returns: false (matched segment)
```

#### 2. Context Selector

Same as segment - matches against context type and identifier:

If a rule value omits `type` (or sets it to `null`), only the `identifier` is compared.

```php
// Rule: "Enable for specific users"
// Selector: "context", Values: [{"type": "user", "identifier": "john-doe"}]

$context = Context::single('user', 'john-doe', 'John Doe');
$result = $zenmanage->flags()
    ->withContext($context)
    ->single('beta-feature', false)
    ->isEnabled(); // Returns: true (matched context)
```

#### 3. Attribute Selector

Matches against additional context attributes (plan, country, role, etc.):

```php
// Rule: "Enable for enterprise plans"
// Selector: "attribute", Subtype: "plan", Values: ["enterprise"]

$context = Context::fromArray([
    'type' => 'user',
    'identifier' => 'user-123',
    'name' => 'Jane Doe',
    'attributes' => [
        ['key' => 'plan', 'values' => [['value' => 'enterprise']]],
        ['key' => 'country', 'values' => [['value' => 'US']]],
    ],
]);

$result = $zenmanage->flags()
    ->withContext($context)
    ->single('premium-features', false)
    ->isEnabled(); // Returns: true (plan matched)
```

**Supported operators for all selectors:**
- `equal` - Exact match (most common)
- `contains` - Value contains the comparison string
- `starts_with` - Value starts with the comparison string
- `ends_with` - Value ends with the comparison string
- `regex` - Value matches regex pattern
- `greater_than`, `less_than`, `in`, etc. (see OperatorEvaluator for full list)

### Hashed Identifiers

Zenmanage can write the identifiers that segment and context rules list (emails, user IDs) as digests in the rules file, so the list of targeted users can't be read from it. The file then carries an `identifier_hash` marker with the algorithm (`sha256`) and a salt. The SDK sees it and hashes the identifier of the context you evaluate with, the same way, before comparing: SHA-256 of the salt, a colon and the identifier, as lowercase hex, with the identifier exactly as you gave it (no trimming and no case folding). You don't configure anything, and rules files without the marker work as before.

- Percentage rollouts still bucket on the raw identifier of your context.
- A context with no identifier, or an empty one, matches no segment or context rule, `notequal` and `notin` included. Attribute rules still apply to it.
- A marker this release can't use (an algorithm it doesn't know, or no salt) makes every segment and context rule not match, `notequal` and `notin` included, and logs one warning. Attribute rules, rollouts and the flags' own values still work.
- Rules are cached together with the marker, under a key that older releases don't read. An app that goes back to a release that can't match digests never gets hashed rules. See [Custom Caches](#custom-caches).

The salt is public, and SHA-256 is fast, so the digests hide identifiers without protecting them from an offline dictionary attack: a predictable value such as an email address or a sequential ID can be guessed from a list and confirmed against the digests. Hashing stops anyone reading the list of targeted identifiers straight out of the rules file, not someone who already has, or can guess, the identifier. Random IDs (UUIDs, ULIDs) are not practical to guess.

## Safe Defaults - Never Break Your App

Always provide defaults for critical features. The SDK will use them if:
- Flag doesn't exist yet
- API is unreachable
- Network issues occur

### Inline Defaults (Recommended)

```php
// If 'new-checkout' doesn't exist, returns true
$enabled = $zenmanage->flags()
    ->single('new-checkout', true)
    ->isEnabled();

// Configuration value with fallback
$timeout = $zenmanage->flags()
    ->single('api-timeout', 5000)
    ->asNumber();
```

### Default Collections (For Multiple Flags)

```php
use Zenmanage\Flags\DefaultsCollection;

$defaults = DefaultsCollection::fromArray([
    'new-ui' => true,
    'max-upload-size' => 10,
    'welcome-message' => 'Welcome to our app!',
    'feature-x' => false,
]);

$flags = $zenmanage->flags()->withDefaults($defaults);

// All these will use defaults if flags don't exist
$newUI = $flags->single('new-ui')->isEnabled();
$maxSize = $flags->single('max-upload-size')->asNumber();
$message = $flags->single('welcome-message')->asString();
```

### Priority Order

When retrieving a flag, the SDK checks in this order:

1. **API Value** - If flag exists in Zenmanage
2. **Inline Default** - Value passed to `single('flag', default)`
3. **Collection Default** - From `DefaultsCollection`
4. **Exception** - If none of the above

```php
$defaults = DefaultsCollection::fromArray(['timeout' => 3000]);

// Uses API value if exists, otherwise inline (5000), then collection (3000)
$timeout = $zenmanage->flags()
    ->withDefaults($defaults)
    ->single('timeout', 5000)
    ->asNumber();
```

## Value Types & Cross-Type Coercion

A flag's `type` is one of `boolean`, `string`, `number`, or `json`. Each type has a matching accessor (`asBool()`, `asString()`, `asNumber()`, `asJson()`), plus `isEnabled()` for boolean flags specifically. This is the reference other Zenmanage SDKs mirror, so the rules below are intentionally exact — not just "reasonable defaults."

**`asJson()`** returns the decoded value as a PHP array. Both JSON objects (`{"a": 1}`) and JSON arrays (`[1, 2, 3]`) decode to PHP arrays — the SDK never returns `stdClass` — matching how the rest of the SDK already parses API responses.

**Calling the "wrong" accessor for a flag's type never throws.** Each accessor only recognizes its own value wrapper (`{"boolean": …}`, `{"string": …}`, `{"number": …}`, `{"json": …}`) and falls back to a safe zero value for every other type — it never attempts a lossy conversion between types:

| Called on →<br>Flag type ↓ | `asBool()` | `asString()` | `asNumber()` | `asJson()` |
|---|---|---|---|---|
| `boolean` | the bool | `""` | `0` | `[]` |
| `string` | `true` | the string | `0` | `[]` |
| `number` | `true` | `""` | the number | `[]` |
| `json` | `true` | `""` | `0` | the decoded array |

**`asBool()` returns `true` for every non-boolean type, regardless of the underlying value** (including a `number` flag set to `0`, or a `string` flag set to `""`) — the value is wrapped in a non-empty array (e.g. `{"number": 0}`), and a non-empty array is always truthy in PHP. Use `isEnabled()`, not `asBool()`, when you specifically mean "is this boolean flag on" — `isEnabled()` returns `false` outright for any non-boolean flag instead. A `json` flag whose decoded value isn't itself an array (a bare JSON scalar such as `5` or `"x"`, which the API allows but which real flags won't normally use) makes `asJson()` return `[]` too — the same safe-zero-value behavior as calling it on a non-json flag, rather than wrapping the scalar or throwing.

**Default values** passed to `single($key, $default)` or `DefaultsCollection` are typed from the PHP value itself: a PHP array becomes a `json`-typed flag (not a stringified fallback), so `asJson()` on a missing flag with an array default returns that array unchanged. `stdClass` defaults aren't supported — pass an associative array instead.

## Performance - Caching Rules

The SDK caches flag rules to minimize API calls. The first evaluation loads the rules, and the first one after the [cache TTL](#cache-duration) loads them again. Everything in between is served from memory or from your cache.

A flag manager and every copy made from it with `withContext()` or `withDefaults()` share the rules, so one load or refresh serves them all. Making a copy costs no request to the API.

### Default Setup (In-Memory)

Out of the box, flags are cached in memory for the request duration. Zero configuration needed:

```php
// First call fetches from API
$newUI = $zenmanage->flags()->single('new-ui')->isEnabled();

// Subsequent calls use memory cache (same request)
$newUI2 = $zenmanage->flags()->single('new-ui')->isEnabled(); // Instant
```

**Good for:** Most web applications, simple scripts

### File System Cache (Persist Between Requests)

Cache rules to disk for faster performance across multiple requests:

```php
$config = ConfigBuilder::create()
    ->withEnvironmentToken('srv_your_server_key')
    ->withCacheBackend('filesystem')
    ->withCacheDirectory('/var/cache/zenmanage')
    ->withCacheTtl(300) // 5 minutes
    ->build();
```

**Good for:** High-traffic sites, long-running processes, CLI applications

**When to use:**
- Production websites (cache between page loads)
- Background jobs (avoid repeated API calls)
- CLI tools (faster execution)

### Shared Cache (Redis)

Keep the rules in a Redis, so that all your servers share them and only one of them has to ask the API. `Psr16CacheAdapter` takes any [PSR-16](https://www.php-fig.org/psr/psr-16/) cache, so use the one your app already has. Here it is Symfony's, with the phpredis extension (6.0 or later):

```bash
composer require symfony/cache
```

```php
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Zenmanage\Cache\Psr16CacheAdapter;
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Zenmanage;

$redis = new \Redis([
    'host' => '127.0.0.1',
    'port' => 6379,
    'connectTimeout' => 1.0, // seconds
    'readTimeout' => 1.0,
]);

$config = ConfigBuilder::create()
    ->withEnvironmentToken('srv_your_server_key')
    ->withCache(new Psr16CacheAdapter(new Psr16Cache(new RedisAdapter($redis))))
    ->withCacheTtl(300)
    ->build();

$zenmanage = new Zenmanage($config);
```

With [Predis](https://github.com/predis/predis), only the connection is different:

```php
$redis = new \Predis\Client([
    'host' => '127.0.0.1',
    'port' => 6379,
    'timeout' => 1.0, // seconds
    'read_write_timeout' => 1.0,
]);
```

**Set both time limits.** PSR-16 has none, so the SDK can't stop waiting for a Redis that doesn't answer. The connection has to. One load of the rules makes up to four cache calls, so such a Redis can delay it by four times the limit.

- **Redis is down:** flags still work. The SDK logs a warning and asks the API. Connect the way the examples do, on the first command. A connection that you open yourself can throw in your own code.
- **Several environments** can share a Redis. Each has [keys of its own](#custom-caches).
- **A refresh on one server** reaches the others when their cache TTL ends, because a process keeps the rules it has in memory until then. Under PHP-FPM that is the next request. For faster updates in long-running processes, set a shorter TTL. With a shared cache it mostly costs cache reads.
- **A failed load on one server** holds all servers of that environment back from asking the API for up to 30 seconds. They go on with the saved rules.
- **To remove the rules** from outside your app, delete the keys. `clear()` on the adapter deletes only the entries that this object has read or written, never your app's own.
- **Your own key prefix** goes in the second argument, as in `new Psr16CacheAdapter($store, 'shop_')`. PSR-16 doesn't allow `{}()/\@:` in a key.

### Cache Duration

Control how long rules are cached:

```php
// 5 minutes (good for rapid development)
->withCacheTtl(300)

// 1 hour (good for production)
->withCacheTtl(3600)

// 1 day (good for stable flags)
->withCacheTtl(86400)
```

**Recommendation:** Start with 5-10 minutes in production. Increase once flags are stable.

A queue worker, a daemon or an Octane app loads the rules again after the TTL too. With a TTL of 0, rules in memory never expire, so only `refreshRules()` or a restart replaces them, and each new process or request asks the API.

### Disable Cache (Testing Only)

```php
// Nothing is saved, so every request loads the rules from the API
$config = ConfigBuilder::create()
    ->withCacheBackend('null')
    ->build();
```

### Manually Refresh Rules

Force a fresh fetch from the API:

```php
$zenmanage->flags()->refreshRules();
```

This always asks the API. It throws if the API can't be reached, and your flags keep the values they had. It also throws if the cache can't save the new rules, because other requests then don't get them.

### When the API Can't Be Reached

- Flags keep the values they had. If there are no rules yet, `single()` serves your default and `all()` returns the entries of your defaults collection. Only `single()` for a flag with no default throws `EvaluationException`, as it does for any missing flag. Its message says why the rules failed to load, and `getPrevious()` returns that error.
- After a failed load, no evaluation asks the API again for 30 seconds, or for the cache TTL if that is shorter. `refreshRules()` doesn't wait. If it fails, the 30 seconds start again, and after them the next evaluation asks the API.
- Each failed load logs one warning that gives the reason, and says if the old rules or your defaults are served. Each of its attempts also logs `Failed to fetch rules`.
- A new request or process uses the rules in your cache, also if they are older than the cache TTL. The API is still asked first.

Under PHP-FPM a request starts with nothing in memory. The old rules and the 30 seconds last from one request to the next only with a cache that does too, such as `filesystem` or a [shared cache](#shared-cache-redis). With the default `memory` cache, every request in an outage asks the API, waits for it and serves your defaults.

### Custom Caches

Pass any PSR-16 cache with `Psr16CacheAdapter`, as in [Shared Cache (Redis)](#shared-cache-redis), or write your own `Zenmanage\Cache\CacheInterface`:

```php
$config = ConfigBuilder::create()
    ->withEnvironmentToken('srv_your_server_key')
    ->withCache(new YourCache())
    ->build();
```

It replaces the cache backend and directory. The SDK uses two keys for each environment:

- `zenmanage_php_rules_v1_<hash>` holds the rules, with the time the API was asked for them in `zenmanage_asked_at`. An entry without that field, such as a file you put there yourself, counts as new.
- `zenmanage_php_rules_wait_v1_<hash>` is written after a failed load, and says until when no evaluation asks the API.

`<hash>` is the first 16 characters of the SHA-256 of `<API endpoint without trailing slashes>|<environment token>`, in lowercase hex. The keys are the same for every cache. To find yours:

```bash
php -r 'echo substr(hash("sha256", "https://api.zenmanage.com|" . getenv("ZENMANAGE_ENVIRONMENT_TOKEN")), 0, 16), PHP_EOL;'
```

If you build a `FlagManager` with your own `ApiClientInterface`, the SDK doesn't know the environment, and the keys have no `_<hash>`. Give each environment a cache or a key prefix of its own then.

Releases up to 5.6.0 used `zenmanage_rules_v3` and `zenmanage_rules_wait`, or older keys. The SDK doesn't read them or delete them, so the first load after upgrading asks the API.

Both get a `$ttl` of 30 days longer than the cache TTL, so the rules are still there in an outage. Your cache doesn't have to check how old they are. **Memcached reads a lifetime of more than 30 days as a date**, and the entry is gone at once. If you call the `Memcached` extension yourself, pass `time() + $ttl` instead of `$ttl`. The Laravel and Symfony cache stores already do.

A cache that throws doesn't break an evaluation. The SDK logs a warning and goes on without it.

## Usage Reporting

Each `single()` call tells Zenmanage the flag was used, so you can see which flags are still live. Calling `all()` doesn't count as using anything. Each flag it returns is reported the first time you read its value, with `isEnabled()`, `getValue()` or one of the `as` methods, so only the flags your app reads count as used. Reading the same flag again reports nothing more. The key, name, type, target and `json_encode()` never report. Reporting never slows down or fails the call: the SDK queues the report and sends it later.

**Web requests and scripts need nothing.** Queued reports are sent when the script ends. Under PHP-FPM and LiteSpeed, the SDK finishes the response and closes the session first, so your visitor doesn't wait. The PHP worker stays busy until the reports are sent. Under other servers, such as `mod_php`, the connection can stay open until then.

**Long-running processes send the queue themselves.** A queue worker or daemon doesn't end, so call this between pieces of work:

```php
use Zenmanage\Zenmanage;

foreach ($jobs as $job) {
    $job->run();

    Zenmanage::flushUsageReports();
}
```

`flushUsageReports()` sends the reports queued by every client in the process, and returns once they are sent. It never throws.

- Each attempt times out after 5 seconds, and a report gets 3 attempts.
- If the API is unavailable or rejects your key, the SDK gives up on the rest of the queue instead of trying each report.
- The queue holds 1000 reports for each client. Reports beyond that are dropped, with a warning in your log, until the queue is sent.

Turn reporting off with `withUsageReporting(false)`.

## Logging & Debugging

Get visibility into what the SDK is doing by passing a PSR-3 logger as the second argument:

```php
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Zenmanage;

$config = ConfigBuilder::create()
    ->withEnvironmentToken('srv_your_server_key')
    ->build();

$zenmanage = new Zenmanage($config, $yourLogger);
```

**What gets logged:**
- Debug and info: loading the rules from the API or your cache, and usage reports
- Warnings: a load that failed and why, a flag the SDK can't read, a cache that can't be read or written, and usage reports that failed
- Errors: the API or the CDN could not be reached after all attempts

Flag values and evaluation results are not logged.

**Example with Monolog:**

```php
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Zenmanage\Config\ConfigBuilder;
use Zenmanage\Zenmanage;

$logger = new Logger('zenmanage');
$logger->pushHandler(new StreamHandler('path/to/zenmanage.log', Level::Warning));

$config = ConfigBuilder::create()
    ->withEnvironmentToken('srv_your_server_key')
    ->build();

$zenmanage = new Zenmanage($config, $logger);
```

## Error Handling in Production

The SDK is designed for graceful degradation. Your app should never break because of feature flags.

### Always Use Defaults for Critical Features

```php
// Bad - will throw exception if flag doesn't exist
$showNewUI = $zenmanage->flags()->single('new-ui')->isEnabled();

// Good - falls back to false if anything goes wrong
$showNewUI = $zenmanage->flags()->single('new-ui', false)->isEnabled();
```

### Handle API Failures

If the API is unreachable, the SDK will:
1. Use the rules it has, or those in your cache, also when they are older than the cache TTL
2. Fall back to default values (if provided)
3. Throw exception (if no defaults)

It asks the API again after 30 seconds. See [When the API Can't Be Reached](#when-the-api-cant-be-reached).

**Recommended pattern:**

```php
try {
    $premiumEnabled = $zenmanage->flags()
        ->withContext($context)
        ->single('premium-features', false) // Default to false
        ->isEnabled();
        
    if ($premiumEnabled) {
        return $this->showPremiumDashboard();
    }
} catch (ZenmanageException $e) {
    // Log error but continue with default behavior
    $this->logger->warning('Flag check failed', ['error' => $e->getMessage()]);
    $premiumEnabled = false;
}

return $this->showStandardDashboard();
```

### Retry Logic

The SDK automatically retries failed API calls (3 attempts with exponential backoff). You don't need to handle this. A request for rules that answers 401, 403 or 404 is not retried, because asking again can't fix a bad key, a suspended account or a wrong endpoint.

## Testing Your Feature Flags

Test your feature-flagged code without hitting the Zenmanage API.

### Use Defaults in Tests

```php
public function test_premium_users_see_dashboard()
{
    $zenmanage = new Zenmanage(
        ConfigBuilder::create()
            ->withEnvironmentToken('test-token')
            ->withCacheBackend('null') // No caching in tests
            ->build()
    );
    
    $defaults = DefaultsCollection::fromArray([
        'premium-dashboard' => true,
    ]);
    
    $enabled = $zenmanage->flags()
        ->withDefaults($defaults)
        ->single('premium-dashboard')
        ->isEnabled();
        
    $this->assertTrue($enabled);
}
```

### Mock the Flag Manager

```php
use PHPUnit\Framework\TestCase;
use Zenmanage\Flags\FlagManagerInterface;
use Zenmanage\Flags\Flag;

class CheckoutTest extends TestCase
{
    public function test_new_checkout_flow()
    {
        $flagManager = $this->createMock(FlagManagerInterface::class);
        $flagManager->method('single')
            ->willReturn(new Flag('new-checkout', 'New Checkout', true));
            
        $checkout = new CheckoutService($flagManager);
        
        $result = $checkout->processPayment($order);
        
        $this->assertTrue($result->usedNewFlow());
    }
}
```

### Test Different Flag States

```php
public function test_feature_disabled_shows_old_ui()
{
    $defaults = DefaultsCollection::fromArray(['new-ui' => false]);
    
    $flag = $this->zenmanage->flags()
        ->withDefaults($defaults)
        ->single('new-ui');
        
    $this->assertFalse($flag->isEnabled());
}

public function test_feature_enabled_shows_new_ui()
{
    $defaults = DefaultsCollection::fromArray(['new-ui' => true]);
    
    $flag = $this->zenmanage->flags()
        ->withDefaults($defaults)
        ->single('new-ui');
        
    $this->assertTrue($flag->isEnabled());
}
```

## Requirements

- PHP 8.0 or higher
- Composer
- Guzzle HTTP client (automatically installed)

## Installation

```bash
composer require zenmanage/zenmanage-php
```

## Development

Run tests:

```bash
composer test
```

Run static analysis:

```bash
composer phpstan
```

## License

MIT

## Support

- Documentation: https://github.com/zenmanage/zenmanage-php
- Issues: https://github.com/zenmanage/zenmanage-php/issues
- Email: hello@zenmanage.com
