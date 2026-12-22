# Cost

Trail shows an **estimated** cost for every step, run, agent and model. It is not billing. It is
the tokens a provider reported, multiplied by list prices Trail holds, and it can differ from what
your provider charges you. For the real figure, use your provider's invoice or usage page.

## Currency

An install has one currency, set with `trail.currency` (`TRAIL_CURRENCY`, default `USD`): a
three-letter code such as `USD`, `EUR` or `TRY`. Every amount Trail stores, computes and shows is in
it: saved prices, recorded costs, totals and the spend projection.

- **Nothing is converted.** Trail has no exchange rates. The code is a label, and the dashboard
  shows amounts with it.
- **Set it before Trail records.** Changing it later relabels the saved prices and the costs
  already recorded as the new currency, without converting them.
- **The prices Trail ships are US dollars.** `trail.pricing` is used only when the currency is
  `USD`. In any other currency every entry of `trail.pricing`, including entries you added yourself, is
  ignored: a model is Unpriced until you save a price for it in the dashboard, in your currency.
- **A provider that bills in another currency:** set `TRAIL_CURRENCY` to that currency and save the
  provider's prices in the dashboard. The models Trail knows are still listed there.
- **An app that pays providers in two currencies** must pick one for the install, and enter the prices of
  the other converted by hand.
- **CSV exports are named after it.** The amount columns end in the currency in lower case:
  `cost_usd` on a `USD` install, `cost_eur` on a `EUR` one. When the code is not valid the suffix is
  left out (`cost`). The same goes for `estimated_cost`, `cumulative_estimated_cost`, `projected` and
  `projected_line`.
- **After changing it,** rebuild the configuration cache if you use one and restart queue workers
  and Octane, which read the configuration once.
- **A code that is not three letters** (`null`, `EURO`, `12`) is reported,
  and the dashboard has no currency to show. Recording goes on: the prices in `trail.pricing` are
  not used, saved prices are. Only the shape is checked: Trail does not look the code up in a list
  of real currencies. A blank value, such as an empty `TRAIL_CURRENCY=` line, is the default, `USD`.

## How an estimate is made

Each model step, embeddings call, classification call and image, audio or transcription call is
priced by its own usage when it is recorded, a failed step that
[reported usage](limits.md#usage-of-a-stream-that-failed) included. A run's cost is the
sum of its priced steps.

- Prices are in the install's [currency](#currency) per **one million tokens**, with up to four
  rates per model: `input`, `output`, `cache_read` and `cache_write`.
- Input tokens are the total sent, cached tokens included. Cache-read and cache-write tokens are
  parts of that total and are charged at their own rates instead of the input rate.
- Reasoning tokens are already inside the output tokens, so they are not charged again.
- A model with no `output` rate, such as an embedding model, is priced from its input alone.
- A rate of `0` is a real price, and gives a cost of `0`.

A step that reports 1,000 input tokens (200 of them cache reads) and 300 output tokens on
`claude-sonnet-5` is estimated at $0.00464: 800 uncached tokens at 2.00, 300 output tokens at 10.00
and 200 cache-read tokens at 0.20, each per million.

## When Trail cannot estimate

A cost is `null`, shown as **Unpriced**, and never free, when:

- the step reported usage but no input token count, or
- the model has no price (see below), or
- the model charges for output and no output count was reported, or
- the step used tokens of a kind whose rate is missing, for example cache-write tokens on a model
  whose entry has no `cache_write` rate.

A rate that is left out of an entry is unknown, not free. Use `0` for something that really costs
nothing. A run with some priced and some unpriced steps shows its amount as **Partial**: the amount
covers only the steps that could be priced. See [What is recorded](recording.md#reading-the-dashboard).

## How a price is found

For the provider driver and model id of a step, Trail looks, in this order:

1. **A saved price** for exactly that provider and model: one you saved in the dashboard.
2. **The config entry** for exactly that id in `trail.pricing`.
3. **A prefix.** If the model id is a listed id followed by a version suffix, the listed id's
   rates apply unless an exact entry has different rates. The suffix is `-latest`, a date (`-20251001`, `-2025-08-07`, `-08-2024`) or a short
   build number (`-001`, `-2512`). For example `gpt-5-2025-08-07` uses the rates of `gpt-5`. When
   several listed ids match, the longest wins. Both config entries and saved prices can be the id
   it goes through.
4. **Nothing.** Any other model is unpriced until you add it.

Steps 2 and 3 use the entries of `trail.pricing` only when the [currency](#currency) is `USD`.

A saved price replaces the config entry as a whole: a rate you leave blank in it is unknown and
does not fall back to the config value.

### Adding a model

Add it to `trail.pricing` in your published `config/trail.php`, under its provider driver. This
applies to a `USD` install; in another currency, save the price in the dashboard instead:

```php
'pricing' => [
    // ...the default prices stay here; add yours under the provider driver:
    'openai' => [
        'my-fine-tune' => ['input' => 3.00, 'output' => 12.00],
    ],
],
```

A `pricing` array you publish replaces the package's whole table, so keep the defaults in it and
add to them. Or skip the file: once a step with a new model has been recorded, the model appears
in the dashboard's price list, where you can set its price.

### The default prices

`config/trail.php` ships prices for 221 model IDs across ten provider drivers (`anthropic`, `openai`,
`gemini`, `mistral`, `xai`, `groq`, `voyageai`, `cohere`, `jina`, `deepseek`), including 16 rerankers.
The [source audit](price-sources.md) lists every entry, its rates, official sources and assumptions.

- Official sources were checked on 2026-12-22, with a few entries that could not be
  [verified again](price-sources.md#not-re-verified). Defaults use standard, non-batch base rates.
- DeepSeek uses peak rates; off-peak calls can cost half as much. Jina uses the USD $50 / one
  billion-token package, equivalent to $0.05 per million reported tokens. Other packages, currencies
  and taxes can change that estimate.
- They **do not model long-context surcharges.** Some OpenAI, Gemini and xAI models bill more above
  a prompt-size threshold, and Trail prices every token at the base rate.
- They do not model Anthropic's one-hour cache writes (the five-minute rate is used) or cache
  storage fees.
- Gemini uses non-audio input rates. Audio input and multimodal embedding rates can differ.
- Regional inference and premium service tiers can cost more. Tool charges and cache storage
  are excluded. Account-specific free allowances and negotiated discounts are excluded too.
- Introductory rates have announced end dates, recorded in the source audit. The table is static:
  it does not change automatically when a promotion ends or a floating alias changes.
- Many entries have no `cache_write` rate. A step that reports cache-write tokens on such a model
  is Unpriced.

Check them against your own agreements before you rely on a total.

### Updating defaults after an upgrade

When upgrading from v0.3.0, an application without a published `pricing` array receives the new
package defaults. If you published `config/trail.php`, merge the refreshed `pricing` entries into
your copy while preserving your own rates; the published array replaces the entire package table.
Rebuild the configuration cache if you use one, and restart long-lived workers and Octane so they
read the new configuration. Dashboard overrides remain in force until you reset their group.

These changes affect estimates for newly recorded calls and current spend projections. Existing
recorded costs, including Unpriced decisions, remain frozen. v0.3.1 adds no migrations.

## Editing prices in the dashboard

The Usage & cost page lists the models Trail knows: those in `trail.pricing`, those with a saved price, and
those a step or embedding was recorded with. For each, it shows the rates now in force and where
they come from (saved, config, or a prefix of another id). Models are not created there. Only a
model on that list can be given a price.

- **Save** a price to override the config value. Saved prices are stored in `trail_prices`, in
  your database. Leave a rate blank to mark it unknown.
- **Reset to config** removes a model's saved price, which returns it to the config entry or the prefix it resolves through.
  Where the config prices are not used (the currency is not `USD`), the remaining price may be none:
  the model is then Unpriced.
- A saved price takes effect for runs recorded after it is saved. A process that is already
  running may take up to a minute to see it.

## A cost is frozen when it is recorded

The cost of a run is computed once, when the run is recorded, and stored. **Saving, resetting or
changing a price never changes a cost already recorded**, and nothing is repriced. If prices were
wrong for a week, that week's runs keep the wrong figures. This keeps history stable, and it means
that a model you price later leaves its earlier runs Unpriced.

The Usage & cost page also shows a spend projection. It carries the recent rate forward, priced at today's
prices, and is a projection, not a prediction and not a recorded cost. It is kept apart from the
recorded amounts and is not added to them.


## Images, audio and transcription

These calls are priced from the tokens their provider reported, at their model's ordinary `input`
and `output` rates. No default prices ship for them: add one for the model, in `trail.pricing` or
the dashboard, to estimate them. A call whose provider reported no tokens, which is how per-image,
per-character and per-minute billing reaches the SDK, is Not captured, never free. See
[Known limits](limits.md#image-audio-and-transcription-pricing).

## Reranking and coverage

Reranking uses an explicit selected billing basis: input tokens per million, or search units per
unit, in the install's currency. It never falls back to ordinary model rates, and it never charges both quantities.
A missing selected quantity or rate is unknown; an explicit rate of zero is free. The responding
model is used when the SDK reports it, with the requested model as the fallback.

New data assesses missing-usage calls and capture completeness separately. Reported unpriced calls,
unreported-cost calls and incomplete capture form a union of cost gaps, so one call is never counted
twice in the aggregate cost state. Pending takes precedence for active calls. A priced subtotal plus
a known gap is Partial. Historical rows retain their recorded dollars and expose Not assessed
coverage; known gaps alongside those rows still make a priced aggregate Partial.

Both priced and unpriced completed decisions stay frozen across later writes and price changes.
Spend projections use current rates on measured quantities, separately for ordinary and reranking
calls on the same model. Calls missing the currently selected billing quantity stay visible as
excluded calls. Projection dollar calculations are estimates; exact search quantities are shown
separately and are never combined with tokens.

The dashboard edits the two price groups independently. Reset token or reranking prices returns that
group to its configured or inherited defaults. Legacy `PUT {}` explicitly clears ordinary token
rates and preserves reranking. Legacy DELETE without a group still removes the whole saved row.
