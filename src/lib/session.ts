import { useSyncExternalStore } from "react";
import { getState, useDemoState } from "./demo/store";
import type { Account, Branch, Shop } from "./demo/types";

export interface Session {
  accountId: string;
  activeBranchId: string | null;
  mode: "demo";
  startedAt: string;
}

const KEY = "musagh.session";
const listeners = new Set<() => void>();
let cache: Session | null | undefined;

function readSession(): Session | null {
  if (typeof window === "undefined") return null;
  if (cache !== undefined) return cache;
  try {
    const raw = window.localStorage.getItem(KEY);
    cache = raw ? (JSON.parse(raw) as Session) : null;
  } catch {
    cache = null;
  }
  return cache;
}

function writeSession(s: Session | null) {
  cache = s;
  if (s) window.localStorage.setItem(KEY, JSON.stringify(s));
  else window.localStorage.removeItem(KEY);
  listeners.forEach((l) => l());
}

export function getSession() {
  return readSession();
}

export function signInDemo(accountId: string) {
  const acc = getState().accounts.find((a) => a.id === accountId);
  if (!acc) throw new Error("Unknown demo account");
  const activeBranchId = acc.role === "branch" ? acc.branchId : (acc.branchIds?.[0] ?? null);
  writeSession({ accountId, activeBranchId, mode: "demo", startedAt: new Date().toISOString() });
  return acc;
}

export function signOut() {
  writeSession(null);
}

export function setActiveBranch(branchId: string) {
  const s = readSession();
  if (!s) return;
  writeSession({ ...s, activeBranchId: branchId });
}

function subscribe(cb: () => void) {
  listeners.add(cb);
  const onStorage = (e: StorageEvent) => {
    if (e.key === KEY) {
      cache = undefined;
      cb();
    }
  };
  window.addEventListener("storage", onStorage);
  return () => {
    listeners.delete(cb);
    window.removeEventListener("storage", onStorage);
  };
}

export function homePathFor(role: Account["role"]) {
  return role === "admin" ? "/admin" : role === "manager" ? "/overview" : "/sales";
}

export interface SessionContext {
  session: Session;
  account: Account;
  shop: Shop | null;
  /** Branch the user is acting on: fixed for branch accounts, selectable for managers. */
  branch: Branch | null;
  branches: Branch[];
}

export function useSession(): SessionContext | null {
  const session = useSyncExternalStore(subscribe, readSession, () => null);
  const state = useDemoState();
  if (!session) return null;
  const account = state.accounts.find((a) => a.id === session.accountId);
  if (!account) return null;
  const shop = state.shops.find((s) => s.id === account.shopId) ?? null;
  const branches =
    account.role === "branch"
      ? state.branches.filter((b) => b.id === account.branchId)
      : account.role === "manager"
        ? state.branches.filter((b) => account.branchIds?.includes(b.id))
        : [];
  const branch =
    branches.find((b) => b.id === session.activeBranchId) ?? branches[0] ?? null;
  return { session, account, shop, branch, branches };
}

export type Capability =
  | "sell"
  | "inventory"
  | "transfer"
  | "invoicePrint"
  | "support"
  | "approve"
  | "manageBranches"
  | "settings"
  | "insights"
  | "activity"
  | "subscription"
  | "viewCost"
  | "overview"
  | "admin";

export function can(account: Account | null | undefined, cap: Capability): boolean {
  if (!account || account.status !== "active") return false;
  if (account.role === "admin") return cap === "admin" || cap === "support";
  if (account.role === "manager") return cap !== "admin";
  const p = account.permissions;
  switch (cap) {
    case "sell":
      return p.sales;
    case "inventory":
      return p.inventory;
    case "transfer":
      return p.transfers;
    case "invoicePrint":
      return p.invoicePrint;
    case "support":
      return p.support;
    default:
      return false;
  }
}

/** Whether an account may act on a branch's records. */
export function canActOnBranch(account: Account, branchId: string) {
  if (account.role === "branch") return account.branchId === branchId;
  if (account.role === "manager") return !!account.branchIds?.includes(branchId);
  return false;
}
