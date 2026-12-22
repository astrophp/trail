# Installation and upgrading

## Requirements

- PHP 8.3, 8.4, 8.5 or 8.6 (8.6 is tested on Laravel 13 only)
- Laravel 12 or 13
- `laravel/ai` 1.1 or newer within 1.x; 1.3.0 or newer is recommended ([versions](#laravelai-versions)).
  The test suite runs against 1.1.0, 1.2.0, 1.3.0, 1.4.0, 1.4.1, 1.4.2, 1.4.3, 1.5.0, 1.6.0 and 1.7.0.
- A database Trail can write to: SQLite, MySQL or Postgres. The test suite runs on all three.

## Install

```bash
composer require astrophp/trail
php artisan migrate
```

That is the whole installation. Trail's service provider is discovered by Laravel, listens to the
SDK's events from then on, and needs no change to your agents or tools. The dashboard is at
`/trail`; in the `local` environment anyone can open it ([Access](access.md)).

The migrations are loaded from the package. They are not copied into your `database/migrations`
directory, and `php artisan migrate` runs them with your own. They create six tables:

| Table | Holds |
| -- | -- |
| `trail_traces` | One row per recorded run |
| `trail_spans` | The agent, step, tool, embedding, classification, reranking, image, audio and transcription spans of each run |
| `trail_trace_models` | A per-run summary of the models its steps used |
| `trail_trace_tools` | A per-run summary of the tools it called |
| `trail_prices` | The model prices saved from the dashboard |
| `trail_bookmarks` | The runs bookmarked in the dashboard |

To keep these tables on another connection than your default one, set `TRAIL_DB_CONNECTION`
**before** you migrate ([Storage](operations.md#storage)).

## `laravel/ai` versions

Trail works the same way on every version it supports, but it can only record what the SDK reports,
and newer versions report more:

| From | What changes in Trail |
| -- | -- |
| 1.2.2 | A failed embeddings, classification, reranking, image, audio or transcription call is recorded as Failed, with its error. Before, no event names it, so it mostly ends as Incomplete. |
| 1.4.0 | A tool that throws no longer ends the run, so a failed tool can sit in a completed run. The call that writes a conversation's title is recorded and priced. |
| 1.4.1 | A sub-agent that fails also fails the tool that delegated to it. |
| 1.4.3 | A streamed step that fails keeps the tokens the provider reported before the failure, and their cost. Before, the tokens are Not reported and the cost is Not captured. An OpenRouter rate limit or overload sent in a `200` response is classified as such and can fail over, unless the call was streamed. |
| 1.5.0 | Runs through the `laravel-cloud` and `open-responses` providers are recorded under those names. Trail lists a cost for them once their models have [a price](cost.md#how-a-price-is-found). |
| 1.6.0 | A stream that closes before the provider finished is a Failed run. Before, that was so for OpenAI from 1.2.1, while with most other providers it is Completed with the text that arrived. |
| 1.7.0 | Each delegation to a sub-agent that remembers conversations opens a conversation of its own. When titles are generated, each one adds a title run to the trace. |

[What is recorded](recording.md) has the detail.

**Upgrade from 1.2.3 or older.** Those versions download remote attachments
[with no limit on their size](https://github.com/laravel/ai/security/advisories/GHSA-5f33-rwrf-x7hf),
which 1.3.0 fixes. Composer may also refuse to install a version with a known advisory.

## Before production: `trail:install`

Outside the `local` environment nobody can open the dashboard until you say who can. For that,
publish the service provider:

```bash
php artisan trail:install
```

It publishes two files and registers the provider:

- `config/trail.php`, the configuration ([Configuration](configuration.md)). Also available
  alone with `php artisan vendor:publish --tag=trail-config`.
- `app/Providers/TrailServiceProvider.php`, where you define the `viewTrail` gate
  ([Access](access.md)). Also available alone with `php artisan vendor:publish --tag=trail-provider`.
- A line in `bootstrap/providers.php` for that provider. If Trail cannot add it, the command says
  so and you add `App\Providers\TrailServiceProvider::class` to your provider list yourself.

`--force` overwrites files that already exist. Without it, an existing file is left alone.

Recording does not need any of this. It works as soon as the tables exist.

## Upgrading

```bash
composer update astrophp/trail
php artisan migrate
```

- **The schema is fixed from `v0.1.0`.** The tables above are not edited in place from that tag
  on: a change to the schema ships as a new migration, which `php artisan migrate` runs. After an
  upgrade, run it.
- **The dashboard needs no publish step.** Its compiled files ship inside the package.
- **Your published config is not updated.** A section you published (`capture`, `redaction`,
  `dashboard`, `storage`) replaces the package's whole section, so a key a later version adds to it
  is missing from your copy. Compare your `config/trail.php` with the package's after an upgrade,
  and read the [changelog](../CHANGELOG.md).
- If you cache configuration or routes, rebuild the caches after upgrading.
- The dashboard's JSON API is for the dashboard itself. It is not versioned and may change between
  releases.

## Versioning

From `v1.0.0` Trail follows [semantic versioning](https://semver.org/spec/v2.0.0.html). A change
that breaks any of these waits for a new major version:

- The `Trail` facade's documented methods, such as `Trail::fake()`, `Trail::auth()`,
  `Trail::filter()` and `Trail::withoutRecording()`.
- The keys and environment variables in [Configuration](configuration.md).
- The `trail:*` commands and their options.
- The `viewTrail` gate.
- Upgrading by `composer update` and `php artisan migrate`.

These are not covered and can change in any release:

- The dashboard, its pages and its [JSON API](api.md).
- The `trail_` tables. They change through migrations; do not build on their columns.
- Default prices, which follow the providers.
- Anything else not documented.

## Checking that it works

Run an agent the way your application already does, then open the dashboard. A run appears in the
Traces list. If you want to check without calling a provider, the SDK's own fake is enough:

```bash
php artisan tinker
```

```php
App\Ai\Agents\SupportAgent::fake(['Hello from a fake provider.']);
(new App\Ai\Agents\SupportAgent)->prompt('Hi');
```

`SupportAgent` is your own agent class (`php artisan make:agent SupportAgent` creates one). A fake
reports no token usage, so its run shows usage as Not reported and its cost as Not captured; see
[What is recorded](recording.md#reading-the-dashboard).

If nothing appears, see [Operations](operations.md#when-nothing-is-recorded).


## Upgrading v0.2.0 to v0.3.0

1. Back up Trail tables and pause recording on every application instance with `trail:pause`.
2. Drain active calls and workers before replacing any reader or writer.
3. Deploy the same package version across the fleet and run `php artisan migrate` on the configured
   Trail connection. Both capability migrations are required; existing usage and cost values remain.
4. Rebuild config and route caches, restart queue workers and Octane, and verify dashboard, API,
   Boost and one representative captured call on each instance.
5. Resume recording only after every reader and writer uses v0.3.0.

Do not run v0.2 readers alongside new enum rows. Once classification or reranking rows exist,
downgrade to v0.2.0 is unsupported. Use a forward fix or restore the backup made before the upgrade.
