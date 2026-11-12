import { createFileRoute, Link } from "@tanstack/react-router";
import { useState } from "react";
import { DataTable, NativeSelect } from "@/components/app/bits";
import { DateTime, EmptyState, Money, PageHeader } from "@/components/app/primitives";
import { Input } from "@/components/ui/input";
import { useDemoState } from "@/lib/demo/store";
import { useI18n } from "@/lib/i18n";
import type { DictKey } from "@/lib/i18n/dict";
import { pageHead } from "@/lib/head";
import { useSession } from "@/lib/session";

export const Route = createFileRoute("/_workspace/invoices/")({
  head: () => pageHead("Invoices", "Sales invoices with gold, making charges and VAT breakdown."),
  component: Invoices,
});

function Invoices() {
  const ctx = useSession();
  const s = useDemoState();
  const { tx, L, t } = useI18n();
  const [q, setQ] = useState("");
  const [branch, setBranch] = useState("all");
  if (!ctx) return null;
  const ids = ctx.branches.map((b) => b.id);
  const rows = s.sales
    .filter((x) => ids.includes(x.branchId) && (branch === "all" || x.branchId === branch))
    .filter((x) => !q || `${x.invoiceNo} ${x.customerName} ${x.lines.map((l) => l.itemCode).join(" ")}`.toLowerCase().includes(q.toLowerCase()))
    .sort((a, b) => b.createdAt.localeCompare(a.createdAt));
  return (
    <div>
      <PageHeader title={t("nav.invoices")} />
      <div className="mb-3 flex flex-wrap gap-2">
        <Input className="max-w-xs" placeholder={tx("رقم الفاتورة أو العميل أو رمز القطعة", "Invoice, customer or item code")} value={q} onChange={(e) => setQ(e.target.value)} />
        {ctx.branches.length > 1 && (
          <NativeSelect value={branch} onChange={(e) => setBranch(e.target.value)}>
            <option value="all">{t("common.allBranches")}</option>
            {ctx.branches.map((b) => <option key={b.id} value={b.id}>{L(b.name)}</option>)}
          </NativeSelect>
        )}
      </div>
      {rows.length === 0 ? (
        <div className="panel"><EmptyState title={t("common.noResults")} /></div>
      ) : (
        <DataTable head={[tx("الفاتورة", "Invoice"), t("common.date"), t("common.branch"), tx("العميل", "Customer"), tx("القطع", "Items"), tx("الدفع", "Payment"), t("common.total")]}>
          {rows.map((x) => (
            <tr key={x.id}>
              <td><Link className="num font-medium text-primary hover:underline" to="/invoices/$saleId" params={{ saleId: x.id }} search={{ action: undefined }}>{x.invoiceNo}</Link></td>
              <td><DateTime iso={x.createdAt} /></td>
              <td>{L(x.branchSnapshot.name)}</td>
              <td>{x.customerName || "—"}</td>
              <td className="num">{x.lines.length}</td>
              <td>{t(`pay.${x.paymentMethod}` as DictKey)}</td>
              <td><Money fils={x.totals.totalFils} className="font-medium" /></td>
            </tr>
          ))}
        </DataTable>
      )}
    </div>
  );
}
