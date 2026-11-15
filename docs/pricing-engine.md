# Pricing Engine

`GPU_Pricing_Engine` is the **single source of truth** for pricing. The
formula exists in exactly one file; admin UI, sync, the product preview and
Elementor all consume it — none of them re-implement it.

## Inputs

| Input | Source |
|---|---|
| weight (grams) | product/variation weight × shop unit factor (`GPU_Products::weight_in_grams`) |
| gold_price | stored API price (per gram, target karat, site currency) |
| buffer | setting `buffer` |
| making_charge_pct | product meta → parent meta → `default_making_charge_pct` setting |
| accessory_weight (grams, optional) | product meta → parent meta → 0 (`_gpu_accessory_weight`) |
| stone_fee (optional, fixed) | product meta → parent meta → 0 (`_gpu_stone_fee`) |
| include_accessory_in_making (optional) | product meta flag `_gpu_acc_in_making` on the managed (parent) product |
| bullion_fee (optional) | bullion products only: product meta `_gpu_bullion_fee` → parent meta → `bullion_fee` setting (via `GPU_Products::bullion_fee()`) |
| seller_profit_pct | product meta → parent meta → setting `seller_profit_pct` (default 7) |
| vat_pct | product meta → parent meta → setting `vat_pct` (default 10) |
| round_mode / round_step | settings (none / nearest / up / down) |
| decimals | setting (default 2) |

## Formula

```
effective_gold_price = gold_price + buffer
accessory_gold_value = accessory_weight × effective_gold_price
raw_gold_value       = (weight_g + accessory_weight) × effective_gold_price
making_charge        = making_base × making_charge_pct / 100
                       (making_base = raw_gold_value, or the main gold value
                        alone when include_accessory_in_making is off)
stone_fee            = fixed, added as-is
seller_profit        = (raw_gold_value + making_charge) × seller_profit_pct / 100
vat                  = making_charge × vat_pct / 100      ← VAT applies to the making charge ONLY
final_price          = raw_gold_value + making_charge + stone_fee + seller_profit + vat
```

### Gold bullion (bars)

A product flagged as a bullion (`_gpu_bullion = yes`) uses `GPU_Pricing_Engine::bullion()`
instead of the jewellery formula:

```
final_price = (gold_price + buffer) × weight + bullion_fee
```

- **No making charge, no seller profit, no VAT** — a bullion is metal plus a
  single variable amount.
- `bullion_fee` priority: the amount entered on the product → the parent
  amount (for variations) → the global `bullion_fee` setting. An explicit `0`
  on the product means "no premium" and still overrides the global amount;
  only an empty field inherits.
- `GPU_Pricing_Engine::calculate()` accepts `bullion_fee` too (default 0, so
  regular products are unaffected) and reports it in the breakdown as
  `bullion_fee`.
- Rounding and decimals apply to the bullion final price exactly as they do
  for jewellery.

### Accessories (opt-in extras)

- `accessory_weight` prices extra metal (stone setting, a second alloy) at the
  same effective gold price — the customer pays for the metal.
- The making charge % applies to the main gold value only by default; ticking
  `include_accessory_in_making` extends labor to the accessory value too.
- `stone_fee` is a fixed shop-currency amount added before profit/VAT, so it
  never carries labor or VAT itself.

## Worked example (the spec's §64 input)

```
weight = 2.5 g, gold = 10,000,000, buffer = 200,000,
making = 15%, profit = 7%, VAT = 10%

effective_gold_price = 10,200,000
raw_gold_value       = 25,500,000
making_charge        = 3,825,000
seller_profit        = (25,500,000 + 3,825,000) × 7% = 2,052,750
vat                  = 3,825,000 × 10% = 382,500
final_price          = 31,760,250
```

> Note: the original spec's example text shows profit 2,047,500 / final
> 31,755,000, which does not match its own formula. The formula is the
> source of truth; the unit tests pin the values above. If the business
> wants profit computed on the raw value alone, change **one place** (the
> engine's profit line, then the tests) — that is the point of the module.

## Precision

All arithmetic uses BCMath string math at 12 decimal places; the result is
converted to float once at the end. No intermediate floating-point drift.
Final rounding (optional) supports `nearest` (half-up), `up`, `down` to a
configurable step (e.g. round to the nearest 1,000).

## Rejection rules (never compute a bad price)

The engine returns `null` (and callers skip the product) when:

- weight or gold price is missing / non-numeric / ≤ 0;
- any percentage is negative;
- the making-charge percent is not numeric or outside 0–100.

A zero API price never flows into a product: `GPU_Sync` refuses it before
storage and the engine refuses it again at compute time (defense in depth).

## Changing the profit base (future)

The `profit_base` setting key exists (`raw_plus_making` default). When the
business needs another base (raw only, or configurable), implement it in the
engine as a switch on that input — do not add a second formula elsewhere.
