import { createFileRoute, Link } from "@tanstack/react-router";
import { useState } from "react";
import { DataTable, Field, NativeSelect } from "@/components/app/bits";
import { Code, DateTime, EmptyState, Money, PageHeader, StatusBadge } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import { Switch } from "@/components/ui/switch";
import { completeRefund, decideDiscount, decideReturn } from "@/lib/demo/actions";
import { useDemoState } from "@/lib/demo/store";
import type { ReturnRequest } from "@/lib/demo/types";
import { useI18n } from "@/lib/i18n";
import { pageHead } from "@/lib/head";
import { can, useSession, type SessionContext } from "@/lib/session";
import { attempt } from "@/lib/ui-errors";

export const Route = createFileRoute("/_workspace/returns")({
  head: () => pageHead("Returns & approvals", "Handle 72-hour returns, refunds and discount approvals."),
  component: () => {
    const ctx = useSession();
    return ctx ? <Returns ctx={ctx} /> : null;
  },
});

type Decision = { kind: "return" | "discount"; id: string; approve: boolean };

function Returns({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, L, t } = i18n;
  const approver = can(ctx.account, "approve");
  const [dec, setDec] = useState<Decision | null>(null);
  const [reason, setReason] = useState("");
  const [refund, setRefund] = useState<ReturnRequest | null>(null);
  const [cond, setCond] = useState<"good" | "damaged" | "needs_inspection">("good");
  const [restock, setRestock] = useState(true);
  const ids = ctx.branches.map((b) => b.id);
  const returns = s.returns.filter((r) => ids.includes(r.branchId)).sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
  const discounts = s.discountApprovals.filter((d) => ids.includes(d.branchId)).sort((a, b) => b.requestedAt.localeCompare(a.requestedAt));
  const who = (id: string) => L(s.accounts.find((a) => a.id === id)?.displayName);
  const bName = (id: string) => L(s.branches.find((b) => b.id === id)?.name);

  const confirm = () => {
    if (!dec) return;
    const ok = attempt(i18n, () => (dec.kind === "return" ? decideReturn(ctx.account.id, dec.id, dec.approve, reason) : decideDiscount(ctx.account.id, dec.id, dec.approve, reason)), t("common.saved"));
    if (ok) setDec(null);
  };

  const returnTable = returns.length === 0 ? <div className="panel"><EmptyState title={tx("لا توجد طلبات إرجاع", "No return requests")} /></div> : (
    <DataTable head={[tx("الفاتورة", "Invoice"), t("item.code"), t("common.branch"), t("common.reason"), tx("المبلغ", "Amount"), t("common.date"), t("common.status"), t("common.actions")]}>
      {returns.map((r) => {
        const sale = s.sales.find((x) => x.id === r.saleId);
        const line = sale?.lines.find((l) => l.id === r.lineId);
        return (
          <tr key={r.id}>
            <td>{sale && <Link className="num text-primary hover:underline" to="/invoices/$saleId" params={{ saleId: sale.id }} search={{ action: undefined }}>{sale.invoiceNo}</Link>}</td>
            <td><Code>{line?.itemCode}</Code></td>
            <td>{bName(r.branchId)}</td>
            <td className="max-w-48 text-muted-foreground">{r.reason}</td>
            <td><Money fils={r.paidFils} /></td>
            <td><DateTime iso={r.requestedAt} /></td>
            <td><StatusBadge status={r.status} prefix="ret" /></td>
            <td className="whitespace-nowrap">
              {r.status === "pending" && approver && (
                <div className="flex gap-1">
                  <Button size="sm" onClick={() => { setReason(""); setDec({ kind: "return", id: r.id, approve: true }); }}>{t("common.approve")}</Button>
                  <Button size="sm" variant="outline" onClick={() => { setReason(""); setDec({ kind: "return", id: r.id, approve: false }); }}>{t("common.reject")}</Button>
                </div>
              )}
              {r.status === "approved" && can(ctx.account, "sell") && (
                <Button size="sm" onClick={() => { setCond("good"); setRestock(true); setRefund(r); }}>{tx("إتمام الاسترداد", "Complete refund")}</Button>
              )}
            </td>
          </tr>
        );
      })}
    </DataTable>
  );

  return (
    <div>
      <PageHeader title={approver ? t("nav.returnsApprovals") : t("nav.returns")} description={tx("الإرجاع مسموح خلال 72 ساعة من البيع ويحتاج موافقة المدير.", "Returns are allowed within 72 hours of sale and need manager approval.")} />
      {approver ? (
        <Tabs defaultValue="returns">
          <TabsList>
            <TabsTrigger value="returns">{tx("المرتجعات", "Returns")} <span className="num ms-1">({returns.filter((r) => r.status === "pending").length})</span></TabsTrigger>
            <TabsTrigger value="discounts">{tx("موافقات الخصم", "Discount approvals")} <span className="num ms-1">({discounts.filter((d) => d.status === "pending").length})</span></TabsTrigger>
          </TabsList>
          <TabsContent value="returns" className="mt-4">{returnTable}</TabsContent>
          <TabsContent value="discounts" className="mt-4">
            {discounts.length === 0 ? <div className="panel"><EmptyState title={tx("لا توجد طلبات خصم", "No discount requests")} /></div> : (
              <DataTable head={[t("common.branch"), tx("مقدم الطلب", "Requested by"), t("price.subtotal"), t("price.discount"), t("common.note"), t("common.date"), t("common.status"), t("common.actions")]}>
                {discounts.map((d) => (
                  <tr key={d.id}>
                    <td>{bName(d.branchId)}</td>
                    <td>{who(d.requestedBy)}</td>
                    <td><Money fils={d.subtotalFils} /></td>
                    <td><Money fils={d.discountFils} className="font-medium" /></td>
                    <td className="max-w-48 text-muted-foreground">{d.note}</td>
                    <td><DateTime iso={d.requestedAt} /></td>
                    <td><StatusBadge status={d.status} prefix="dap" /></td>
                    <td className="whitespace-nowrap">
                      {d.status === "pending" && (
                        <div className="flex gap-1">
                          <Button size="sm" onClick={() => { setReason(""); setDec({ kind: "discount", id: d.id, approve: true }); }}>{t("common.approve")}</Button>
                          <Button size="sm" variant="outline" onClick={() => { setReason(""); setDec({ kind: "discount", id: d.id, approve: false }); }}>{t("common.reject")}</Button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </DataTable>
            )}
          </TabsContent>
        </Tabs>
      ) : returnTable}

      <Dialog open={!!dec} onOpenChange={(o) => !o && setDec(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{dec?.approve ? t("common.approve") : t("common.reject")}</DialogTitle></DialogHeader>
          <Field label={t("common.reason")}><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <DialogFooter><Button onClick={confirm} disabled={!dec?.approve && !reason.trim()}>{t("common.confirm")}</Button></DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!refund} onOpenChange={(o) => !o && setRefund(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{tx("إتمام الاسترداد", "Complete refund")}</DialogTitle></DialogHeader>
          {refund && <div className="text-sm">{tx("المبلغ المسترد", "Refund amount")}: <Money fils={refund.paidFils} className="font-semibold" /></div>}
          <Field label={tx("حالة القطعة", "Item condition")}>
            <NativeSelect className="w-full" value={cond} onChange={(e) => setCond(e.target.value as typeof cond)}>
              <option value="good">{tx("سليمة", "Good")}</option>
              <option value="damaged">{tx("متضررة", "Damaged")}</option>
              <option value="needs_inspection">{tx("تحتاج فحص", "Needs inspection")}</option>
            </NativeSelect>
          </Field>
          <label className="flex items-center justify-between gap-2 text-sm">
            {tx("إعادة القطعة إلى المخزون", "Return item to stock")}
            <Switch checked={restock && cond === "good"} disabled={cond !== "good"} onCheckedChange={setRestock} />
          </label>
          <DialogFooter>
            <Button onClick={() => { if (refund && attempt(i18n, () => completeRefund(ctx.account.id, refund.id, { condition: cond, restock }), tx("تم الاسترداد", "Refund completed"))) setRefund(null); }}>{t("common.confirm")}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
