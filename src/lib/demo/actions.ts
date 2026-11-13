import { roundDiv } from "../money";
import { withinDiscountLimit } from "../pricing";
import { can, canActOnBranch, type Capability } from "../session";
import { DemoError } from "./errors";
import { buildQuote, quoteKey, rateHealth } from "./quote";
import { pushRate, iso, DEMO_RATE_SOURCE } from "./seed";
import { getState, mutate } from "./store";
import type {
  Account,
  ActivityLog,
  Branch,
  DemoState,
  GoldItem,
  ItemType,
  PaymentMethod,
  Permissions,
  ReturnRequest,
  Sale,
  ShopSettings,
  Subscription,
} from "./types";
import type { Karat, MakingBasis } from "../pricing";

const uid = (p: string) => `${p}_${Math.random().toString(36).slice(2, 10)}`;
const nowIso = () => new Date().toISOString();

function actorIn(s: DemoState, actorId: string): Account {
  const a = s.accounts.find((x) => x.id === actorId);
  if (!a || a.status !== "active") throw new DemoError("FORBIDDEN");
  return a;
}
function require(a: Account, cap: Capability) {
  if (!can(a, cap)) throw new DemoError("FORBIDDEN");
}
function requireBranch(a: Account, branchId: string) {
  if (!canActOnBranch(a, branchId)) throw new DemoError("FORBIDDEN");
}
function addLog(s: DemoState, entry: Omit<ActivityLog, "id" | "at"> & { at?: string }) {
  s.activity.unshift({ id: uid("log"), at: entry.at ?? nowIso(), ...entry });
}
export function settingsFor(s: DemoState, shopId: string): ShopSettings {
  const st = s.settings.find((x) => x.shopId === shopId);
  if (!st) throw new DemoError("NOT_FOUND");
  return st;
}

// ───────────────────────── Sales ─────────────────────────

export interface CompleteSaleInput {
  actorId: string;
  branchId: string;
  itemIds: string[];
  discountFils: number;
  paymentMethod: PaymentMethod;
  paymentRef: string;
  customerName: string;
  idempotencyKey: string;
  approvalId?: string | null;
}

/** Validates every precondition first, then writes sale + invoice + item status in one commit. */
export function completeSale(input: CompleteSaleInput): Sale {
  return mutate((s) => {
    const existing = s.sales.find((x) => x.idempotencyKey === input.idempotencyKey);
    if (existing) return existing;
    const actor = actorIn(s, input.actorId);
    require(actor, "sell");
    requireBranch(actor, input.branchId);
    if (input.itemIds.length === 0) throw new DemoError("EMPTY_SALE");
    if (new Set(input.itemIds).size !== input.itemIds.length) throw new DemoError("DUPLICATE_ITEM");
    if (input.paymentMethod !== "cash" && !input.paymentRef.trim()) throw new DemoError("PAYMENT_REF_REQUIRED");
    const items = input.itemIds.map((id) => {
      const it = s.items.find((i) => i.id === id);
      if (!it) throw new DemoError("ITEM_NOT_FOUND");
      if (it.status !== "available") throw new DemoError("ITEM_NOT_AVAILABLE", it.code);
      if (it.branchId !== input.branchId) throw new DemoError("ITEM_WRONG_BRANCH", it.code);
      return it;
    });
    const shop = s.shops.find((x) => x.id === actor.shopId)!;
    const branch = s.branches.find((b) => b.id === input.branchId)!;
    const settings = settingsFor(s, shop.id);
    const q = buildQuote(s.rates, settings, items, input.discountFils);
    if (rateHealth(q.rateFetchedAt, settings) === "unavailable") throw new DemoError("RATE_UNAVAILABLE");

    let approvalId: string | null = null;
    if (!withinDiscountLimit(input.discountFils, q.totals.subtotalFils, branch.discountLimitBp)) {
      const key = quoteKey(input.branchId, input.itemIds, input.discountFils);
      const approval = s.discountApprovals.find(
        (d) => d.id === input.approvalId && d.status === "approved" && d.quoteKey === key,
      );
      if (!approval) {
        const pending = s.discountApprovals.find((d) => d.quoteKey === key && d.status === "pending");
        throw new DemoError(pending ? "DISCOUNT_NEEDS_APPROVAL" : "APPROVAL_MISMATCH");
      }
      approval.status = "used";
      approvalId = approval.id;
    }

    s.counters.invoice[shop.id] = (s.counters.invoice[shop.id] ?? 1000) + 1;
    const seq = s.counters.invoice[shop.id];
    const at = nowIso();
    const sale: Sale = {
      id: uid("sale"),
      invoiceNo: `INV-${seq}`,
      shopId: shop.id,
      branchId: branch.id,
      accountId: actor.id,
      createdAt: at,
      paymentMethod: input.paymentMethod,
      paymentRef: input.paymentRef.trim(),
      paymentConfirmed: true,
      customerName: input.customerName.trim(),
      lines: q.lines.map((l, i) => ({
        id: `${uid("line")}_${i + 1}`,
        itemId: l.item.id,
        itemCode: l.item.code,
        type: l.item.type,
        description: l.item.description,
        karat: l.item.karat,
        weightMg: l.item.weightMg,
        rateId: l.selected.rate.id,
        rateSource: l.selected.rate.source,
        rateFetchedAt: l.selected.rate.fetchedAt,
        karatRateFils: l.selected.karatRateFils,
        rateDerived: l.selected.derived,
        makingBasis: l.item.makingBasis,
        makingValue: l.item.makingValue,
        goldFils: l.goldFils,
        makingFils: l.makingFils,
        feesFils: l.feesFils,
        subtotalFils: l.subtotalFils,
        discountFils: l.discountFils,
        taxableFils: l.taxableFils,
        vatFils: l.vatFils,
        totalFils: l.totalFils,
        costFils: l.item.costFils,
      })),
      totals: q.totals,
      tax: { ...settings.tax },
      discountApprovalId: approvalId,
      idempotencyKey: input.idempotencyKey,
      shopSnapshot: { name: shop.name, crNumber: shop.crNumber, address: shop.address, phone: shop.phone, email: shop.email },
      branchSnapshot: { name: branch.name, address: branch.address, phone: branch.phone },
      accountSnapshot: actor.displayName,
    };
    if (approvalId) s.discountApprovals.find((d) => d.id === approvalId)!.usedBySaleId = sale.id;
    for (const it of items) it.status = "sold";
    s.sales.unshift(sale);
    addLog(s, {
      shopId: shop.id,
      branchId: branch.id,
      accountId: actor.id,
      action: "sale_completed",
      recordType: "sale",
      recordId: sale.id,
      details: `${sale.invoiceNo} · ${items.map((i) => i.code).join(", ")}`,
    });
    return sale;
  });
}

export function requestDiscountApproval(input: {
  actorId: string;
  branchId: string;
  itemIds: string[];
  discountFils: number;
  note: string;
}) {
  return mutate((s) => {
    const actor = actorIn(s, input.actorId);
    require(actor, "sell");
    requireBranch(actor, input.branchId);
    const items = input.itemIds.map((id) => s.items.find((i) => i.id === id)!);
    const q = buildQuote(s.rates, settingsFor(s, actor.shopId!), items, input.discountFils);
    const key = quoteKey(input.branchId, input.itemIds, input.discountFils);
    const existing = s.discountApprovals.find((d) => d.quoteKey === key && (d.status === "pending" || d.status === "approved"));
    if (existing) return existing;
    const d = {
      id: uid("dap"),
      shopId: actor.shopId!,
      branchId: input.branchId,
      requestedBy: actor.id,
      requestedAt: nowIso(),
      itemIds: [...input.itemIds],
      discountFils: input.discountFils,
      subtotalFils: q.totals.subtotalFils,
      quoteKey: key,
      note: input.note.trim(),
      status: "pending" as const,
    };
    s.discountApprovals.unshift(d);
    addLog(s, {
      shopId: actor.shopId,
      branchId: input.branchId,
      accountId: actor.id,
      action: "discount_requested",
      recordType: "discount",
      recordId: d.id,
      details: `${(d.discountFils / 1000).toFixed(3)} BHD · ${((d.discountFils * 100) / d.subtotalFils).toFixed(2)}%`,
    });
    return d;
  });
}

export function decideDiscount(actorId: string, id: string, approve: boolean, reason: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "approve");
    const d = s.discountApprovals.find((x) => x.id === id);
    if (!d) throw new DemoError("NOT_FOUND");
    requireBranch(actor, d.branchId);
    if (d.status !== "pending") throw new DemoError("VALIDATION");
    if (!approve && !reason.trim()) throw new DemoError("REASON_REQUIRED");
    d.status = approve ? "approved" : "rejected";
    d.decision = { by: actor.id, at: nowIso(), reason: reason.trim() };
    addLog(s, { shopId: d.shopId, branchId: d.branchId, accountId: actor.id, action: "discount_decided", recordType: "discount", recordId: d.id, details: d.status });
    return d;
  });
}

// ───────────────────────── Transfers ─────────────────────────

export function dispatchTransfer(actorId: string, itemId: string, toBranchId: string, note: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "transfer");
    const it = s.items.find((i) => i.id === itemId);
    if (!it) throw new DemoError("ITEM_NOT_FOUND");
    requireBranch(actor, it.branchId);
    if (it.status !== "available") throw new DemoError("ITEM_NOT_AVAILABLE", it.code);
    if (it.branchId === toBranchId) throw new DemoError("SAME_BRANCH");
    const dest = s.branches.find((b) => b.id === toBranchId && b.shopId === it.shopId);
    if (!dest) throw new DemoError("NOT_FOUND");
    it.status = "in_transit";
    const t = {
      id: uid("trf"),
      shopId: it.shopId,
      itemId,
      fromBranchId: it.branchId,
      toBranchId,
      status: "in_transit" as const,
      note: note.trim(),
      dispatchedBy: actor.id,
      dispatchedAt: nowIso(),
    };
    s.transfers.unshift(t);
    addLog(s, { shopId: it.shopId, branchId: it.branchId, accountId: actor.id, action: "item_dispatched", recordType: "transfer", recordId: t.id, details: it.code });
    return t;
  });
}

export function receiveTransfer(actorId: string, transferId: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "transfer");
    const t = s.transfers.find((x) => x.id === transferId);
    if (!t) throw new DemoError("NOT_FOUND");
    requireBranch(actor, t.toBranchId);
    if (t.status !== "in_transit" && t.status !== "issue_reported") throw new DemoError("TRANSFER_NOT_PENDING");
    const it = s.items.find((i) => i.id === t.itemId)!;
    if (it.status !== "in_transit") throw new DemoError("TRANSFER_NOT_PENDING");
    it.branchId = t.toBranchId;
    it.status = "available";
    if (t.status === "issue_reported") {
      t.status = "resolved";
      t.resolution = { outcome: "received", note: "", by: actor.id, at: nowIso() };
    } else t.status = "received";
    t.receivedBy = actor.id;
    t.receivedAt = nowIso();
    addLog(s, { shopId: t.shopId, branchId: t.toBranchId, accountId: actor.id, action: "item_received", recordType: "transfer", recordId: t.id, details: it.code });
    return t;
  });
}

export function reportTransferIssue(actorId: string, transferId: string, reason: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "transfer");
    if (!reason.trim()) throw new DemoError("REASON_REQUIRED");
    const t = s.transfers.find((x) => x.id === transferId);
    if (!t) throw new DemoError("NOT_FOUND");
    requireBranch(actor, t.toBranchId);
    if (t.status !== "in_transit") throw new DemoError("TRANSFER_NOT_PENDING");
    t.status = "issue_reported";
    t.issue = { reason: reason.trim(), by: actor.id, at: nowIso() };
    addLog(s, { shopId: t.shopId, branchId: t.toBranchId, accountId: actor.id, action: "transfer_issue", recordType: "transfer", recordId: t.id, details: reason.trim() });
    return t;
  });
}

export function resolveTransfer(actorId: string, transferId: string, note: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "approve");
    if (!note.trim()) throw new DemoError("REASON_REQUIRED");
    const t = s.transfers.find((x) => x.id === transferId);
    if (!t || t.status !== "issue_reported") throw new DemoError("TRANSFER_NOT_PENDING");
    requireBranch(actor, t.fromBranchId);
    const it = s.items.find((i) => i.id === t.itemId)!;
    it.status = "available"; // returned to source branch stock
    t.status = "resolved";
    t.resolution = { outcome: "returned_to_source", note: note.trim(), by: actor.id, at: nowIso() };
    addLog(s, { shopId: t.shopId, branchId: t.fromBranchId, accountId: actor.id, action: "transfer_resolved", recordType: "transfer", recordId: t.id, details: note.trim() });
    return t;
  });
}

// ───────────────────────── Returns ─────────────────────────

export function returnEligibility(s: DemoState, sale: Sale, lineId: string, now = Date.now()) {
  const settings = settingsFor(s, sale.shopId);
  const deadline = new Date(sale.createdAt).getTime() + settings.returnWindowHours * 3600_000;
  const existing = s.returns.find((r) => r.lineId === lineId && r.status !== "rejected");
  return {
    deadline: iso(deadline),
    expired: now > deadline,
    existing: existing ?? null,
    eligible: now <= deadline && !existing,
    hoursLeft: Math.max(0, Math.floor((deadline - now) / 3600_000)),
  };
}

export function requestReturn(actorId: string, saleId: string, lineId: string, reason: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "sell");
    const sale = s.sales.find((x) => x.id === saleId);
    if (!sale) throw new DemoError("NOT_FOUND");
    requireBranch(actor, sale.branchId);
    const line = sale.lines.find((l) => l.id === lineId);
    if (!line) throw new DemoError("NOT_FOUND");
    if (!reason.trim()) throw new DemoError("REASON_REQUIRED");
    const el = returnEligibility(s, sale, lineId);
    if (el.existing) throw new DemoError("RETURN_EXISTS");
    if (el.expired) {
      // Blocked attempts are still recorded for auditability (written in a separate commit below).
      throw new DemoError("RETURN_WINDOW_EXPIRED");
    }
    const r: ReturnRequest = {
      id: uid("ret"),
      shopId: sale.shopId,
      saleId,
      lineId,
      itemId: line.itemId,
      branchId: sale.branchId,
      reason: reason.trim(),
      status: "pending",
      requestedBy: actor.id,
      requestedAt: nowIso(),
      paidFils: line.totalFils,
    };
    s.returns.unshift(r);
    addLog(s, { shopId: sale.shopId, branchId: sale.branchId, accountId: actor.id, action: "return_requested", recordType: "return", recordId: r.id, details: `${sale.invoiceNo} · ${line.itemCode}` });
    return r;
  });
}

export function logBlockedReturn(actorId: string, saleId: string, lineCode: string) {
  mutate((s) => {
    const sale = s.sales.find((x) => x.id === saleId);
    if (!sale) return;
    addLog(s, { shopId: sale.shopId, branchId: sale.branchId, accountId: actorId, action: "return_blocked", recordType: "sale", recordId: sale.id, details: `${sale.invoiceNo} · ${lineCode} · outside return window` });
  });
}

export function decideReturn(actorId: string, id: string, approve: boolean, reason: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "approve");
    if (!reason.trim()) throw new DemoError("REASON_REQUIRED");
    const r = s.returns.find((x) => x.id === id);
    if (!r) throw new DemoError("NOT_FOUND");
    requireBranch(actor, r.branchId);
    if (r.status !== "pending") throw new DemoError("VALIDATION");
    r.status = approve ? "approved" : "rejected";
    r.decision = { by: actor.id, at: nowIso(), reason: reason.trim() };
    addLog(s, { shopId: r.shopId, branchId: r.branchId, accountId: actor.id, action: "return_decided", recordType: "return", recordId: r.id, details: r.status });
    return r;
  });
}

export function completeRefund(
  actorId: string,
  id: string,
  input: { condition: "good" | "damaged" | "needs_inspection"; restock: boolean },
) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "sell");
    const r = s.returns.find((x) => x.id === id);
    if (!r) throw new DemoError("NOT_FOUND");
    requireBranch(actor, r.branchId);
    if (r.status === "refunded") throw new DemoError("ALREADY_REFUNDED");
    if (r.status !== "approved") throw new DemoError("RETURN_NOT_APPROVED");
    const dup = s.returns.find((x) => x.lineId === r.lineId && x.status === "refunded");
    if (dup) throw new DemoError("ALREADY_REFUNDED");
    const sale = s.sales.find((x) => x.id === r.saleId)!;
    const line = sale.lines.find((l) => l.id === r.lineId)!;
    const restock = input.condition === "good" && input.restock;
    r.status = "refunded";
    r.refund = { amountFils: line.totalFils, method: sale.paymentMethod, condition: input.condition, restock, by: actor.id, at: nowIso() };
    const it = s.items.find((i) => i.id === r.itemId)!;
    it.status = restock ? "available" : "pending_inspection";
    it.branchId = r.branchId;
    addLog(s, { shopId: r.shopId, branchId: r.branchId, accountId: actor.id, action: "refund_completed", recordType: "return", recordId: r.id, details: `${sale.invoiceNo} · ${line.itemCode} · ${(line.totalFils / 1000).toFixed(3)} BHD` });
    return r;
  });
}

export function releaseInspectedItem(actorId: string, itemId: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "approve");
    const it = s.items.find((i) => i.id === itemId);
    if (!it || it.status !== "pending_inspection") throw new DemoError("VALIDATION");
    requireBranch(actor, it.branchId);
    it.status = "available";
    addLog(s, { shopId: it.shopId, branchId: it.branchId, accountId: actor.id, action: "item_registered", recordType: "item", recordId: it.id, details: `${it.code} · released after inspection` });
    return it;
  });
}

// ───────────────────────── Inventory ─────────────────────────

export interface NewItemRow {
  type: ItemType;
  karat: Karat;
  weightMg: number;
  descriptionAr: string;
  descriptionEn: string;
  supplier: string;
  costFils: number;
  makingBasis: MakingBasis;
  makingValue: number;
  feesFils: number;
  photo?: string | null;
}

export function registerItems(actorId: string, branchId: string, rows: NewItemRow[]): GoldItem[] {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "inventory");
    requireBranch(actor, branchId);
    if (rows.length === 0) throw new DemoError("VALIDATION");
    const created: GoldItem[] = [];
    for (const r of rows) {
      if (!(r.weightMg > 0) || ![18, 21, 22, 24].includes(r.karat)) throw new DemoError("VALIDATION");
      const seq = s.counters.item++;
      const it: GoldItem = {
        id: `itm_${seq}`,
        code: `MS-${seq}`,
        shopId: actor.shopId!,
        branchId,
        type: r.type,
        description: { ar: r.descriptionAr || r.descriptionEn, en: r.descriptionEn || r.descriptionAr },
        photo: r.photo ?? null,
        karat: r.karat,
        weightMg: r.weightMg,
        supplier: r.supplier,
        costFils: r.costFils,
        makingBasis: r.makingBasis,
        makingValue: r.makingValue,
        feesFils: r.feesFils,
        status: "available",
        createdAt: nowIso(),
        createdBy: actor.id,
      };
      s.items.push(it);
      created.push(it);
      addLog(s, { shopId: it.shopId, branchId, accountId: actor.id, action: "item_registered", recordType: "item", recordId: it.id, details: `${it.code} · ${it.karat}K · ${(it.weightMg / 1000).toFixed(3)} g` });
    }
    return created;
  });
}

export function logLabelPrint(actorId: string, codes: string[]) {
  mutate((s) => {
    const actor = s.accounts.find((a) => a.id === actorId);
    if (!actor) return;
    addLog(s, { shopId: actor.shopId, branchId: actor.branchId, accountId: actor.id, action: "label_printed", recordType: "item", recordId: codes[0] ?? "", details: `${codes.length} label(s): ${codes.slice(0, 6).join(", ")}${codes.length > 6 ? "…" : ""}` });
  });
}

// ───────────────────────── Rates ─────────────────────────

/** Simulated demo provider: appends a new 24K + 21K quote near the previous value. */
export function refreshDemoRates(actorId: string | null) {
  return mutate((s) => {
    const last = [...s.rates].filter((r) => r.karat === 24).sort((a, b) => b.fetchedAt.localeCompare(a.fetchedAt))[0];
    const prev = last ? last.pricePerUnitFils / 1000 : 48;
    const next = prev * (1 + (Math.random() - 0.5) * 0.006);
    pushRate(s.rates, next, Date.now(), DEMO_RATE_SOURCE);
    if (actorId) {
      const actor = s.accounts.find((a) => a.id === actorId);
      addLog(s, { shopId: actor?.shopId ?? null, branchId: null, accountId: actorId, action: "rate_refreshed", recordType: "rate", recordId: s.rates[s.rates.length - 1].id, details: `24K ${next.toFixed(3)} BHD/g (demo)` });
    }
  });
}

// ───────────────────────── Settings & branches ─────────────────────────

export function updateShopProfile(actorId: string, patch: Partial<Pick<DemoState["shops"][number], "name" | "crNumber" | "address" | "phone" | "email">>) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "settings");
    const shop = s.shops.find((x) => x.id === actor.shopId)!;
    Object.assign(shop, patch);
    addLog(s, { shopId: shop.id, branchId: null, accountId: actor.id, action: "settings_changed", recordType: "shop", recordId: shop.id, details: `Shop profile: ${Object.keys(patch).join(", ")}` });
  });
}

export function updatePricingSettings(actorId: string, patch: Partial<Omit<ShopSettings, "shopId">>) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "settings");
    const st = settingsFor(s, actor.shopId!);
    Object.assign(st, patch);
    addLog(s, { shopId: st.shopId, branchId: null, accountId: actor.id, action: "settings_changed", recordType: "settings", recordId: st.shopId, details: `Pricing settings: ${Object.keys(patch).join(", ")}` });
  });
}

export function upsertBranch(actorId: string, input: Omit<Branch, "shopId" | "id"> & { id?: string }) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "manageBranches");
    if (!input.name.en.trim() && !input.name.ar.trim()) throw new DemoError("VALIDATION");
    if (input.id) {
      const b = s.branches.find((x) => x.id === input.id && x.shopId === actor.shopId);
      if (!b) throw new DemoError("NOT_FOUND");
      Object.assign(b, input);
      addLog(s, { shopId: b.shopId, branchId: b.id, accountId: actor.id, action: "branch_changed", recordType: "branch", recordId: b.id, details: `Updated ${b.name.en}` });
      return b;
    }
    const b: Branch = { ...input, id: uid("br"), shopId: actor.shopId! };
    s.branches.push(b);
    const mgr = s.accounts.find((a) => a.id === actor.id)!;
    mgr.branchIds = [...(mgr.branchIds ?? []), b.id];
    addLog(s, { shopId: b.shopId, branchId: b.id, accountId: actor.id, action: "branch_changed", recordType: "branch", recordId: b.id, details: `Added ${b.name.en}` });
    return b;
  });
}

export function upsertBranchAccount(actorId: string, branchId: string, input: { email: string; permissions: Permissions; status?: Account["status"] }) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "manageBranches");
    requireBranch(actor, branchId);
    const branch = s.branches.find((b) => b.id === branchId)!;
    let acc = s.accounts.find((a) => a.role === "branch" && a.branchId === branchId);
    if (s.accounts.some((a) => a.email.toLowerCase() === input.email.toLowerCase() && a.id !== acc?.id)) throw new DemoError("VALIDATION", "email");
    if (acc) {
      acc.email = input.email;
      acc.permissions = input.permissions;
      if (input.status) acc.status = input.status;
    } else {
      acc = {
        id: uid("acc"),
        role: "branch",
        shopId: actor.shopId,
        branchId,
        displayName: { ar: `حساب ${branch.name.ar}`, en: `${branch.name.en} account` },
        email: input.email,
        status: "invited",
        activationToken: uid("act"),
        permissions: input.permissions,
        createdAt: nowIso(),
      };
      s.accounts.push(acc);
    }
    addLog(s, { shopId: actor.shopId, branchId, accountId: actor.id, action: "account_changed", recordType: "account", recordId: acc.id, details: `${acc.email} · ${Object.entries(acc.permissions).filter(([, v]) => v).map(([k]) => k).join(", ")}` });
    return acc;
  });
}

export function activateAccount(token: string) {
  return mutate((s) => {
    const acc = s.accounts.find((a) => a.activationToken === token);
    if (!acc) throw new DemoError("NOT_FOUND");
    acc.status = "active";
    acc.activationToken = undefined;
    const shop = s.shops.find((x) => x.id === acc.shopId);
    if (shop && shop.status === "pending_activation" && acc.role === "manager") shop.status = "active";
    const sub = s.subscriptions.find((x) => x.shopId === acc.shopId && x.status === "pending");
    if (sub && new Date(sub.startDate).getTime() <= Date.now() + 2 * 86400_000) sub.status = "active";
    return acc;
  });
}

// ───────────────────────── Support ─────────────────────────

export function createTicket(actorId: string, input: { subject: string; description: string; screenshots: string[] }) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "support");
    if (!input.subject.trim() || !input.description.trim()) throw new DemoError("VALIDATION");
    s.counters.ticket += 1;
    const t = {
      id: uid("tkt"),
      number: `T-${s.counters.ticket}`,
      shopId: actor.shopId!,
      branchId: actor.branchId,
      accountId: actor.id,
      subject: input.subject.trim(),
      description: input.description.trim(),
      screenshots: input.screenshots,
      status: "open" as const,
      createdAt: nowIso(),
      updatedAt: nowIso(),
      replies: [],
    };
    s.tickets.unshift(t);
    addLog(s, { shopId: t.shopId, branchId: t.branchId, accountId: actor.id, action: "ticket_created", recordType: "ticket", recordId: t.id, details: `${t.number} · ${t.subject}` });
    return t;
  });
}

export function replyTicket(actorId: string, ticketId: string, message: string, status?: DemoState["tickets"][number]["status"]) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    const t = s.tickets.find((x) => x.id === ticketId);
    if (!t) throw new DemoError("NOT_FOUND");
    const allowed =
      actor.role === "admin" ||
      (actor.role === "manager" && actor.shopId === t.shopId) ||
      (actor.role === "branch" && actor.id === t.accountId);
    if (!allowed) throw new DemoError("FORBIDDEN");
    if (status && actor.role !== "admin") throw new DemoError("FORBIDDEN");
    if (message.trim()) t.replies.push({ id: uid("rep"), by: actor.id, role: actor.role, at: nowIso(), message: message.trim() });
    if (status) t.status = status;
    else if (actor.role !== "admin" && t.status === "resolved") t.status = "open";
    t.updatedAt = nowIso();
    addLog(s, { shopId: t.shopId, branchId: t.branchId, accountId: actor.id, action: "ticket_updated", recordType: "ticket", recordId: t.id, details: `${t.number}${status ? ` → ${status}` : " · reply"}` });
    return t;
  });
}

// ───────────────────────── Subscriptions & platform ─────────────────────────

export function requestRenewal(actorId: string, input: { plan: Subscription["plan"]; months: number; note: string }) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "subscription");
    const sub = s.subscriptions.find((x) => x.shopId === actor.shopId);
    if (!sub) throw new DemoError("NOT_FOUND");
    if (s.renewals.some((r) => r.shopId === actor.shopId && (r.status === "pending" || r.status === "in_review"))) throw new DemoError("RETURN_EXISTS");
    const r = { id: uid("ren"), shopId: actor.shopId!, subscriptionId: sub.id, plan: input.plan, months: input.months, note: input.note.trim(), status: "pending" as const, createdAt: nowIso() };
    s.renewals.unshift(r);
    addLog(s, { shopId: actor.shopId, branchId: null, accountId: actor.id, action: "renewal_requested", recordType: "renewal", recordId: r.id, details: `${input.plan} · ${input.months} months` });
    return r;
  });
}

export function processRenewal(actorId: string, renewalId: string, decision: "in_review" | "completed" | "rejected", adminNote: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "admin");
    const r = s.renewals.find((x) => x.id === renewalId);
    if (!r) throw new DemoError("NOT_FOUND");
    if (r.status === "completed" || r.status === "rejected") throw new DemoError("VALIDATION");
    if (decision === "rejected" && !adminNote.trim()) throw new DemoError("REASON_REQUIRED");
    r.status = decision;
    r.adminNote = adminNote.trim();
    r.processedAt = nowIso();
    if (decision === "completed") {
      const sub = s.subscriptions.find((x) => x.id === r.subscriptionId)!;
      const base = Math.max(new Date(sub.endDate).getTime(), Date.now());
      const end = new Date(base);
      end.setUTCMonth(end.getUTCMonth() + r.months);
      sub.endDate = end.toISOString();
      sub.plan = r.plan;
      sub.status = "active";
    }
    addLog(s, { shopId: r.shopId, branchId: null, accountId: actor.id, action: "renewal_processed", recordType: "renewal", recordId: r.id, details: decision });
    return r;
  });
}

export function updateSubscription(actorId: string, subId: string, patch: Partial<Pick<Subscription, "plan" | "startDate" | "endDate" | "status">>) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "admin");
    const sub = s.subscriptions.find((x) => x.id === subId);
    if (!sub) throw new DemoError("NOT_FOUND");
    if (patch.startDate && patch.endDate && patch.endDate <= patch.startDate) throw new DemoError("VALIDATION");
    Object.assign(sub, patch);
    addLog(s, { shopId: sub.shopId, branchId: null, accountId: actor.id, action: "renewal_processed", recordType: "subscription", recordId: sub.id, details: "Subscription updated" });
    return sub;
  });
}

export interface RegisterShopInput {
  nameAr: string;
  nameEn: string;
  crNumber: string;
  addressAr: string;
  addressEn: string;
  phone: string;
  managerName: string;
  managerEmail: string;
  managerPhone: string;
  plan: Subscription["plan"];
  startDate: string;
  endDate: string;
}

export function registerShop(actorId: string, input: RegisterShopInput) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "admin");
    if (s.shops.some((x) => x.crNumber.trim() === input.crNumber.trim())) throw new DemoError("VALIDATION", "cr");
    if (s.accounts.some((a) => a.email.toLowerCase() === input.managerEmail.toLowerCase())) throw new DemoError("VALIDATION", "email");
    if (input.endDate <= input.startDate) throw new DemoError("VALIDATION", "dates");
    const shopId = uid("shop");
    s.shops.push({
      id: shopId,
      name: { ar: input.nameAr || input.nameEn, en: input.nameEn || input.nameAr },
      crNumber: input.crNumber.trim(),
      address: { ar: input.addressAr || input.addressEn, en: input.addressEn || input.addressAr },
      phone: input.phone,
      email: input.managerEmail,
      status: "pending_activation",
      createdAt: nowIso(),
    });
    const token = uid("act");
    const acc: Account = {
      id: uid("acc"),
      role: "manager",
      shopId,
      branchId: null,
      branchIds: [],
      displayName: { ar: input.managerName, en: input.managerName },
      email: input.managerEmail,
      phone: input.managerPhone,
      status: "invited",
      activationToken: token,
      permissions: { inventory: true, transfers: true, sales: true, invoicePrint: true, support: true },
      createdAt: nowIso(),
    };
    s.accounts.push(acc);
    s.subscriptions.push({ id: uid("sub"), shopId, plan: input.plan, startDate: input.startDate, endDate: input.endDate, status: "pending" });
    s.settings.push({ ...structuredClone(s.settings[0]), shopId });
    s.counters.invoice[shopId] = 1000;
    addLog(s, { shopId, branchId: null, accountId: actor.id, action: "shop_registered", recordType: "shop", recordId: shopId, details: input.nameEn || input.nameAr });
    return { shopId, token, account: acc };
  });
}

// ───────────────────────── Customer display ─────────────────────────

export function createDisplaySession(actorId: string, branchId: string) {
  return mutate((s) => {
    const actor = actorIn(s, actorId);
    require(actor, "sell");
    requireBranch(actor, branchId);
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    const token = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
    for (const d of s.displaySessions) if (d.accountId === actor.id && d.branchId === branchId) d.revoked = true;
    const d = { id: uid("dsp"), token, shopId: actor.shopId!, branchId, accountId: actor.id, createdAt: nowIso(), expiresAt: new Date(Date.now() + 12 * 3600_000).toISOString(), revoked: false };
    s.displaySessions.push(d);
    return d;
  });
}

export function revokeDisplaySession(actorId: string, id: string) {
  return mutate((s) => {
    const d = s.displaySessions.find((x) => x.id === id && x.accountId === actorId);
    if (d) d.revoked = true;
  });
}

export function validDisplaySession(token: string) {
  const d = getState().displaySessions.find((x) => x.token === token);
  if (!d || d.revoked || new Date(d.expiresAt).getTime() < Date.now()) return null;
  return d;
}

export { roundDiv };
