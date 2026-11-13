import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { Guard } from "@/components/app/guard";
import { DataTable, NativeSelect } from "@/components/app/bits";
import { Code, DateTime, PageHeader } from "@/components/app/primitives";
import { Input } from "@/components/ui/input";
import { useDemoState } from "@/lib/demo/store";
import { useI18n } from "@/lib/i18n";
import { pageHead } from "@/lib/head";
import type { SessionContext } from "@/lib/session";

export const Route = createFileRoute("/_workspace/activity")({
  head: () => pageHead("Activity log", "Audit trail of every sale, transfer, return and settings change."),
  component: () => <Guard cap="activity">{(ctx) => <Activity ctx={ctx} />}</Guard>,
});

function Activity({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const { tx, L, t } = useI18n();
  const [q, setQ] = useState("");
  const [branch, setBranch] = useState("all");
  const rows = s.activity
    .filter((a) => a.shopId === ctx.shop?.id)
    .filter((a) => branch === "all" || a.branchId === branch)
    .filter((a) => !q || `${a.action} ${a.details} ${a.recordId}`.toLowerCase().includes(q.toLowerCase()))
    .sort((a, b) => b.at.localeCompare(a.at))
    .slice(0, 200);
  const who = (id: string) => L(s.accounts.find((a) => a.id === id)?.displayName);
  return (
    <div>
      <PageHeader title={t("nav.activity")} />
      <div className="mb-3 flex flex-wrap gap-2">
        <Input className="max-w-xs" placeholder={t("common.search")} value={q} onChange={(e) => setQ(e.target.value)} />
        <NativeSelect value={branch} onChange={(e) => setBranch(e.target.value)}>
          <option value="all">{t("common.allBranches")}</option>
          {ctx.branches.map((b) => <option key={b.id} value={b.id}>{L(b.name)}</option>)}
        </NativeSelect>
      </div>
      <DataTable head={[t("common.date"), tx("المستخدم", "User"), tx("الإجراء", "Action"), t("common.details")]}>
        {rows.map((a) => (
          <tr key={a.id}>
            <td><DateTime iso={a.at} /></td>
            <td>{who(a.accountId)}</td>
            <td><Code>{a.action}</Code></td>
            <td className="text-muted-foreground">{a.details}</td>
          </tr>
        ))}
      </DataTable>
    </div>
  );
}
