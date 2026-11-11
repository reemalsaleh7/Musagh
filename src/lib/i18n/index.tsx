import { useEffect, useSyncExternalStore } from "react";
import type { Bilingual } from "../demo/types";
import { DICT, type DictKey } from "./dict";

export type Lang = "ar" | "en";
const KEY = "musagh.lang";
const listeners = new Set<() => void>();

function readLang(): Lang {
  if (typeof window === "undefined") return "ar";
  const v = window.localStorage.getItem(KEY);
  return v === "en" ? "en" : "ar";
}

export function setLang(lang: Lang) {
  window.localStorage.setItem(KEY, lang);
  listeners.forEach((l) => l());
}

function subscribe(cb: () => void) {
  listeners.add(cb);
  const onStorage = (e: StorageEvent) => e.key === KEY && cb();
  window.addEventListener("storage", onStorage);
  return () => {
    listeners.delete(cb);
    window.removeEventListener("storage", onStorage);
  };
}

export function useLang(): Lang {
  return useSyncExternalStore(subscribe, readLang, () => "ar" as Lang);
}

/** Keeps <html lang dir> in sync with the selected language. Render once near the root. */
export function LangSync() {
  const lang = useLang();
  useEffect(() => {
    document.documentElement.lang = lang;
    document.documentElement.dir = lang === "ar" ? "rtl" : "ltr";
  }, [lang]);
  return null;
}

const TZ = "Asia/Bahrain";
const nf3 = new Intl.NumberFormat("en-US", { minimumFractionDigits: 3, maximumFractionDigits: 3 });
const nf0 = new Intl.NumberFormat("en-US");
const nf2 = new Intl.NumberFormat("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export function makeFormatters(lang: Lang) {
  const locale = lang === "ar" ? "ar-BH-u-nu-latn" : "en-GB";
  const dt = new Intl.DateTimeFormat(locale, { timeZone: TZ, day: "numeric", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
  const d = new Intl.DateTimeFormat(locale, { timeZone: TZ, day: "numeric", month: "short", year: "numeric" });
  const dShort = new Intl.DateTimeFormat(locale, { timeZone: TZ, day: "numeric", month: "short" });
  const tm = new Intl.DateTimeFormat(locale, { timeZone: TZ, hour: "2-digit", minute: "2-digit" });
  return {
    money: (fils: number) => (lang === "ar" ? `${nf3.format(fils / 1000)} د.ب` : `BHD ${nf3.format(fils / 1000)}`),
    amount: (fils: number) => nf3.format(fils / 1000),
    weight: (mg: number) => `${nf3.format(mg / 1000)} ${lang === "ar" ? "غ" : "g"}`,
    num: (n: number) => nf0.format(n),
    pct: (bp: number) => `${nf2.format(bp / 100)}%`,
    dateTime: (isoStr: string) => dt.format(new Date(isoStr)),
    date: (isoStr: string) => d.format(new Date(isoStr)),
    dateShort: (isoStr: string) => dShort.format(new Date(isoStr)),
    time: (isoStr: string) => tm.format(new Date(isoStr)),
    relative: (isoStr: string) => {
      const diff = (new Date(isoStr).getTime() - Date.now()) / 1000;
      const rtf = new Intl.RelativeTimeFormat(lang === "ar" ? "ar-u-nu-latn" : "en", { numeric: "auto" });
      const abs = Math.abs(diff);
      if (abs < 60) return rtf.format(Math.round(diff), "second");
      if (abs < 3600) return rtf.format(Math.round(diff / 60), "minute");
      if (abs < 86400) return rtf.format(Math.round(diff / 3600), "hour");
      return rtf.format(Math.round(diff / 86400), "day");
    },
  };
}

export function useI18n() {
  const lang = useLang();
  const fmt = makeFormatters(lang);
  const idx = lang === "ar" ? 0 : 1;
  const t = (key: DictKey, vars?: Record<string, string | number>) => {
    const entry = DICT[key];
    let s: string = entry ? entry[idx] : key;
    if (vars) for (const [k, v] of Object.entries(vars)) s = s.replaceAll(`{${k}}`, String(v));
    return s;
  };
  return {
    lang,
    dir: (lang === "ar" ? "rtl" : "ltr") as "rtl" | "ltr",
    t,
    /** Inline bilingual copy for page-specific text. */
    tx: (ar: string, en: string) => (lang === "ar" ? ar : en),
    /** Picks the right side of a stored bilingual value. */
    L: (b: Bilingual | null | undefined) => (b ? (lang === "ar" ? b.ar || b.en : b.en || b.ar) : ""),
    fmt,
    setLang,
  };
}

export type I18n = ReturnType<typeof useI18n>;
