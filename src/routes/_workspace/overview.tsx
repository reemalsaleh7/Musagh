import { createFileRoute, Link } from "@tanstack/react-router";
import { Guard } from "@/components/app/guard";
import { DataTable, Stat } from "@/components/app/bits";
import { DateTime, Money, PageHeader, SectionTitle, Weight } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { useDemoState } from "@/lib/demo/store";
import { useI18n } from "@/lib/i18n";
import { pageHead } from "@/lib/head";
import type { SessionContext } from "@/lib/session";

export const Route = createFileRoute("/_workspace/overview")({
  head: () => pageHead("Overview", "Daily sales, stock and pending approvals across your gold shop branches."),
  component: () => <Guard cap="overview">{(ctx) => <Overview ctx={ctx} />}</Guard>,
});

function Overview({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const { tx, L, t, fmt } = useI18n();
  const shopId = ctx.shop?.id;
  const today = new Date(Date.now() + 3 * 3600_000).toISOString().slice(0, 10);
  const isToday = (iso: string) => new Date(new Date(iso).getTime() + 3 * 3600_000).toISOString().slice(0, 10) === today;
  const sales = s.sales.filter((x) => x.shopId === shopId);
  const todays = sales.filter((x) => isToday(x.createdAt));
  const total = todays.reduce((a, x) => a + x.totals.totalFils, 0);
  const grams = todays.reduce((a, x) => a + x.lines.reduce((b, l) => b + l.weightMg, 0), 0);
  const stock = s.items.filter((i) => i.shopId === shopId && i.status === "available");
  const pendingD = s.discountApprovals.filter((d) => d.shopId === shopId && d.status === "pending").length;
  const pendingR = s.returns.filter((r) => r.shopId === shopId && r.status === "pending").length;
  const transit = s.transfers.filter((r) => r.shopId === shopId && r.status === "in_transit").length;
  const rates = [...s.rates].sort((a, b) => b.karat - a.karat);

  return (
    <div>
      <PageHeader title={t("nav.overview")} description={L(ctx.shop?.name)} />
      <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <Stat label={tx("مبيعات اليوم", "Sales today")} value={<Money fils={total} />} hint={`${fmt.num(todays.length)} ${tx("فاتورة", "invoices")}`} />
        <Stat label={tx("الذهب المباع اليوم", "Gold sold today")} value={<Weight mg={grams} />} />
        <Stat label={tx("قطع متاحة", "Items in stock")} value={<span className="num">{fmt.num(stock.length)}</span>} hint={<Weight mg={stock.reduce((a, i) => a + i.weightMg, 0)} />} />
        <Stat label={tx("بانتظار الموافقة", "Awaiting approval")} value={<span className="num">{fmt.num(pendingD + pendingR)}</span>} hint={`${fmt.num(transit)} ${tx("تحويل في الطريق", "transfers in transit")}`} />
      </div>

      <div className="mt-6 grid gap-6 lg:grid-cols-3">
        <div className="lg:col-span-2">
          <SectionTitle actions={<Button asChild size="sm" variant="ghost"><Link to="/invoices">{tx("كل الفواتير", "All invoices")}</Link></Button>}>
            {tx("آخر المبيعات", "Recent sales")}
          </SectionTitle>
          <DataTable head={[tx("الفاتورة", "Invoice"), t("common.branch"), t("common.date"), t("common.total")]}>
            {sales.slice().sort((a, b) => b.createdAt.localeCompare(a.createdAt)).slice(0, 8).map((x) => (
              <tr key={x.id}>
                <td><Link className="num font-medium text-primary hover:underline" to="/invoices/$saleId" params={{ saleId: x.id }} search={{ action: undefined }}>{x.invoiceNo}</Link></td>
                <td>{L(x.branchSnapshot.name)}</td>
                <td><DateTime iso={x.createdAt} /></td>
                <td><Money fils={x.totals.totalFils} /></td>
              </tr>
            ))}
          </DataTable>
        </div>
        <div>
          <SectionTitle>{tx("أسعار الذهب للجرام", "Gold rate per gram")}</SectionTitle>
          <div className="panel divide-y p-0">
            {rates.map((r) => (
              <div key={r.id} className="flex items-center justify-between px-4 py-2.5 text-sm">
                <span>{tx("عيار", "Karat")} <span className="num">{r.karat}</span></span>
                <Money fils={r.pricePerUnitFils} className="font-medium" />
              </div>
            ))}
          </div>
          {(pendingD > 0 || pendingR > 0) && (
            <Button asChild className="mt-3 w-full" variant="outline"><Link to="/returns">{tx("مراجعة الطلبات المعلقة", "Review pending requests")}</Link></Button>
          )}
        </div>
      </div>
    </div>
  );
}
