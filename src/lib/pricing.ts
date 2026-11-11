import { roundDiv, type Fils } from "./money";

export type Karat = 18 | 21 | 22 | 24;
export type MakingBasis = "per_gram" | "per_item" | "percent_gold";

export interface PricingItem {
  id: string;
  karat: Karat;
  weightMg: number;
  makingBasis: MakingBasis;
  /** per_gram: fils per gram · per_item: fils · percent_gold: basis points of gold value */
  makingValue: number;
  feesFils: Fils;
}

export interface RateLike {
  id: string;
  karat: Karat;
  currency: string;
  unit: string;
  pricePerUnitFils: Fils;
  source: string;
  fetchedAt: string;
}

export interface TaxConfig {
  enabled: boolean;
  rateBp: number;
  /** value_add: tax applies to making charges + fees after discount; full: whole line after discount */
  base: "value_add" | "full";
}

export interface SelectedRate {
  rate: RateLike;
  karatRateFils: Fils;
  derived: boolean;
}

/**
 * Picks the latest rate matching currency + unit. A rate quoted for the item's karat is used
 * as-is; otherwise the latest 24K rate is scaled by karat / 24 (converted exactly once).
 */
export function selectRate(
  rates: RateLike[],
  karat: Karat,
  currency = "BHD",
  unit = "g",
): SelectedRate | null {
  const usable = rates
    .filter((r) => r.currency === currency && r.unit === unit)
    .sort((a, b) => b.fetchedAt.localeCompare(a.fetchedAt));
  const exact = usable.find((r) => r.karat === karat);
  const base24 = usable.find((r) => r.karat === 24);
  if (exact && (!base24 || exact.fetchedAt >= base24.fetchedAt)) {
    return { rate: exact, karatRateFils: exact.pricePerUnitFils, derived: false };
  }
  if (base24) {
    return {
      rate: base24,
      karatRateFils: karat === 24 ? base24.pricePerUnitFils : roundDiv(base24.pricePerUnitFils * karat, 24),
      derived: karat !== 24,
    };
  }
  return null;
}

export interface LineBase {
  itemId: string;
  goldFils: Fils;
  makingFils: Fils;
  feesFils: Fils;
  subtotalFils: Fils;
}

export function priceLine(item: PricingItem, karatRateFils: Fils): LineBase {
  const goldFils = roundDiv(item.weightMg * karatRateFils, 1000);
  let makingFils: Fils;
  switch (item.makingBasis) {
    case "per_gram":
      makingFils = roundDiv(item.weightMg * item.makingValue, 1000);
      break;
    case "per_item":
      makingFils = item.makingValue;
      break;
    case "percent_gold":
      makingFils = roundDiv(goldFils * item.makingValue, 10000);
      break;
  }
  return {
    itemId: item.id,
    goldFils,
    makingFils,
    feesFils: item.feesFils,
    subtotalFils: goldFils + makingFils + item.feesFils,
  };
}

export interface QuoteLine extends LineBase {
  discountFils: Fils;
  taxableFils: Fils;
  vatFils: Fils;
  totalFils: Fils;
}

export interface QuoteTotals {
  goldFils: Fils;
  makingFils: Fils;
  feesFils: Fils;
  subtotalFils: Fils;
  discountFils: Fils;
  vatFils: Fils;
  totalFils: Fils;
}

/** Splits a sale-level discount across lines proportionally to their subtotal; last line takes the remainder. */
export function allocateDiscount(subtotals: Fils[], discountFils: Fils): Fils[] {
  const sum = subtotals.reduce((a, b) => a + b, 0);
  if (sum === 0 || discountFils === 0) return subtotals.map(() => 0);
  let used = 0;
  return subtotals.map((s, i) => {
    if (i === subtotals.length - 1) return discountFils - used;
    const share = roundDiv(discountFils * s, sum);
    used += share;
    return share;
  });
}

export function priceQuote(
  lines: LineBase[],
  discountFils: Fils,
  tax: TaxConfig,
): { lines: QuoteLine[]; totals: QuoteTotals } {
  const subtotal = lines.reduce((a, l) => a + l.subtotalFils, 0);
  if (discountFils < 0) throw new Error("DISCOUNT_NEGATIVE");
  if (discountFils > subtotal) throw new Error("DISCOUNT_EXCEEDS_SUBTOTAL");
  const alloc = allocateDiscount(
    lines.map((l) => l.subtotalFils),
    discountFils,
  );
  const out: QuoteLine[] = lines.map((l, i) => {
    const d = alloc[i];
    const taxable =
      tax.base === "value_add" ? Math.max(0, l.makingFils + l.feesFils - d) : l.subtotalFils - d;
    const vat = tax.enabled ? roundDiv(taxable * tax.rateBp, 10000) : 0;
    return { ...l, discountFils: d, taxableFils: taxable, vatFils: vat, totalFils: l.subtotalFils - d + vat };
  });
  const totals: QuoteTotals = {
    goldFils: out.reduce((a, l) => a + l.goldFils, 0),
    makingFils: out.reduce((a, l) => a + l.makingFils, 0),
    feesFils: out.reduce((a, l) => a + l.feesFils, 0),
    subtotalFils: subtotal,
    discountFils,
    vatFils: out.reduce((a, l) => a + l.vatFils, 0),
    totalFils: out.reduce((a, l) => a + l.totalFils, 0),
  };
  return { lines: out, totals };
}

/** True when the discount stays within the branch limit (exact integer comparison, no rounding). */
export function withinDiscountLimit(discountFils: Fils, subtotalFils: Fils, limitBp: number): boolean {
  return discountFils * 10000 <= limitBp * subtotalFils;
}
