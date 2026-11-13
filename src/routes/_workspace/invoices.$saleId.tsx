import { createFileRoute, Link } from "@tanstack/react-router";
import { useEffect, useRef, useState } from "react";
import { ArrowRight, Download, Printer, Undo2 } from "lucide-react";
import { Field } from "@/components/app/bits";
import { Logo } from "@/components/app/Logo";
import { Code, DateTime, EmptyState, Money, StatusBadge, Weight, useTypeLabel } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Textarea } from "@/components/ui/textarea";
import { logBlockedReturn, requestReturn, returnEligibility } from "@/lib/demo/actions";
import { DemoError } from "@/lib/demo/errors";
import { useDemoState } from "@/lib/demo/store";
import type { SaleLine } from "@/lib/demo/types";
import { useI18n } from "@/lib/i18n";
import type { DictKey } from "@/lib/i18n/dict";
import { pageHead } from "@/lib/head";
import { elementToPdf } from "@/lib/pdf";
import { can, useSession } from "@/lib/session";
import { attempt, errorText } from "@/lib/ui-errors";
import { toast } from "sonner";

export const Route = createFileRoute("/_workspace/invoices/$saleId")({
  validateSearch: (s: Record<string, unknown>): { action: "print" | "pdf" | undefined } => ({
    action: s.action === "print" || s.action === "pdf" ? s.action : undefined,
  }),
  head: () => pageHead("Invoice", "Gold sale tax invoice with price breakdown in BHD."),
  component: InvoicePage,
});

function InvoicePage() {
  const { saleId } = Route.useParams();
  const { action } = Route.useSearch();
  const ctx = useSession();
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, L, t, fmt } = i18n;
  const typeLabel = useTypeLabel();
  const ref = useRef<HTMLDivElement>(null);
  const done = useRef(false);
  const [retLine, setRetLine] = useState<SaleLine | null>(null);
  const [reason, setReason] = useState("");
  const sale = s.sales.find((x) => x.id === saleId);
  const allowed = !!ctx && !!sale && ctx.branches.some((b) => b.id === sale.branchId);

  const pdf = async () => {
    if (!ref.current || !sale) return;
    try { await elementToPdf(ref.current, `${sale.invoiceNo}.pdf`); } catch (e) { toast.error(errorText(e, i18n)); }
  };
  useEffect(() => {
    if (!allowed || done.current || !action) return;
    done.current = true;
    const id = setTimeout(() => (action === "print" ? window.print() : pdf()), 400);
    return () => clearTimeout(id);
  }, [allowed, action]);

  if (!ctx) return null;
  if (!sale || !allowed) return <div className="panel"><EmptyState title={t("err.NOT_FOUND")} /></div>;
  const canPrint = can(ctx.account, "invoicePrint") || ctx.account.role === "manager";
  const canReturn = can(ctx.account, "sell");

  const submitReturn = () => {
    if (!retLine) return;
    const r = attempt(i18n, () => requestReturn(ctx.account.id, sale.id, retLine.id, reason), tx("أُرسل طلب الإرجاع للموافقة", "Return request sent for approval"));
    if (r) setRetLine(null);
  };

  return (
    <div>
      <div className="no-print mb-4 flex flex-wrap items-center justify-between gap-2">
        <Button asChild variant="ghost" size="sm"><Link to="/invoices"><ArrowRight className="ltr:rotate-180" /> {t("nav.invoices")}</Link></Button>
        {canPrint && (
          <div className="flex gap-2">
            <Button variant="outline" onClick={() => window.print()}><Printer /> {t("common.print")}</Button>
            <Button variant="outline" onClick={pdf}><Download /> {t("common.downloadPdf")}</Button>
          </div>
        )}
      </div>

      <div ref={ref} className="print-area mx-auto max-w-3xl rounded-lg border bg-card p-6 text-sm text-foreground sm:p-8">
        <div className="flex flex-wrap items-start justify-between gap-4 border-b pb-4">
          <div>
            <Logo tone="burgundy" className="h-8" />
            <div className="mt-2 font-semibold">{L(sale.shopSnapshot.name)}</div>
            <div className="text-xs text-muted-foreground">{L(sale.branchSnapshot.name)} · {L(sale.branchSnapshot.address)}</div>
            <div className="text-xs text-muted-foreground">{tx("س.ت", "CR")} <span className="num">{sale.shopSnapshot.crNumber}</span> · <span className="ltr num">{sale.branchSnapshot.phone}</span></div>
          </div>
          <div className="text-end">
            <div className="text-base font-semibold">{tx("فاتورة ضريبية", "Tax invoice")}</div>
            <div className="num">{sale.invoiceNo}</div>
            <DateTime iso={sale.createdAt} className="text-xs text-muted-foreground" />
          </div>
        </div>
        <div className="grid grid-cols-2 gap-2 border-b py-3 text-xs">
          <div>{tx("العميل", "Customer")}: <span className="font-medium">{sale.customerName || tx("عميل نقدي", "Walk-in")}</span></div>
          <div className="text-end">{tx("البائع", "Seller")}: {L(sale.accountSnapshot)}</div>
          <div>{tx("الدفع", "Payment")}: {t(`pay.${sale.paymentMethod}` as DictKey)} {sale.paymentRef && <span className="num">({sale.paymentRef})</span>}</div>
        </div>
        <div className="overflow-x-auto">
          <table className="mt-3 w-full text-xs">
            <thead className="border-b text-muted-foreground">
              <tr className="[&_th]:px-1.5 [&_th]:py-2 [&_th]:text-start [&_th]:font-medium">
                <th>{t("item.code")}</th><th>{t("item.description")}</th><th>{t("item.karat")}</th><th>{t("item.weight")}</th><th>{t("price.rate")}</th><th>{t("price.gold")}</th><th>{t("price.making")}</th><th>{t("price.discount")}</th><th>{t("price.vat")}</th><th>{t("price.total")}</th><th className="no-print" />
              </tr>
            </thead>
            <tbody className="divide-y [&_td]:px-1.5 [&_td]:py-2">
              {sale.lines.map((l) => {
                const ret = s.returns.find((r) => r.lineId === l.id && r.status !== "rejected");
                return (
                  <tr key={l.id}>
                    <td><Code className="text-xs">{l.itemCode}</Code></td>
                    <td>{L(l.description)}<div className="text-muted-foreground">{typeLabel(l.type)}</div></td>
                    <td className="num">{l.karat}K</td>
                    <td><Weight mg={l.weightMg} /></td>
                    <td><Money fils={l.karatRateFils} plain /></td>
                    <td><Money fils={l.goldFils} plain /></td>
                    <td><Money fils={l.makingFils + l.feesFils} plain /></td>
                    <td><Money fils={l.discountFils} plain /></td>
                    <td><Money fils={l.vatFils} plain /></td>
                    <td className="font-medium"><Money fils={l.totalFils} plain /></td>
                    <td className="no-print">
                      {ret ? <StatusBadge status={ret.status} prefix="ret" /> : canReturn && (
                        <Button size="sm" variant="ghost" onClick={() => {
                          const el = returnEligibility(s, sale, l.id);
                          if (el.expired) { logBlockedReturn(ctx.account.id, sale.id, l.itemCode); toast.error(errorText(new DemoError("RETURN_WINDOW_EXPIRED"), i18n)); return; }
                          setReason(""); setRetLine(l);
                        }}><Undo2 /> {tx("إرجاع", "Return")}</Button>
                      )}
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
        <div className="ms-auto mt-4 max-w-xs space-y-1 border-t pt-3">
          {([["price.gold", sale.totals.goldFils], ["price.making", sale.totals.makingFils], ["price.fees", sale.totals.feesFils], ["price.discount", -sale.totals.discountFils], ["price.vat", sale.totals.vatFils]] as const).map(([k, v]) => (
            <div key={k} className="flex justify-between"><span className="text-muted-foreground">{t(k as DictKey)}{k === "price.vat" && sale.tax.enabled ? ` (${fmt.pct(sale.tax.rateBp)})` : ""}</span><Money fils={v} /></div>
          ))}
          <div className="flex justify-between border-t pt-2 text-base font-semibold"><span>{t("price.total")}</span><Money fils={sale.totals.totalFils} /></div>
        </div>
        <p className="mt-6 text-center text-[11px] text-muted-foreground">
          {tx(`سعر الذهب محسوب من سعر عيار 24 × العيار ÷ 24 وقت البيع. الإرجاع خلال ${72} ساعة من تاريخ الفاتورة.`, "Gold priced from the 24K rate × karat ÷ 24 at time of sale. Returns accepted within 72 hours of the invoice.")}
        </p>
      </div>

      <Dialog open={!!retLine} onOpenChange={(o) => !o && setRetLine(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{tx("طلب إرجاع", "Request a return")} · {retLine?.itemCode}</DialogTitle>
            <DialogDescription>{retLine && `${tx("المتبقي من مهلة الإرجاع", "Time left in return window")}: ${returnEligibility(s, sale, retLine.id).hoursLeft} ${tx("ساعة", "h")}`}</DialogDescription>
          </DialogHeader>
          <Field label={t("common.reason")}><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <DialogFooter><Button disabled={!reason.trim()} onClick={submitReturn}>{tx("إرسال الطلب", "Submit request")}</Button></DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
