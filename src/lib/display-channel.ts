import type { Fils } from "./money";
import type { Bilingual, ItemType } from "./demo/types";

/** Customer-safe payload: no costs, profits, stock lists, staff controls or other customers' data. */
export interface DisplayLine {
  code: string;
  photo: string | null;
  type: ItemType;
  description: Bilingual;
  karat: number;
  weightMg: number;
  goldFils: Fils;
  makingFils: Fils;
  feesFils: Fils;
  discountFils: Fils;
  vatFils: Fils;
  totalFils: Fils;
}

export interface DisplayPayload {
  state: "waiting" | "quote" | "completed";
  lines: DisplayLine[];
  totals: { goldFils: Fils; makingFils: Fils; feesFils: Fils; discountFils: Fils; vatFils: Fils; totalFils: Fils } | null;
  vatRateBp: number;
  rateFetchedAt: string | null;
  invoiceNo: string | null;
  updatedAt: string;
}

export interface DisplaySessionInfo {
  token: string;
  expiresAt: string;
  revoked: boolean;
  shopName: Bilingual;
  branchName: Bilingual;
}

const payloadKey = (token: string) => `musagh.display.${token}`;
const sessionKey = (token: string) => `musagh.displaysession.${token}`;
const CHANNEL = "musagh-customer-display";

function channel() {
  return typeof BroadcastChannel !== "undefined" ? new BroadcastChannel(CHANNEL) : null;
}

export function publishSession(info: DisplaySessionInfo) {
  window.localStorage.setItem(sessionKey(info.token), JSON.stringify(info));
  const ch = channel();
  ch?.postMessage({ kind: "session", token: info.token });
  ch?.close();
}

export function publishDisplay(token: string, payload: DisplayPayload) {
  window.localStorage.setItem(payloadKey(token), JSON.stringify(payload));
  const ch = channel();
  ch?.postMessage({ kind: "payload", token });
  ch?.close();
}

export function readDisplay(token: string): { session: DisplaySessionInfo | null; payload: DisplayPayload | null } {
  const parse = <T,>(k: string): T | null => {
    try {
      const raw = window.localStorage.getItem(k);
      return raw ? (JSON.parse(raw) as T) : null;
    } catch {
      return null;
    }
  };
  return { session: parse<DisplaySessionInfo>(sessionKey(token)), payload: parse<DisplayPayload>(payloadKey(token)) };
}

export function watchDisplay(token: string, cb: () => void) {
  const ch = channel();
  const onMsg = (e: MessageEvent) => e.data?.token === token && cb();
  ch?.addEventListener("message", onMsg);
  const onStorage = (e: StorageEvent) => (e.key === payloadKey(token) || e.key === sessionKey(token)) && cb();
  window.addEventListener("storage", onStorage);
  return () => {
    ch?.removeEventListener("message", onMsg);
    ch?.close();
    window.removeEventListener("storage", onStorage);
  };
}

export const emptyDisplay = (): DisplayPayload => ({
  state: "waiting",
  lines: [],
  totals: null,
  vatRateBp: 0,
  rateFetchedAt: null,
  invoiceNo: null,
  updatedAt: new Date().toISOString(),
});
