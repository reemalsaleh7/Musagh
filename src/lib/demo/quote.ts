import { priceLine, priceQuote, selectRate, type QuoteLine, type QuoteTotals, type SelectedRate } from "../pricing";
import type { GoldItem, GoldRate, ShopSettings } from "./types";
import { DemoError } from "./errors";

export interface QuoteLineWithItem extends QuoteLine {
  item: GoldItem;
  selected: SelectedRate;
}

export interface Quote {
  lines: QuoteLineWithItem[];
  totals: QuoteTotals;
  /** Oldest rate timestamp used in this quote (drives the stale warning). */
  rateFetchedAt: string | null;
  rateSource: string | null;
}

export type RateHealth = "fresh" | "stale" | "unavailable";

export function rateHealth(fetchedAt: string | null, settings: ShopSettings, now = Date.now()): RateHealth {
  if (!fetchedAt) return "unavailable";
  const ageMin = (now - new Date(fetchedAt).getTime()) / 60000;
  if (ageMin > settings.rateMaxAgeHours * 60) return "unavailable";
  if (ageMin > settings.rateRefreshMinutes * 2) return "stale";
  return "fresh";
}

export function buildQuote(
  rates: GoldRate[],
  settings: ShopSettings,
  items: GoldItem[],
  discountFils: number,
  asOf?: string,
): Quote {
  const pool = asOf ? rates.filter((r) => r.fetchedAt <= asOf) : rates;
  const selections = items.map((item) => {
    const sel = selectRate(pool, item.karat, settings.currency, "g");
    if (!sel) throw new DemoError("NO_RATE");
    return { item, sel, base: priceLine(item, sel.karatRateFils) };
  });
  const subtotal = selections.reduce((a, s) => a + s.base.subtotalFils, 0);
  if (discountFils > subtotal) throw new DemoError("DISCOUNT_EXCEEDS_SUBTOTAL");
  const q = priceQuote(
    selections.map((s) => s.base),
    discountFils,
    settings.tax,
  );
  const fetched = selections.map((s) => s.sel.rate.fetchedAt).sort();
  return {
    lines: q.lines.map((l, i) => ({ ...l, item: selections[i].item, selected: selections[i].sel })),
    totals: q.totals,
    rateFetchedAt: fetched[0] ?? null,
    rateSource: selections[0]?.sel.rate.source ?? null,
  };
}

export function quoteKey(branchId: string, itemIds: string[], discountFils: number): string {
  return `${branchId}|${[...itemIds].sort().join(",")}|${discountFils}`;
}
