import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { Plus } from "lucide-react";
import { Guard } from "@/components/app/guard";
import { Field } from "@/components/app/bits";
import { PageHeader, StatusBadge } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { Switch } from "@/components/ui/switch";
import { upsertBranch, upsertBranchAccount } from "@/lib/demo/actions";
import { useDemoState } from "@/lib/demo/store";
import type { Branch, Permissions } from "@/lib/demo/types";
import { useI18n } from "@/lib/i18n";
import type { DictKey } from "@/lib/i18n/dict";
import { pageHead } from "@/lib/head";
import type { SessionContext } from "@/lib/session";
import { attempt } from "@/lib/ui-errors";

export const Route = createFileRoute("/_workspace/branches")({
  head: () => pageHead("Branches & access", "Manage branches, discount limits and branch account permissions."),
  component: () => <Guard cap="manageBranches">{(ctx) => <Branches ctx={ctx} />}</Guard>,
});

const PERMS: (keyof Permissions)[] = ["inventory", "transfers", "sales", "invoicePrint", "support"];
const noPerms: Permissions = { inventory: true, transfers: false, sales: true, invoicePrint: true, support: false };

function Branches({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, L, t, fmt } = i18n;
  const [edit, setEdit] = useState<Partial<Branch> | null>(null);
  const branches = s.branches.filter((b) => b.shopId === ctx.shop?.id);

  const save = () => {
    if (!edit) return;
    const input = { id: edit.id, name: edit.name ?? { ar: "", en: "" }, address: edit.address ?? { ar: "", en: "" }, phone: edit.phone ?? "", discountLimitBp: edit.discountLimitBp ?? 500, active: edit.active ?? true };
    if (attempt(i18n, () => upsertBranch(ctx.account.id, input), t("common.saved"))) setEdit(null);
  };

  return (
    <div>
      <PageHeader title={t("nav.branches")} actions={<Button onClick={() => setEdit({ discountLimitBp: 500, active: true })}><Plus /> {tx("فرع جديد", "New branch")}</Button>} />
      <div className="grid gap-4 lg:grid-cols-2">
        {branches.map((b) => {
          const acc = s.accounts.find((a) => a.role === "branch" && a.branchId === b.id);
          return (
            <div key={b.id} className="panel space-y-3">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <div className="font-semibold">{L(b.name)}</div>
                  <div className="text-xs text-muted-foreground">{L(b.address)} · <span className="ltr num">{b.phone}</span></div>
                </div>
                <Button size="sm" variant="outline" onClick={() => setEdit(b)}>{t("common.edit")}</Button>
              </div>
              <div className="text-sm">{tx("حد الخصم بدون موافقة", "Discount limit without approval")}: <span className="num font-medium">{fmt.pct(b.discountLimitBp)}</span></div>
              <AccountEditor key={acc?.id ?? b.id} ctx={ctx} branchId={b.id} email={acc?.email ?? ""} perms={acc?.permissions ?? noPerms} status={acc?.status} />
            </div>
          );
        })}
      </div>

      <Dialog open={!!edit} onOpenChange={(o) => !o && setEdit(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{edit?.id ? t("common.edit") : tx("فرع جديد", "New branch")}</DialogTitle></DialogHeader>
          {edit && (
            <div className="grid grid-cols-2 gap-3">
              <Field label={`${t("common.name")} (عربي)`}><Input value={edit.name?.ar ?? ""} onChange={(e) => setEdit({ ...edit, name: { en: edit.name?.en ?? "", ar: e.target.value } })} /></Field>
              <Field label={`${t("common.name")} (EN)`}><Input dir="ltr" value={edit.name?.en ?? ""} onChange={(e) => setEdit({ ...edit, name: { ar: edit.name?.ar ?? "", en: e.target.value } })} /></Field>
              <Field label={`${t("common.address")} (عربي)`}><Input value={edit.address?.ar ?? ""} onChange={(e) => setEdit({ ...edit, address: { en: edit.address?.en ?? "", ar: e.target.value } })} /></Field>
              <Field label={`${t("common.address")} (EN)`}><Input dir="ltr" value={edit.address?.en ?? ""} onChange={(e) => setEdit({ ...edit, address: { ar: edit.address?.ar ?? "", en: e.target.value } })} /></Field>
              <Field label={t("common.phone")}><Input dir="ltr" value={edit.phone ?? ""} onChange={(e) => setEdit({ ...edit, phone: e.target.value })} /></Field>
              <Field label={tx("حد الخصم %", "Discount limit %")}><Input dir="ltr" inputMode="decimal" value={String((edit.discountLimitBp ?? 0) / 100)} onChange={(e) => setEdit({ ...edit, discountLimitBp: Math.round((Number(e.target.value) || 0) * 100) })} /></Field>
            </div>
          )}
          <DialogFooter><Button onClick={save}>{t("common.save")}</Button></DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function AccountEditor({ ctx, branchId, email: e0, perms: p0, status }: { ctx: SessionContext; branchId: string; email: string; perms: Permissions; status?: string }) {
  const i18n = useI18n();
  const { tx, t } = i18n;
  const [email, setEmail] = useState(e0);
  const [perms, setPerms] = useState(p0);
  return (
    <div className="space-y-2 border-t pt-3">
      <div className="flex items-center justify-between text-xs text-muted-foreground">
        {tx("حساب الفرع", "Branch account")} {status && <StatusBadge status={status} prefix="acc" />}
      </div>
      <Input dir="ltr" type="email" placeholder="branch@shop.bh" value={email} onChange={(e) => setEmail(e.target.value)} />
      <div className="grid grid-cols-2 gap-2">
        {PERMS.map((k) => (
          <label key={k} className="flex items-center justify-between gap-2 rounded-md border px-2.5 py-1.5 text-xs">
            {t(`perm.${k}` as DictKey)}
            <Switch checked={perms[k]} onCheckedChange={(v) => setPerms({ ...perms, [k]: v })} />
          </label>
        ))}
      </div>
      <Button size="sm" disabled={!email.includes("@")} onClick={() => attempt(i18n, () => upsertBranchAccount(ctx.account.id, branchId, { email, permissions: perms }), t("common.saved"))}>{t("common.save")}</Button>
    </div>
  );
}
