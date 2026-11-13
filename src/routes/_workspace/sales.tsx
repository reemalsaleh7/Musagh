import { createFileRoute, Link } from "@tanstack/react-router";
import { useEffect, useMemo, useRef, useState } from "react";
import {
  AlertTriangle,
  CheckCircle2,
  Clock,
  Download,
  Eye,
  EyeOff,
  FileText,
  MonitorSmartphone,
  Plus,
  Printer,
  ScanBarcode,
  Search,
  ShieldCheck,
  Sparkles,
  Trash2,
  X,
} from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { ToggleGroup, ToggleGroupItem } from "@/components/ui/toggle-group";
import { Guard } from "@/components/app/guard";
import { Code, DateTime, DemoNote, EmptyState, ItemStatusBadge, ItemThumb, Money, Weight, useTypeLabel } from "@/components/app/primitives";
import { useI18n } from "@/lib/i18n";
import { useDemoState } from "@/lib/demo/store";
import {
  completeSale,
  createDisplaySession,
  requestDiscountApproval,
  revokeDisplaySession,
  refreshDemoRates,
  settingsFor,
} from "@/lib/demo/actions";
import { buildQuote, quoteKey, rateHealth, type Quote } from "@/lib/demo/quote";
import { DemoError } from "@/lib/demo/errors";
import { withinDiscountLimit } from "@/lib/pricing";
import { roundDiv } from "@/lib/money";
import { errorText } from "@/lib/ui-errors";
import { emptyDisplay, publishDisplay, publishSession, type DisplayPayload } from "@/lib/display-channel";
import { photoUrl } from "@/lib/item-photos";
import { DEMO_SCAN_CODE } from "@/lib/demo/seed";
import type { DemoState, GoldItem, PaymentMethod, Sale } from "@/lib/demo/types";
import type { SessionContext } from "@/lib/session";
import { cn } from "@/lib/utils";

export const Route = createFileRoute("/_workspace/sales")({
  head: () => ({
    meta: [
      { title: "Sales & Pricing · Musagh" },
      { name: "description", content: "Scan gold items, calculate prices and complete sales." },
      { property: "og:title", content: "Sales & Pricing · Musagh" },
      { property: "og:description", content: "Scan gold items, calculate prices and complete sales." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: () => <Guard cap="sell">{(ctx) => (ctx.branch ? <SalesScreen ctx={ctx} key={ctx.branch.id} /> : null)}</Guard>,
});

interface Cart {
  itemIds: string[];
  discountMode: "amount" | "percent";
  discountInput: string;
  approvalId: string | null;
  customerName: string;
  displayShared: boolean;
}
const emptyCart = (): Cart => ({ itemIds: [], discountMode: "amount", discountInput: "", approvalId: null, customerName: "", displayShared: false });

function useCart(key: string) {
  const [cart, setCart] = useState<Cart>(() => {
    try {
      const raw = window.sessionStorage.getItem(key);
      return raw ? { ...emptyCart(), ...JSON.parse(raw) } : emptyCart();
    } catch {
      return emptyCart();
    }
  });
  useEffect(() => {
    window.sessionStorage.setItem(key, JSON.stringify(cart));
  }, [key, cart]);
  return [cart, setCart] as const;
}

function parseDiscount(cart: Cart, subtotalFils: number): { fils: number; error: boolean } {
  const raw = cart.discountInput.trim();
  if (!raw) return { fils: 0, error: false };
  const n = Number(raw);
  if (!Number.isFinite(n) || n < 0) return { fils: 0, error: true };
  if (cart.discountMode === "amount") {
    if (!/^\d+(\.\d{0,3})?$/.test(raw)) return { fils: 0, error: true };
    return { fils: Math.round(n * 1000), error: false };
  }
  if (n > 100 || !/^\d+(\.\d{0,2})?$/.test(raw)) return { fils: 0, error: true };
  return { fils: roundDiv(subtotalFils * Math.round(n * 100), 10000), error: false };
}

function SalesScreen({ ctx }: { ctx: SessionContext }) {
  const i18n = useI18n();
  const { t, tx, L, fmt } = i18n;
  const s = useDemoState();
  const branch = ctx.branch!;
  const settings = settingsFor(s, ctx.shop!.id);
  const [cart, setCart] = useCart(`musagh.cart.${ctx.account.id}.${branch.id}`);
  const [focused, setFocused] = useState<GoldItem | null>(null);
  const [scanMsg, setScanMsg] = useState<{ tone: "error" | "info"; text: string } | null>(null);
  const [completed, setCompleted] = useState<Sale | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const idemRef = useRef<string>(crypto.randomUUID());

  const cartItems = cart.itemIds.map((id) => s.items.find((i) => i.id === id)).filter(Boolean) as GoldItem[];
  const baseQuote = useMemo<Quote | null>(() => {
    if (cartItems.length === 0) return null;
    try {
      return buildQuote(s.rates, settings, cartItems, 0);
    } catch {
      return null;
    }
  }, [s.rates, settings, cartItems.map((i) => i.id).join()]); // eslint-disable-line react-hooks/exhaustive-deps

  const discount = parseDiscount(cart, baseQuote?.totals.subtotalFils ?? 0);
  const discountTooHigh = !!baseQuote && discount.fils > baseQuote.totals.subtotalFils;
  const quote = useMemo<Quote | null>(() => {
    if (!baseQuote || discount.error || discountTooHigh) return baseQuote;
    try {
      return buildQuote(s.rates, settings, cartItems, discount.fils);
    } catch {
      return baseQuote;
    }
  }, [baseQuote, discount.fils, discount.error, discountTooHigh]); // eslint-disable-line react-hooks/exhaustive-deps

  const subtotal = quote?.totals.subtotalFils ?? 0;
  const overLimit = !!quote && discount.fils > 0 && !withinDiscountLimit(discount.fils, subtotal, branch.discountLimitBp);
  const key = quoteKey(branch.id, cart.itemIds, discount.fils);
  const matchingApproval = s.discountApprovals.find((d) => d.quoteKey === key && d.status !== "rejected" && d.status !== "used");
  const rejectedApproval = s.discountApprovals.find((d) => d.quoteKey === key && d.status === "rejected");
  const health = rateHealth(quote?.rateFetchedAt ?? s.rates.at(-1)?.fetchedAt ?? null, settings);
  const unavailableInCart = cartItems.filter((i) => i.status !== "available" || i.branchId !== branch.id);

  const display = s.displaySessions.find((d) => d.accountId === ctx.account.id && d.branchId === branch.id && !d.revoked && new Date(d.expiresAt).getTime() > Date.now());

  // ── scanning ──
  const lookup = (raw: string) => {
    const code = raw.trim().toUpperCase();
    if (!code) return;
    const item = s.items.find((i) => i.code.toUpperCase() === code || i.id.toUpperCase() === code);
    if (!item || item.shopId !== ctx.shop!.id) {
      setFocused(null);
      setScanMsg({ tone: "error", text: `${t("err.ITEM_NOT_FOUND")} (${code})` });
      return;
    }
    setFocused(item);
    if (cart.itemIds.includes(item.id)) {
      setScanMsg({ tone: "info", text: `${t("err.DUPLICATE_ITEM")} (${item.code})` });
      return;
    }
    if (item.status !== "available") {
      setScanMsg({ tone: "error", text: `${t("err.ITEM_NOT_AVAILABLE")} ${item.code} · ${t(`status.${item.status}`)}` });
      return;
    }
    if (item.branchId !== branch.id) {
      const b = s.branches.find((x) => x.id === item.branchId);
      setScanMsg({ tone: "error", text: `${t("err.ITEM_WRONG_BRANCH")} ${item.code} · ${L(b?.name)}` });
      return;
    }
    setScanMsg(null);
    setCart((c) => ({ ...c, itemIds: [...c.itemIds, item.id], approvalId: null }));
  };

  const sample = () => {
    const preferred = s.items.find((i) => i.code === DEMO_SCAN_CODE && i.status === "available" && i.branchId === branch.id);
    const any = s.items.find((i) => i.status === "available" && i.branchId === branch.id && !cart.itemIds.includes(i.id));
    const pick = preferred && !cart.itemIds.includes(preferred.id) ? preferred : any;
    if (!pick) return toast.info(tx("لا توجد قطع متاحة أخرى في هذا الفرع", "No other available items at this branch"));
    lookup(pick.code);
  };

  const removeItem = (id: string) => setCart((c) => ({ ...c, itemIds: c.itemIds.filter((x) => x !== id), approvalId: null }));
  const newSale = () => {
    setCart((c) => ({ ...emptyCart(), displayShared: false, customerName: "", itemIds: [], discountInput: "", discountMode: c.discountMode }));
    setFocused(null);
    setScanMsg(null);
    setCompleted(null);
    idemRef.current = crypto.randomUUID();
    if (display && cart.displayShared) publishDisplay(display.token, emptyDisplay());
  };

  // ── customer display ──
  const toPayload = (q: Quote, state: DisplayPayload["state"], invoiceNo: string | null = null): DisplayPayload => ({
    state,
    lines: q.lines.map((l) => ({
      code: l.item.code,
      photo: photoUrl(l.item.photo),
      type: l.item.type,
      description: l.item.description,
      karat: l.item.karat,
      weightMg: l.item.weightMg,
      goldFils: l.goldFils,
      makingFils: l.makingFils,
      feesFils: l.feesFils,
      discountFils: l.discountFils,
      vatFils: l.vatFils,
      totalFils: l.totalFils,
    })),
    totals: { goldFils: q.totals.goldFils, makingFils: q.totals.makingFils, feesFils: q.totals.feesFils, discountFils: q.totals.discountFils, vatFils: q.totals.vatFils, totalFils: q.totals.totalFils },
    vatRateBp: settings.tax.enabled ? settings.tax.rateBp : 0,
    rateFetchedAt: q.rateFetchedAt,
    invoiceNo,
    updatedAt: new Date().toISOString(),
  });

  // Keep an explicitly shared quote in sync with edits (items/discount) — never pushes anything unshared.
  useEffect(() => {
    if (!display || !cart.displayShared || completed) return;
    if (quote) publishDisplay(display.token, toPayload(quote, "quote"));
    else publishDisplay(display.token, emptyDisplay());
  }, [quote, cart.displayShared, display?.token]); // eslint-disable-line react-hooks/exhaustive-deps

  const share = () => {
    if (!display || !quote) return;
    setCart((c) => ({ ...c, displayShared: true }));
    publishDisplay(display.token, toPayload(quote, "quote"));
    toast.success(tx("تم عرض السعر على شاشة العميل", "Quote shown on the customer display"));
  };
  const clearDisplay = () => {
    if (!display) return;
    setCart((c) => ({ ...c, displayShared: false }));
    publishDisplay(display.token, emptyDisplay());
  };

  // ── approval + checkout ──
  const [approvalOpen, setApprovalOpen] = useState(false);
  const [approvalNote, setApprovalNote] = useState("");
  const [method, setMethod] = useState<PaymentMethod>("cash");
  const [paymentRef, setPaymentRef] = useState("");
  const [confirmOpen, setConfirmOpen] = useState(false);

  const blockers: string[] = [];
  if (cartItems.length === 0) blockers.push(t("err.EMPTY_SALE"));
  if (unavailableInCart.length) blockers.push(`${t("err.ITEM_NOT_AVAILABLE")} (${unavailableInCart.map((i) => i.code).join(", ")})`);
  if (discount.error) blockers.push(t("err.VALIDATION"));
  if (discountTooHigh) blockers.push(t("err.DISCOUNT_EXCEEDS_SUBTOTAL"));
  if (overLimit && matchingApproval?.status !== "approved") blockers.push(matchingApproval?.status === "pending" ? t("err.DISCOUNT_NEEDS_APPROVAL") : t("err.APPROVAL_MISMATCH"));
  if (health === "unavailable") blockers.push(t("err.RATE_UNAVAILABLE"));
  if (method !== "cash" && !paymentRef.trim()) blockers.push(t("err.PAYMENT_REF_REQUIRED"));

  const submit = () => {
    if (submitting) return;
    setSubmitting(true);
    try {
      const sale = completeSale({
        actorId: ctx.account.id,
        branchId: branch.id,
        itemIds: cart.itemIds,
        discountFils: discount.fils,
        paymentMethod: method,
        paymentRef,
        customerName: cart.customerName,
        idempotencyKey: idemRef.current,
        approvalId: matchingApproval?.status === "approved" ? matchingApproval.id : null,
      });
      setCompleted(sale);
      setConfirmOpen(false);
      if (display && cart.displayShared && quote) publishDisplay(display.token, { ...toPayload(quote, "completed", sale.invoiceNo) });
      setCart(emptyCart());
      setPaymentRef("");
      setFocused(null);
    } catch (e) {
      toast.error(errorText(e, i18n));
      if (e instanceof DemoError && e.code === "ITEM_NOT_AVAILABLE") setConfirmOpen(false);
    } finally {
      setSubmitting(false);
    }
  };

  const typeLabel = useTypeLabel();
  const limitText = fmt.pct(branch.discountLimitBp);
  const branchApprovals = s.discountApprovals.filter((d) => d.branchId === branch.id && (d.status === "pending" || d.status === "approved")).slice(0, 4);

  return (
    <div className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_400px]">
      {/* ── Main column ── */}
      <div className="min-w-0 space-y-4">
        <ScanBar onSubmit={lookup} onSample={sample} items={s.items.filter((i) => i.branchId === branch.id && i.status === "available" && i.shopId === ctx.shop!.id)} />
        {scanMsg && (
          <div
            role="status"
            className={cn(
              "flex items-center gap-2 rounded-lg border px-3 py-2 text-sm",
              scanMsg.tone === "error" ? "border-destructive/30 bg-danger-soft text-destructive" : "border-info/30 bg-info-soft text-info",
            )}
          >
            <AlertTriangle className="h-4 w-4 shrink-0" />
            <span className="ltr-auto">{scanMsg.text}</span>
            <button className="ms-auto" onClick={() => setScanMsg(null)} aria-label={t("common.close")}>
              <X className="h-4 w-4" />
            </button>
          </div>
        )}

        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_300px]">
          <section className="panel min-w-0" aria-label={tx("قطع البيع", "Sale items")}>
            <div className="flex items-center justify-between border-b px-4 py-3">
              <h2 className="font-semibold">
                {tx("قطع البيع", "Items in this sale")} <span className="num text-muted-foreground">({cartItems.length})</span>
              </h2>
              {cartItems.length > 0 && (
                <Button variant="ghost" size="sm" onClick={newSale}>
                  <Trash2 /> {tx("مسح البيع", "Clear sale")}
                </Button>
              )}
            </div>
            {cartItems.length === 0 ? (
              <EmptyState icon={ScanBarcode} title={tx("امسح قطعة للبدء", "Scan an item to start")}>
                {tx("استخدم قارئ الباركود أو اكتب رمز القطعة ثم اضغط Enter.", "Use the barcode scanner or type an item code and press Enter.")}
              </EmptyState>
            ) : (
              <ul className="divide-y">
                {quote?.lines.map((l) => {
                  const bad = l.item.status !== "available" || l.item.branchId !== branch.id;
                  return (
                    <li key={l.item.id} className={cn("flex items-center gap-3 px-4 py-3", bad && "bg-danger-soft/50")}>
                      <button onClick={() => setFocused(l.item)} className="shrink-0" aria-label={tx("عرض التفاصيل", "Show details")}>
                        <ItemThumb item={l.item} size={52} />
                      </button>
                      <div className="min-w-0 flex-1">
                        <div className="flex flex-wrap items-center gap-2">
                          <span className="font-medium">{L(l.item.description)}</span>
                          {bad && <ItemStatusBadge status={l.item.status} />}
                        </div>
                        <div className="mt-0.5 flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                          <Code>{l.item.code}</Code>
                          <span>{typeLabel(l.item.type)}</span>
                          <span className="font-medium text-gold">{l.item.karat}K</span>
                          <Weight mg={l.item.weightMg} />
                        </div>
                      </div>
                      <div className="text-end">
                        <Money fils={l.subtotalFils} className="font-semibold" />
                        <div className="text-xs text-muted-foreground">{tx("قبل الخصم والضريبة", "before discount & VAT")}</div>
                      </div>
                      <Button variant="ghost" size="icon-sm" onClick={() => removeItem(l.item.id)} aria-label={`${t("common.remove")} ${l.item.code}`}>
                        <X />
                      </Button>
                    </li>
                  );
                })}
              </ul>
            )}
          </section>

          <ItemDetail item={focused ?? cartItems.at(-1) ?? null} state={s} />
        </div>

        {branchApprovals.length > 0 && (
          <section className="panel">
            <div className="border-b px-4 py-3 font-semibold">{tx("طلبات الخصم لهذا الفرع", "Discount requests for this branch")}</div>
            <ul className="divide-y">
              {branchApprovals.map((d) => {
                const codes = d.itemIds.map((id) => s.items.find((i) => i.id === id)?.code).join(", ");
                const loadable = d.itemIds.every((id) => s.items.find((i) => i.id === id)?.status === "available");
                return (
                  <li key={d.id} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
                    <Badge variant={d.status === "approved" ? "success" : "warning"}>{t(`dap.${d.status}`)}</Badge>
                    <Code>{codes}</Code>
                    <span className="text-muted-foreground">
                      {t("price.discount")}: <Money fils={d.discountFils} /> ({fmt.pct(roundDiv(d.discountFils * 10000, d.subtotalFils))})
                    </span>
                    <DateTime iso={d.requestedAt} mode="relative" className="text-xs text-muted-foreground" />
                    <Button
                      variant="outline"
                      size="sm"
                      className="ms-auto"
                      disabled={!loadable}
                      onClick={() => {
                        setCart((c) => ({ ...c, itemIds: d.itemIds, discountMode: "amount", discountInput: (d.discountFils / 1000).toFixed(3), approvalId: d.id }));
                        setScanMsg(null);
                      }}
                    >
                      {tx("تحميل العرض", "Load quote")}
                    </Button>
                  </li>
                );
              })}
            </ul>
          </section>
        )}
      </div>

      {/* ── Price & checkout ── */}
      <aside className="space-y-4 xl:sticky xl:top-[72px] xl:self-start" aria-label={tx("ملخص السعر", "Price summary")}>
        <section className="panel">
          <div className="flex items-center justify-between border-b px-4 py-3">
            <h2 className="font-semibold">{tx("ملخص السعر", "Price summary")}</h2>
            <Badge variant={health === "fresh" ? "success" : health === "stale" ? "warning" : "danger"}>{t(`rate.${health}`)}</Badge>
          </div>
          <div className="px-4 py-3">
            <dl className="space-y-1.5 text-sm">
              <Row label={t("price.gold")} fils={quote?.totals.goldFils ?? 0} />
              <Row label={t("price.making")} fils={quote?.totals.makingFils ?? 0} />
              <Row label={t("price.fees")} fils={quote?.totals.feesFils ?? 0} />
              <Row label={t("price.discount")} fils={-(quote?.totals.discountFils ?? 0)} />
              <Row
                label={`${t("price.vat")} ${settings.tax.enabled ? `(${fmt.pct(settings.tax.rateBp)})` : ""}`}
                fils={quote?.totals.vatFils ?? 0}
                hint={settings.tax.base === "value_add" ? tx("على المصنعية والرسوم", "on making & fees") : tx("على كامل القيمة", "on full value")}
              />
            </dl>
            <div className="mt-3 flex items-baseline justify-between border-t pt-3">
              <span className="font-semibold">{t("price.total")}</span>
              <Money fils={quote?.totals.totalFils ?? 0} className="text-2xl font-semibold text-primary" />
            </div>
            <div className="mt-3 space-y-0.5 rounded-lg bg-muted px-3 py-2 text-xs text-muted-foreground">
              <div className="flex justify-between gap-2">
                <span>{t("rate.source")}</span>
                <span>{t("rate.demoFeed")}</span>
              </div>
              <div className="flex justify-between gap-2">
                <span>{t("rate.updated")}</span>
                <span className="num">{quote?.rateFetchedAt ? fmt.dateTime(quote.rateFetchedAt) : s.rates.at(-1) ? fmt.dateTime(s.rates.at(-1)!.fetchedAt) : "—"}</span>
              </div>
              {quote?.lines.map((l) => (
                <div key={l.item.id} className="flex justify-between gap-2">
                  <Code className="text-xs">{l.item.code}</Code>
                  <span className="num">
                    {l.item.karat}K · {fmt.amount(l.selected.karatRateFils)} {tx("د.ب/غ", "BHD/g")}
                    {l.selected.derived ? ` (${tx("محسوب من 24K", "from 24K")} × ${l.item.karat}/24)` : ""}
                  </span>
                </div>
              ))}
              {health !== "fresh" && (
                <button className="mt-1 text-primary underline-offset-2 hover:underline" onClick={() => refreshDemoRates(ctx.account.id)}>
                  {t("rate.refresh")}
                </button>
              )}
            </div>
          </div>
        </section>

        <section className="panel space-y-4 px-4 py-4">
          <div className="space-y-1.5">
            <div className="flex items-center justify-between">
              <Label htmlFor="discount">{t("price.discount")}</Label>
              <span className="text-xs text-muted-foreground">
                {tx("حد الفرع", "Branch limit")}: <span className="num">{limitText}</span>
              </span>
            </div>
            <div className="flex gap-2">
              <ToggleGroup
                type="single"
                value={cart.discountMode}
                onValueChange={(v) => v && setCart((c) => ({ ...c, discountMode: v as Cart["discountMode"], discountInput: "", approvalId: null }))}
                className="rounded-lg border bg-card p-0.5"
              >
                <ToggleGroupItem value="amount" className="h-8 px-2.5 text-xs" aria-label={tx("مبلغ", "Amount")}>
                  {tx("د.ب", "BHD")}
                </ToggleGroupItem>
                <ToggleGroupItem value="percent" className="h-8 px-2.5 text-xs" aria-label={tx("نسبة", "Percent")}>
                  %
                </ToggleGroupItem>
              </ToggleGroup>
              <Input
                id="discount"
                inputMode="decimal"
                dir="ltr"
                placeholder={cart.discountMode === "amount" ? "0.000" : "0.00"}
                value={cart.discountInput}
                onChange={(e) => setCart((c) => ({ ...c, discountInput: e.target.value.replace(",", "."), approvalId: null }))}
                className="num h-9 bg-card"
                aria-invalid={discount.error || discountTooHigh}
                disabled={cartItems.length === 0}
              />
            </div>
            {cart.discountMode === "percent" && discount.fils > 0 && (
              <p className="text-xs text-muted-foreground">
                = <Money fils={discount.fils} />
              </p>
            )}
            {(discount.error || discountTooHigh) && <p className="text-xs text-destructive">{discountTooHigh ? t("err.DISCOUNT_EXCEEDS_SUBTOTAL") : t("err.VALIDATION")}</p>}
            {overLimit && !discount.error && (
              <div className="rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-xs">
                {matchingApproval?.status === "approved" ? (
                  <span className="flex items-center gap-1.5 text-success">
                    <ShieldCheck className="h-4 w-4" /> {tx("تمت موافقة المدير على هذا الخصم لهذه القطع", "Manager approved this discount for these items")}
                  </span>
                ) : matchingApproval?.status === "pending" ? (
                  <span className="flex items-center gap-1.5 text-warning">
                    <Clock className="h-4 w-4" /> {tx("بانتظار موافقة المدير — لا يمكن إتمام البيع حتى الموافقة", "Waiting for manager approval — the sale can't be completed until approved")}
                  </span>
                ) : (
                  <div className="space-y-2">
                    <p className="text-warning">
                      {tx("الخصم يتجاوز حد الفرع ويتطلب موافقة المدير.", "This discount exceeds the branch limit and needs manager approval.")}
                      {rejectedApproval && ` ${tx("رُفض طلب سابق بنفس القيمة.", "A previous request for this amount was rejected.")}`}
                    </p>
                    <Button size="sm" variant="outline" onClick={() => setApprovalOpen(true)}>
                      {tx("طلب موافقة المدير", "Request manager approval")}
                    </Button>
                  </div>
                )}
              </div>
            )}
          </div>

          <div className="space-y-1.5">
            <Label>{tx("طريقة الدفع", "Payment method")}</Label>
            <div className="grid grid-cols-3 gap-1.5">
              {(["cash", "card", "bank_transfer"] as PaymentMethod[]).map((m) => (
                <button
                  key={m}
                  type="button"
                  onClick={() => setMethod(m)}
                  aria-pressed={method === m}
                  className={cn(
                    "h-10 rounded-lg border text-sm transition-colors",
                    method === m ? "border-primary bg-primary text-primary-foreground" : "bg-card hover:bg-secondary",
                  )}
                >
                  {t(`pay.${m}`)}
                </button>
              ))}
            </div>
          </div>
          {method !== "cash" && (
            <div className="space-y-1.5">
              <Label htmlFor="ref">{method === "card" ? tx("رقم الموافقة من جهاز البطاقة", "Card approval code from terminal") : tx("مرجع التحويل البنكي", "Bank transfer reference")}</Label>
              <Input id="ref" dir="ltr" value={paymentRef} onChange={(e) => setPaymentRef(e.target.value)} className="h-9 bg-card font-mono" />
              <p className="text-xs text-muted-foreground">{tx("يُسجّل المرجع والتأكيد فقط؛ لا يوجد ربط بجهاز الدفع.", "Only the reference and confirmation are recorded; there is no payment terminal integration.")}</p>
            </div>
          )}
          <div className="space-y-1.5">
            <Label htmlFor="cust">
              {tx("اسم العميل", "Customer name")} <span className="text-muted-foreground">({tx("اختياري", "optional")})</span>
            </Label>
            <Input id="cust" value={cart.customerName} onChange={(e) => setCart((c) => ({ ...c, customerName: e.target.value }))} className="h-9 bg-card" />
          </div>

          <Button size="lg" className="w-full" disabled={blockers.length > 0} onClick={() => setConfirmOpen(true)}>
            <CheckCircle2 /> {tx("إتمام البيع", "Complete sale")}
          </Button>
          {cartItems.length > 0 && blockers.length > 0 && (
            <ul className="space-y-1 text-xs text-muted-foreground">
              {blockers.map((b) => (
                <li key={b} className="flex gap-1.5">
                  <AlertTriangle className="mt-0.5 h-3 w-3 shrink-0 text-warning" /> {b}
                </li>
              ))}
            </ul>
          )}
        </section>

        <DisplayPanel
          ctx={ctx}
          display={display}
          shared={cart.displayShared}
          canShare={!!quote && cartItems.length > 0}
          onShare={share}
          onClear={clearDisplay}
        />
      </aside>

      {/* Approval request */}
      <Dialog open={approvalOpen} onOpenChange={setApprovalOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{tx("طلب موافقة على الخصم", "Request discount approval")}</DialogTitle>
            <DialogDescription>
              {tx("ترتبط الموافقة بهذه القطع وقيمة الخصم تحديدًا. أي تغيير يتطلب موافقة جديدة.", "Approval is bound to these exact items and discount. Any change needs a new approval.")}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-2 text-sm">
            <div className="flex justify-between">
              <span className="text-muted-foreground">{t("price.subtotal")}</span>
              <Money fils={subtotal} />
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">{t("price.discount")}</span>
              <span>
                <Money fils={discount.fils} /> <span className="num text-muted-foreground">({subtotal ? fmt.pct(roundDiv(discount.fils * 10000, subtotal)) : "—"})</span>
              </span>
            </div>
            <Label htmlFor="apnote">{t("common.note")}</Label>
            <Textarea id="apnote" value={approvalNote} onChange={(e) => setApprovalNote(e.target.value)} placeholder={tx("مثال: عميل دائم يشتري طقمًا", "e.g. Returning customer buying a set")} />
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setApprovalOpen(false)}>
              {t("common.cancel")}
            </Button>
            <Button
              onClick={() => {
                try {
                  requestDiscountApproval({ actorId: ctx.account.id, branchId: branch.id, itemIds: cart.itemIds, discountFils: discount.fils, note: approvalNote });
                  toast.success(tx("أُرسل الطلب إلى المدير", "Request sent to the manager"));
                  setApprovalOpen(false);
                  setApprovalNote("");
                } catch (e) {
                  toast.error(errorText(e, i18n));
                }
              }}
            >
              {tx("إرسال الطلب", "Send request")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Confirm sale */}
      <Dialog open={confirmOpen} onOpenChange={(o) => !submitting && setConfirmOpen(o)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{tx("تأكيد البيع", "Confirm sale")}</DialogTitle>
            <DialogDescription>
              {tx("سيتم حفظ البيع وإصدار الفاتورة وتحويل القطع إلى «مباع» معًا.", "The sale, invoice and item status change to Sold are saved together.")}
            </DialogDescription>
          </DialogHeader>
          <div className="space-y-1.5 text-sm">
            <div className="flex justify-between">
              <span className="text-muted-foreground">{tx("عدد القطع", "Items")}</span>
              <span className="num">{cartItems.length}</span>
            </div>
            <div className="flex justify-between">
              <span className="text-muted-foreground">{tx("طريقة الدفع", "Payment")}</span>
              <span>
                {t(`pay.${method}`)} {paymentRef && <Code>· {paymentRef}</Code>}
              </span>
            </div>
            <div className="flex justify-between border-t pt-2 text-base font-semibold">
              <span>{t("price.total")}</span>
              <Money fils={quote?.totals.totalFils ?? 0} />
            </div>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setConfirmOpen(false)} disabled={submitting}>
              {t("common.cancel")}
            </Button>
            <Button onClick={submit} disabled={submitting || blockers.length > 0}>
              {submitting ? t("common.loading") : tx("تأكيد وإصدار الفاتورة", "Confirm & issue invoice")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Success */}
      <Dialog open={!!completed} onOpenChange={(o) => !o && newSale()}>
        <DialogContent>
          {completed && (
            <>
              <div className="flex flex-col items-center gap-2 pt-2 text-center">
                <span className="flex h-12 w-12 items-center justify-center rounded-full bg-success-soft text-success">
                  <CheckCircle2 className="h-6 w-6" />
                </span>
                <DialogTitle>{tx("تم إتمام البيع", "Sale completed")}</DialogTitle>
                <DialogDescription>
                  {tx("رقم الفاتورة", "Invoice")} <Code>{completed.invoiceNo}</Code> · <Money fils={completed.totals.totalFils} />
                </DialogDescription>
              </div>
              <div className="grid grid-cols-2 gap-2 pt-2">
                <Button variant="outline" asChild>
                  <Link to="/invoices/$saleId" params={{ saleId: completed.id }} search={{ action: undefined }}>
                    <FileText /> {tx("عرض الفاتورة", "View invoice")}
                  </Link>
                </Button>
                <Button variant="outline" asChild disabled={!ctx.account.permissions.invoicePrint}>
                  <Link to="/invoices/$saleId" params={{ saleId: completed.id }} search={{ action: "print" }}>
                    <Printer /> {t("common.print")}
                  </Link>
                </Button>
                <Button variant="outline" asChild>
                  <Link to="/invoices/$saleId" params={{ saleId: completed.id }} search={{ action: "pdf" }}>
                    <Download /> {t("common.downloadPdf")}
                  </Link>
                </Button>
                <Button onClick={newSale}>
                  <Plus /> {tx("بيع جديد", "New sale")}
                </Button>
              </div>
            </>
          )}
        </DialogContent>
      </Dialog>
    </div>
  );
}

function Row({ label, fils, hint }: { label: string; fils: number; hint?: string }) {
  return (
    <div className="flex items-baseline justify-between gap-2">
      <dt className="text-muted-foreground">
        {label}
        {hint && <span className="ms-1 text-xs opacity-75">· {hint}</span>}
      </dt>
      <dd>
        <Money fils={fils} className={cn(fils < 0 && "text-success")} />
      </dd>
    </div>
  );
}

function ScanBar({ onSubmit, onSample, items }: { onSubmit: (code: string) => void; onSample: () => void; items: GoldItem[] }) {
  const { tx, L } = useI18n();
  const typeLabel = useTypeLabel();
  const [value, setValue] = useState("");
  const [query, setQuery] = useState("");
  const [searchOpen, setSearchOpen] = useState(false);
  const ref = useRef<HTMLInputElement>(null);

  useEffect(() => {
    ref.current?.focus();
    // USB scanners type like a keyboard: route stray keystrokes to the scan field
    // without stealing focus from other inputs, buttons with focus, or open dialogs.
    const onKey = (e: KeyboardEvent) => {
      const target = e.target as HTMLElement;
      if (e.ctrlKey || e.metaKey || e.altKey || e.key.length !== 1) return;
      if (target.closest("input, textarea, select, [contenteditable], [role=dialog], [role=listbox], [role=menu]")) return;
      if (document.querySelector("[role=dialog]")) return;
      ref.current?.focus();
    };
    document.addEventListener("keydown", onKey);
    return () => document.removeEventListener("keydown", onKey);
  }, []);

  const results = query.trim()
    ? items
        .filter((i) => {
          const q = query.trim().toLowerCase();
          return i.code.toLowerCase().includes(q) || i.description.en.toLowerCase().includes(q) || i.description.ar.includes(q) || typeLabel(i.type).toLowerCase().includes(q) || `${i.karat}k`.includes(q);
        })
        .slice(0, 8)
    : [];

  return (
    <section className="panel p-4">
      <form
        onSubmit={(e) => {
          e.preventDefault();
          onSubmit(value);
          setValue("");
        }}
        className="flex flex-col gap-3 sm:flex-row"
      >
        <div className="relative flex-1">
          <Label htmlFor="scan" className="mb-1.5 block text-sm font-medium">
            {tx("امسح الباركود أو أدخل رمز القطعة", "Scan barcode or enter item code")}
          </Label>
          <ScanBarcode className="pointer-events-none absolute start-3 top-[42px] h-5 w-5 text-gold" aria-hidden />
          <Input
            id="scan"
            ref={ref}
            dir="ltr"
            autoComplete="off"
            spellCheck={false}
            value={value}
            onChange={(e) => setValue(e.target.value)}
            placeholder="MS-10003"
            className="h-12 bg-card ps-11 font-mono text-lg tracking-wide"
          />
        </div>
        <div className="flex items-end gap-2">
          <Button type="submit" size="lg" className="flex-1 sm:flex-none">
            {tx("بحث", "Look up")}
          </Button>
          <Button type="button" size="lg" variant="outline" onClick={() => setSearchOpen((v) => !v)} aria-expanded={searchOpen}>
            <Search /> <span className="hidden md:inline">{tx("بحث يدوي", "Manual search")}</span>
          </Button>
          <Button type="button" size="lg" variant="gold" onClick={onSample}>
            <Sparkles /> <span className="hidden md:inline">{tx("مسح قطعة تجريبية", "Scan demo item")}</span>
          </Button>
        </div>
      </form>
      {searchOpen && (
        <div className="mt-3 border-t pt-3">
          <Input
            autoFocus
            value={query}
            onChange={(e) => setQuery(e.target.value)}
            placeholder={tx("ابحث بالرمز أو الوصف أو النوع أو العيار", "Search by code, description, type or karat")}
            className="h-10 bg-card"
            aria-label={tx("بحث يدوي", "Manual search")}
          />
          {query && (
            <ul className="mt-2 max-h-64 divide-y overflow-auto rounded-lg border">
              {results.length === 0 && <li className="px-3 py-3 text-sm text-muted-foreground">{tx("لا توجد قطع متاحة مطابقة في هذا الفرع", "No matching available items at this branch")}</li>}
              {results.map((i) => (
                <li key={i.id}>
                  <button
                    type="button"
                    className="flex w-full items-center gap-3 px-3 py-2 text-start hover:bg-secondary"
                    onClick={() => {
                      onSubmit(i.code);
                      setQuery("");
                      setSearchOpen(false);
                      ref.current?.focus();
                    }}
                  >
                    <ItemThumb item={i} size={36} />
                    <span className="flex-1 text-sm">{L(i.description)}</span>
                    <Code className="text-xs text-muted-foreground">{i.code}</Code>
                    <span className="text-xs font-medium text-gold">{i.karat}K</span>
                    <Weight mg={i.weightMg} className="text-xs" />
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </section>
  );
}

function ItemDetail({ item, state }: { item: GoldItem | null; state: DemoState }) {
  const { t, tx, L } = useI18n();
  const typeLabel = useTypeLabel();
  if (!item)
    return (
      <section className="panel hidden lg:block">
        <EmptyState icon={Eye} title={tx("تفاصيل القطعة", "Item details")}>
          {tx("تظهر هنا صورة القطعة وتفاصيلها بعد المسح.", "The item's photo and details appear here after scanning.")}
        </EmptyState>
      </section>
    );
  const branch = state.branches.find((b) => b.id === item.branchId);
  const url = photoUrl(item.photo);
  return (
    <section className="panel overflow-hidden" aria-label={tx("تفاصيل القطعة", "Item details")}>
      <div className="aspect-square w-full bg-gold-soft">
        {url ? <img src={url} alt={L(item.description)} className="h-full w-full object-cover" /> : <div className="flex h-full items-center justify-center"><ItemThumb item={item} size={96} className="border-0" /></div>}
      </div>
      <div className="space-y-1 px-4 py-3 text-sm">
        <div className="flex items-start justify-between gap-2">
          <div className="font-medium">{L(item.description)}</div>
          <ItemStatusBadge status={item.status} />
        </div>
        <dl className="grid grid-cols-2 gap-x-3 gap-y-1 pt-1 text-xs">
          <dt className="text-muted-foreground">{t("item.code")}</dt>
          <dd className="text-end">
            <Code>{item.code}</Code>
          </dd>
          <dt className="text-muted-foreground">{t("item.type")}</dt>
          <dd className="text-end">{typeLabel(item.type)}</dd>
          <dt className="text-muted-foreground">{t("item.karat")}</dt>
          <dd className="text-end font-medium text-gold">{item.karat}K</dd>
          <dt className="text-muted-foreground">{t("item.weight")}</dt>
          <dd className="text-end">
            <Weight mg={item.weightMg} />
          </dd>
          <dt className="text-muted-foreground">{t("common.branch")}</dt>
          <dd className="text-end">{L(branch?.name)}</dd>
          <dt className="text-muted-foreground">{t("item.making")}</dt>
          <dd className="text-end">{t(`basis.${item.makingBasis}`)}</dd>
        </dl>
      </div>
    </section>
  );
}

function DisplayPanel({
  ctx,
  display,
  shared,
  canShare,
  onShare,
  onClear,
}: {
  ctx: SessionContext;
  display: DemoState["displaySessions"][number] | undefined;
  shared: boolean;
  canShare: boolean;
  onShare: () => void;
  onClear: () => void;
}) {
  const { tx, L, fmt } = useI18n();
  const [open, setOpen] = useState(false);
  const url = display ? `${window.location.origin}/display?token=${display.token}` : "";

  useEffect(() => {
    if (display && ctx.shop && ctx.branch)
      publishSession({ token: display.token, expiresAt: display.expiresAt, revoked: display.revoked, shopName: ctx.shop.name, branchName: ctx.branch.name });
  }, [display?.token]); // eslint-disable-line react-hooks/exhaustive-deps

  return (
    <section className="panel px-4 py-3">
      <div className="flex items-center justify-between gap-2">
        <div className="flex items-center gap-2">
          <MonitorSmartphone className="h-4 w-4 text-gold" />
          <span className="text-sm font-medium">{tx("شاشة العميل", "Customer display")}</span>
          {display ? <Badge variant="success">{tx("متصلة", "Paired")}</Badge> : <Badge variant="neutral">{tx("غير متصلة", "Not paired")}</Badge>}
        </div>
        <Button variant="ghost" size="sm" onClick={() => setOpen(true)}>
          {display ? tx("إدارة", "Manage") : tx("إعداد", "Set up")}
        </Button>
      </div>
      {display && (
        <div className="mt-3 flex gap-2">
          <Button size="sm" variant={shared ? "outline" : "default"} className="flex-1" disabled={!canShare} onClick={onShare}>
            <Eye /> {shared ? tx("محدّث على الشاشة", "Showing on display") : tx("عرض السعر للعميل", "Show quote to customer")}
          </Button>
          <Button size="sm" variant="outline" onClick={onClear} disabled={!shared}>
            <EyeOff /> {tx("مسح", "Clear")}
          </Button>
        </div>
      )}
      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{tx("شاشة العميل", "Customer display")}</DialogTitle>
            <DialogDescription>
              {tx("تعرض الشاشة فقط ما تختار مشاركته من عرض السعر، دون التكاليف أو المخزون أو بيانات عملاء آخرين.", "The display shows only the quote you choose to share — never costs, stock or other customers' details.")}
            </DialogDescription>
          </DialogHeader>
          {display ? (
            <div className="space-y-3 text-sm">
              <div className="rounded-lg bg-muted p-3">
                <div className="text-xs text-muted-foreground">{tx("رابط الجلسة", "Session link")}</div>
                <div className="ltr mt-1 break-all font-mono text-xs">{url}</div>
                <div className="mt-2 text-xs text-muted-foreground">
                  {L(ctx.branch?.name)} · {tx("تنتهي", "Expires")} <span className="num">{fmt.dateTime(display.expiresAt)}</span>
                </div>
              </div>
              <div className="flex flex-wrap gap-2">
                <Button asChild>
                  <a href={url} target="_blank" rel="noreferrer">
                    <MonitorSmartphone /> {tx("فتح على هذا الجهاز", "Open on this device")}
                  </a>
                </Button>
                <Button
                  variant="outline"
                  onClick={() => {
                    navigator.clipboard?.writeText(url);
                    toast.success(tx("تم نسخ الرابط", "Link copied"));
                  }}
                >
                  {tx("نسخ الرابط", "Copy link")}
                </Button>
                <Button
                  variant="outline"
                  className="text-destructive"
                  onClick={() => {
                    publishSession({ token: display.token, expiresAt: display.expiresAt, revoked: true, shopName: ctx.shop!.name, branchName: ctx.branch!.name });
                    publishDisplay(display.token, emptyDisplay());
                    revokeDisplaySession(ctx.account.id, display.id);
                    setOpen(false);
                  }}
                >
                  {tx("إلغاء الجلسة", "Revoke session")}
                </Button>
              </div>
            </div>
          ) : (
            <Button
              onClick={() => {
                createDisplaySession(ctx.account.id, ctx.branch!.id);
              }}
            >
              {tx("بدء جلسة عرض جديدة", "Start a display session")}
            </Button>
          )}
          <DemoNote>
            {tx(
              "في هذه النسخة التجريبية تعمل المزامنة بين نوافذ وتبويبات المتصفح نفسه. ربط جهاز آخر (مثل iPad) يتطلب تفعيل خدمة المزامنة اللحظية عبر الخادم.",
              "In this demo, sync works between windows and tabs of the same browser. Pairing a separate device (e.g. an iPad) requires enabling server-side realtime sync.",
            )}
          </DemoNote>
        </DialogContent>
      </Dialog>
    </section>
  );
}
