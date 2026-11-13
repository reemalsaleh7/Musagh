import { toast } from "sonner";
import { DemoError } from "./demo/errors";
import type { I18n } from "./i18n";
import type { DictKey } from "./i18n/dict";

export function errorText(e: unknown, i18n: I18n): string {
  if (e instanceof DemoError) {
    const base = i18n.t(`err.${e.code}` as DictKey);
    return e.message && e.message !== e.code && /^MS-/.test(e.message) ? `${base} (${e.message})` : base;
  }
  console.error(e);
  return i18n.t("err.generic");
}

/** Runs an action and shows a toast for success or a translated error. */
export function attempt<T>(i18n: I18n, fn: () => T, success?: string): T | undefined {
  try {
    const r = fn();
    if (success) toast.success(success);
    return r;
  } catch (e) {
    toast.error(errorText(e, i18n));
    return undefined;
  }
}
