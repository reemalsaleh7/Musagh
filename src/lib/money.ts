/**
 * Money is stored as integer fils (1 BHD = 1000 fils) and weight as integer milligrams.
 * All arithmetic stays in integers; divisions round half-up (away from zero) explicitly.
 */
export type Fils = number;

export function roundDiv(numerator: number, denominator: number): number {
  if (denominator <= 0) throw new Error("roundDiv: denominator must be positive");
  const sign = numerator < 0 ? -1 : 1;
  const a = Math.abs(numerator);
  return sign * Math.floor((2 * a + denominator) / (2 * denominator));
}

export const bhdToFils = (bhd: number): Fils => Math.round(bhd * 1000);
export const filsToBhd = (fils: Fils): number => fils / 1000;
export const gramsToMg = (g: number): number => Math.round(g * 1000);
export const mgToGrams = (mg: number): number => mg / 1000;

export function sumFils(values: Fils[]): Fils {
  return values.reduce((a, b) => a + b, 0);
}
