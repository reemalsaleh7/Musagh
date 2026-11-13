import type { Fils } from "../money";
import type { Karat, MakingBasis, QuoteTotals, TaxConfig } from "../pricing";

export type Role = "manager" | "branch" | "admin";
export type ItemType = "ring" | "bracelet" | "necklace" | "earrings";
export type ItemStatus = "available" | "sold" | "in_transit" | "pending_inspection";
export type PaymentMethod = "cash" | "card" | "bank_transfer";

export interface Bilingual {
  ar: string;
  en: string;
}

export interface Shop {
  id: string;
  name: Bilingual;
  crNumber: string;
  address: Bilingual;
  phone: string;
  email: string;
  status: "active" | "pending_activation" | "suspended";
  createdAt: string;
}

export interface Branch {
  id: string;
  shopId: string;
  name: Bilingual;
  address: Bilingual;
  phone: string;
  discountLimitBp: number;
  active: boolean;
}

export interface Permissions {
  inventory: boolean;
  transfers: boolean;
  sales: boolean;
  invoicePrint: boolean;
  support: boolean;
}

export interface Account {
  id: string;
  role: Role;
  shopId: string | null;
  branchId: string | null;
  /** Branches a manager may act on (managers only). */
  branchIds?: string[];
  displayName: Bilingual;
  email: string;
  phone?: string;
  status: "active" | "invited" | "disabled";
  permissions: Permissions;
  activationToken?: string;
  createdAt: string;
}

export interface Subscription {
  id: string;
  shopId: string;
  plan: "basic" | "professional" | "enterprise";
  startDate: string;
  endDate: string;
  status: "active" | "expiring" | "expired" | "pending";
}

export interface RenewalRequest {
  id: string;
  shopId: string;
  subscriptionId: string;
  plan: Subscription["plan"];
  months: number;
  note: string;
  status: "pending" | "in_review" | "completed" | "rejected";
  createdAt: string;
  processedAt?: string;
  adminNote?: string;
}

export interface GoldItem {
  id: string;
  code: string; // barcode value (Code 128)
  shopId: string;
  branchId: string;
  type: ItemType;
  description: Bilingual;
  photo: string | null;
  karat: Karat;
  weightMg: number;
  supplier: string;
  costFils: Fils;
  makingBasis: MakingBasis;
  makingValue: number;
  feesFils: Fils;
  status: ItemStatus;
  createdAt: string;
  createdBy: string;
}

export interface GoldRate {
  id: string;
  karat: Karat;
  currency: "BHD";
  unit: "g";
  pricePerUnitFils: Fils;
  source: string;
  fetchedAt: string;
  isDemo: boolean;
}

export interface SaleLine {
  id: string;
  itemId: string;
  itemCode: string;
  type: ItemType;
  description: Bilingual;
  karat: Karat;
  weightMg: number;
  rateId: string;
  rateSource: string;
  rateFetchedAt: string;
  karatRateFils: Fils;
  rateDerived: boolean;
  makingBasis: MakingBasis;
  makingValue: number;
  goldFils: Fils;
  makingFils: Fils;
  feesFils: Fils;
  subtotalFils: Fils;
  discountFils: Fils;
  taxableFils: Fils;
  vatFils: Fils;
  totalFils: Fils;
  costFils: Fils;
}

export interface Sale {
  id: string;
  invoiceNo: string;
  shopId: string;
  branchId: string;
  accountId: string;
  createdAt: string;
  paymentMethod: PaymentMethod;
  paymentRef: string;
  paymentConfirmed: boolean;
  customerName: string;
  lines: SaleLine[];
  totals: QuoteTotals;
  tax: TaxConfig;
  discountApprovalId: string | null;
  idempotencyKey: string;
  shopSnapshot: { name: Bilingual; crNumber: string; address: Bilingual; phone: string; email: string };
  branchSnapshot: { name: Bilingual; address: Bilingual; phone: string };
  accountSnapshot: Bilingual;
}

export interface Transfer {
  id: string;
  shopId: string;
  itemId: string;
  fromBranchId: string;
  toBranchId: string;
  status: "in_transit" | "received" | "issue_reported" | "resolved";
  note: string;
  dispatchedBy: string;
  dispatchedAt: string;
  receivedBy?: string;
  receivedAt?: string;
  issue?: { reason: string; by: string; at: string };
  resolution?: { outcome: "returned_to_source" | "received"; note: string; by: string; at: string };
}

export interface ReturnRequest {
  id: string;
  shopId: string;
  saleId: string;
  lineId: string;
  itemId: string;
  branchId: string;
  reason: string;
  status: "pending" | "approved" | "rejected" | "refunded";
  requestedBy: string;
  requestedAt: string;
  paidFils: Fils;
  decision?: { by: string; at: string; reason: string };
  refund?: {
    amountFils: Fils;
    method: PaymentMethod;
    condition: "good" | "damaged" | "needs_inspection";
    restock: boolean;
    by: string;
    at: string;
  };
}

export interface DiscountApproval {
  id: string;
  shopId: string;
  branchId: string;
  requestedBy: string;
  requestedAt: string;
  itemIds: string[];
  discountFils: Fils;
  subtotalFils: Fils;
  quoteKey: string;
  note: string;
  status: "pending" | "approved" | "rejected" | "used";
  decision?: { by: string; at: string; reason: string };
  usedBySaleId?: string;
}

export interface SupportReply {
  id: string;
  by: string;
  role: Role;
  at: string;
  message: string;
}

export interface SupportTicket {
  id: string;
  number: string;
  shopId: string;
  branchId: string | null;
  accountId: string;
  subject: string;
  description: string;
  screenshots: string[];
  status: "open" | "in_progress" | "resolved" | "closed";
  createdAt: string;
  updatedAt: string;
  replies: SupportReply[];
}

export interface ActivityLog {
  id: string;
  at: string;
  shopId: string | null;
  branchId: string | null;
  accountId: string;
  action:
    | "item_registered"
    | "item_dispatched"
    | "item_received"
    | "transfer_issue"
    | "transfer_resolved"
    | "sale_completed"
    | "discount_requested"
    | "discount_decided"
    | "return_requested"
    | "return_blocked"
    | "return_decided"
    | "refund_completed"
    | "settings_changed"
    | "branch_changed"
    | "account_changed"
    | "ticket_created"
    | "ticket_updated"
    | "renewal_requested"
    | "renewal_processed"
    | "shop_registered"
    | "rate_refreshed"
    | "label_printed";
  recordType: string;
  recordId: string;
  details: string;
}

export interface ShopSettings {
  shopId: string;
  makingDefault: { basis: MakingBasis; value: number };
  feesDefaultFils: Fils;
  tax: TaxConfig;
  currency: "BHD";
  rounding: "half_up_fils";
  rateRefreshMinutes: number;
  rateMaxAgeHours: number;
  returnWindowHours: number;
  rateProvider: "demo";
}

export interface DisplaySession {
  id: string;
  token: string;
  shopId: string;
  branchId: string;
  accountId: string;
  createdAt: string;
  expiresAt: string;
  revoked: boolean;
}

export interface GoldForecast {
  id: string;
  generatedAt: string;
  karat: Karat;
  currency: "BHD";
  horizon: "day" | "week";
  method: string;
  isDemo: boolean;
  points: { date: string; valueFils: Fils; lowFils: Fils; highFils: Fils }[];
}

export interface DemoState {
  version: number;
  rev: number;
  seededAt: string;
  shops: Shop[];
  branches: Branch[];
  accounts: Account[];
  subscriptions: Subscription[];
  renewals: RenewalRequest[];
  items: GoldItem[];
  rates: GoldRate[];
  sales: Sale[];
  transfers: Transfer[];
  returns: ReturnRequest[];
  discountApprovals: DiscountApproval[];
  tickets: SupportTicket[];
  activity: ActivityLog[];
  settings: ShopSettings[];
  displaySessions: DisplaySession[];
  forecasts: GoldForecast[];
  counters: { invoice: Record<string, number>; item: number; ticket: number };
}
