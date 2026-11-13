import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { ArrowLeftRight } from "lucide-react";
import { Guard } from "@/components/app/guard";
import { DataTable, Field, NativeSelect } from "@/components/app/bits";
import { Code, DateTime, EmptyState, PageHeader, StatusBadge, Weight } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Textarea } from "@/components/ui/textarea";
import { dispatchTransfer, receiveTransfer, reportTransferIssue, resolveTransfer } from "@/lib/demo/actions";
import { useDemoState } from "@/lib/demo/store";
import type { Transfer } from "@/lib/demo/types";
import { useI18n } from "@/lib/i18n";
import { pageHead } from "@/lib/head";
import { can, type SessionContext } from "@/lib/session";
import { attempt } from "@/lib/ui-errors";

export const Route = createFileRoute("/_workspace/transfers")({
  head: () => pageHead("Transfers", "Move gold items between branches and confirm receipt."),
  component: () => <Guard cap="transfer">{(ctx) => <Transfers ctx={ctx} />}</Guard>,
});

function Transfers({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, L, t } = i18n;
  const [open, setOpen] = useState(false);
  const [itemId, setItemId] = useState("");
  const [to, setTo] = useState("");
  const [note, setNote] = useState("");
  const [prompt, setPrompt] = useState<{ tr: Transfer; kind: "issue" | "resolve" } | null>(null);
  const [reason, setReason] = useState("");
  const myIds = ctx.branches.map((b) => b.id);
  const rows = s.transfers
    .filter((x) => x.shopId === ctx.shop?.id && (myIds.includes(x.fromBranchId) || myIds.includes(x.toBranchId)))
    .sort((a, b) => b.dispatchedAt.localeCompare(a.dispatchedAt));
  const bName = (id: string) => L(s.branches.find((b) => b.id === id)?.name);
  const item = (id: string) => s.items.find((i) => i.id === id);
  const available = s.items.filter((i) => i.branchId === ctx.branch?.id && i.status === "available");
  const targets = s.branches.filter((b) => b.shopId === ctx.shop?.id && b.id !== ctx.branch?.id && b.active);

  const send = () => {
    if (attempt(i18n, () => dispatchTransfer(ctx.account.id, itemId, to, note), tx("أُرسلت القطعة", "Item dispatched"))) {
      setOpen(false); setItemId(""); setNote("");
    }
  };

  return (
    <div>
      <PageHeader
        title={t("nav.transfers")}
        actions={<Button onClick={() => { setTo(targets[0]?.id ?? ""); setOpen(true); }} disabled={!ctx.branch}><ArrowLeftRight /> {tx("تحويل جديد", "New transfer")}</Button>}
      />
      {rows.length === 0 ? (
        <div className="panel"><EmptyState title={tx("لا توجد تحويلات", "No transfers yet")} /></div>
      ) : (
        <DataTable head={[t("item.code"), t("common.from"), t("common.to"), t("common.date"), t("common.status"), t("common.actions")]}>
          {rows.map((tr) => {
            const it = item(tr.itemId);
            const atDest = myIds.includes(tr.toBranchId);
            return (
              <tr key={tr.id}>
                <td><Code>{it?.code}</Code><div className="text-xs text-muted-foreground">{it && <Weight mg={it.weightMg} />} {tr.note && `· ${tr.note}`}</div></td>
                <td>{bName(tr.fromBranchId)}</td>
                <td>{bName(tr.toBranchId)}</td>
                <td><DateTime iso={tr.dispatchedAt} /></td>
                <td><StatusBadge status={tr.status} prefix="trf" />{tr.issue && <div className="mt-1 text-xs text-destructive">{tr.issue.reason}</div>}</td>
                <td className="whitespace-nowrap">
                  {tr.status === "in_transit" && atDest && (
                    <div className="flex gap-1">
                      <Button size="sm" onClick={() => attempt(i18n, () => receiveTransfer(ctx.account.id, tr.id), tx("تم الاستلام", "Received"))}>{tx("استلام", "Receive")}</Button>
                      <Button size="sm" variant="outline" onClick={() => { setReason(""); setPrompt({ tr, kind: "issue" }); }}>{tx("إبلاغ عن مشكلة", "Report issue")}</Button>
                    </div>
                  )}
                  {tr.status === "issue_reported" && can(ctx.account, "approve") && (
                    <Button size="sm" variant="outline" onClick={() => { setReason(""); setPrompt({ tr, kind: "resolve" }); }}>{tx("حل المشكلة", "Resolve")}</Button>
                  )}
                </td>
              </tr>
            );
          })}
        </DataTable>
      )}

      <Dialog open={open} onOpenChange={setOpen}>
        <DialogContent>
          <DialogHeader><DialogTitle>{tx("تحويل قطعة إلى فرع آخر", "Transfer item to another branch")}</DialogTitle></DialogHeader>
          <div className="space-y-3">
            <Field label={tx("القطعة", "Item")}>
              <NativeSelect className="w-full" value={itemId} onChange={(e) => setItemId(e.target.value)}>
                <option value="">—</option>
                {available.map((i) => <option key={i.id} value={i.id}>{i.code} · {L(i.description)} · {i.karat}K</option>)}
              </NativeSelect>
            </Field>
            <Field label={t("common.to")}>
              <NativeSelect className="w-full" value={to} onChange={(e) => setTo(e.target.value)}>
                {targets.map((b) => <option key={b.id} value={b.id}>{L(b.name)}</option>)}
              </NativeSelect>
            </Field>
            <Field label={t("common.note")}><Textarea value={note} onChange={(e) => setNote(e.target.value)} /></Field>
          </div>
          <DialogFooter>
            <Button variant="outline" onClick={() => setOpen(false)}>{t("common.cancel")}</Button>
            <Button disabled={!itemId || !to} onClick={send}>{tx("إرسال", "Dispatch")}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!prompt} onOpenChange={(o) => !o && setPrompt(null)}>
        <DialogContent>
          <DialogHeader><DialogTitle>{prompt?.kind === "issue" ? tx("الإبلاغ عن مشكلة", "Report an issue") : tx("حل المشكلة وإعادة القطعة للفرع المرسل", "Resolve and return item to source")}</DialogTitle></DialogHeader>
          <Field label={t("common.reason")}><Textarea value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <DialogFooter>
            <Button
              disabled={!reason.trim()}
              onClick={() => {
                if (!prompt) return;
                const ok = attempt(i18n, () => (prompt.kind === "issue" ? reportTransferIssue(ctx.account.id, prompt.tr.id, reason) : resolveTransfer(ctx.account.id, prompt.tr.id, reason)), t("common.saved"));
                if (ok) setPrompt(null);
              }}
            >
              {t("common.confirm")}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
