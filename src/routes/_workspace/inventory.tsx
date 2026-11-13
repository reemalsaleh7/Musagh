import { createFileRoute } from "@tanstack/react-router";
import { useMemo, useState } from "react";
import { Plus, Printer, Tag } from "lucide-react";
import { DataTable, Field, NativeSelect } from "@/components/app/bits";
import { Barcode, Code, DateTime, EmptyState, ItemStatusBadge, ItemThumb, KV, Money, PageHeader, Weight, useTypeLabel } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Input } from "@/components/ui/input";
import { logLabelPrint, registerItems, releaseInspectedItem, settingsFor } from "@/lib/demo/actions";
import { useDemoState } from "@/lib/demo/store";
import type { GoldItem, ItemType } from "@/lib/demo/types";
import { useI18n } from "@/lib/i18n";
import type { DictKey } from "@/lib/i18n/dict";
import { pageHead } from "@/lib/head";
import { bhdToFils, gramsToMg } from "@/lib/money";
import type { Karat, MakingBasis } from "@/lib/pricing";
import { can, useSession, type SessionContext } from "@/lib/session";
import { attempt } from "@/lib/ui-errors";
import { DemoError } from "@/lib/demo/errors";

export const Route = createFileRoute("/_workspace/inventory")({
  head: () => pageHead("Inventory", "Gold items by karat, weight, branch and status with Code 128 labels."),
  component: InventoryRoute,
});

function InventoryRoute() {
  const ctx = useSession();
  if (!ctx) return null;
  return <Inventory ctx={ctx} />;
}

const TYPES: ItemType[] = ["ring", "bracelet", "necklace", "earrings"];
const KARATS: Karat[] = [24, 22, 21, 18];

function Inventory({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, L, t, fmt } = i18n;
  const typeLabel = useTypeLabel();
  const [q, setQ] = useState("");
  const [karat, setKarat] = useState("all");
  const [status, setStatus] = useState("all");
  const [branch, setBranch] = useState(ctx.account.role === "manager" ? "all" : (ctx.branch?.id ?? "all"));
  const [selected, setSelected] = useState<string[]>([]);
  const [detail, setDetail] = useState<GoldItem | null>(null);
  const [adding, setAdding] = useState(false);
  const [labels, setLabels] = useState(false);
  const branchIds = ctx.branches.map((b) => b.id);
  const viewCost = can(ctx.account, "viewCost");

  const items = useMemo(
    () =>
      s.items
        .filter((i) => branchIds.includes(i.branchId))
        .filter((i) => branch === "all" || i.branchId === branch)
        .filter((i) => karat === "all" || String(i.karat) === karat)
        .filter((i) => status === "all" || i.status === status)
        .filter((i) => !q || `${i.code} ${i.description.ar} ${i.description.en} ${i.supplier}`.toLowerCase().includes(q.toLowerCase()))
        .sort((a, b) => b.createdAt.localeCompare(a.createdAt)),
    [s.items, branch, karat, status, q, branchIds.join()],
  );
  const bName = (id: string) => L(s.branches.find((b) => b.id === id)?.name);
  const toggle = (id: string) => setSelected((x) => (x.includes(id) ? x.filter((y) => y !== id) : [...x, id]));
  const selItems = s.items.filter((i) => selected.includes(i.id));

  return (
    <div>
      <PageHeader
        title={t("nav.inventory")}
        description={`${fmt.num(items.length)} ${tx("قطعة", "items")} · ${fmt.weight(items.reduce((a, i) => a + i.weightMg, 0))}`}
        actions={
          <>
            <Button variant="outline" disabled={!selected.length} onClick={() => setLabels(true)}>
              <Tag /> {tx("طباعة ملصقات", "Print labels")} {selected.length > 0 && <span className="num">({selected.length})</span>}
            </Button>
            {can(ctx.account, "inventory") && ctx.branch && (
              <Button onClick={() => setAdding(true)}><Plus /> {tx("إضافة قطعة", "Add item")}</Button>
            )}
          </>
        }
      />
      <div className="mb-3 flex flex-wrap gap-2">
        <Input className="max-w-xs" placeholder={tx("بحث بالرمز أو الوصف", "Search code or description")} value={q} onChange={(e) => setQ(e.target.value)} />
        {ctx.branches.length > 1 && (
          <NativeSelect value={branch} onChange={(e) => setBranch(e.target.value)}>
            <option value="all">{t("common.allBranches")}</option>
            {ctx.branches.map((b) => <option key={b.id} value={b.id}>{L(b.name)}</option>)}
          </NativeSelect>
        )}
        <NativeSelect value={karat} onChange={(e) => setKarat(e.target.value)}>
          <option value="all">{t("item.karat")}: {t("common.all")}</option>
          {KARATS.map((k) => <option key={k} value={k}>{k}K</option>)}
        </NativeSelect>
        <NativeSelect value={status} onChange={(e) => setStatus(e.target.value)}>
          <option value="all">{t("common.status")}: {t("common.all")}</option>
          {(["available", "sold", "in_transit", "pending_inspection"] as const).map((x) => <option key={x} value={x}>{t(`status.${x}` as DictKey)}</option>)}
        </NativeSelect>
      </div>
      {items.length === 0 ? (
        <div className="panel"><EmptyState title={t("common.noResults")} /></div>
      ) : (
        <DataTable head={["", "", t("item.code"), t("item.description"), t("item.karat"), t("item.weight"), t("common.branch"), t("common.status")]}>
          {items.map((i) => (
            <tr key={i.id} className="cursor-pointer hover:bg-muted/40" onClick={() => setDetail(i)}>
              <td onClick={(e) => e.stopPropagation()}><Checkbox checked={selected.includes(i.id)} onCheckedChange={() => toggle(i.id)} aria-label={i.code} /></td>
              <td><ItemThumb item={i} size={36} /></td>
              <td><Code>{i.code}</Code></td>
              <td><div className="font-medium">{L(i.description)}</div><div className="text-xs text-muted-foreground">{typeLabel(i.type)}</div></td>
              <td className="num">{i.karat}K</td>
              <td><Weight mg={i.weightMg} /></td>
              <td>{bName(i.branchId)}</td>
              <td><ItemStatusBadge status={i.status} /></td>
            </tr>
          ))}
        </DataTable>
      )}

      <Dialog open={!!detail} onOpenChange={(o) => !o && setDetail(null)}>
        <DialogContent className="max-w-lg">
          {detail && (
            <>
              <DialogHeader><DialogTitle>{L(detail.description)}</DialogTitle></DialogHeader>
              <div className="flex gap-4">
                <ItemThumb item={detail} size={96} />
                <div className="flex-1"><Barcode value={detail.code} height={40} /></div>
              </div>
              <div className="divide-y">
                <KV label={t("item.code")}><Code>{detail.code}</Code></KV>
                <KV label={t("item.type")}>{typeLabel(detail.type)}</KV>
                <KV label={t("item.karat")}><span className="num">{detail.karat}K</span></KV>
                <KV label={t("item.weight")}><Weight mg={detail.weightMg} /></KV>
                <KV label={t("item.making")}>{t(`basis.${detail.makingBasis}` as DictKey)} · <span className="num">{detail.makingBasis === "percent_gold" ? fmt.pct(detail.makingValue) : fmt.amount(detail.makingValue)}</span></KV>
                <KV label={t("item.supplier")}>{detail.supplier}</KV>
                {viewCost && <KV label={t("item.cost")}><Money fils={detail.costFils} /></KV>}
                <KV label={t("common.branch")}>{bName(detail.branchId)}</KV>
                <KV label={t("common.status")}><ItemStatusBadge status={detail.status} /></KV>
              </div>
              <div>
                <div className="mb-1 text-xs font-medium text-muted-foreground">{tx("السجل", "History")}</div>
                <ul className="max-h-40 space-y-1 overflow-y-auto text-xs">
                  {s.activity.filter((a) => a.recordId === detail.id || a.details.includes(detail.code)).sort((a, b) => b.at.localeCompare(a.at)).map((a) => (
                    <li key={a.id} className="flex justify-between gap-2"><span>{a.action} · {a.details}</span><DateTime iso={a.at} className="text-muted-foreground" /></li>
                  ))}
                </ul>
              </div>
              {detail.status === "pending_inspection" && can(ctx.account, "approve") && (
                <DialogFooter>
                  <Button onClick={() => { if (attempt(i18n, () => releaseInspectedItem(ctx.account.id, detail.id), tx("أُعيدت القطعة للمخزون", "Item returned to stock"))) setDetail(null); }}>
                    {tx("إعادة للمخزون بعد الفحص", "Release to stock")}
                  </Button>
                </DialogFooter>
              )}
            </>
          )}
        </DialogContent>
      </Dialog>

      {adding && ctx.branch && <AddItemDialog ctx={ctx} onClose={() => setAdding(false)} />}

      <Dialog open={labels} onOpenChange={setLabels}>
        <DialogContent className="max-w-2xl">
          <DialogHeader><DialogTitle>{tx("ملصقات الباركود", "Barcode labels")}</DialogTitle></DialogHeader>
          <div className="print-area grid max-h-[60vh] grid-cols-2 gap-3 overflow-y-auto sm:grid-cols-3">
            {selItems.map((i) => (
              <div key={i.id} className="rounded border p-2 text-center text-[10px]">
                <Barcode value={i.code} height={34} width={1.3} fontSize={10} />
                <div className="num mt-1">{i.karat}K · {fmt.weight(i.weightMg)}</div>
              </div>
            ))}
          </div>
          <DialogFooter className="no-print">
            <Button onClick={() => { logLabelPrint(ctx.account.id, selItems.map((i) => i.code)); window.print(); }}><Printer /> {t("common.print")}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function AddItemDialog({ ctx, onClose }: { ctx: SessionContext; onClose: () => void }) {
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, t } = i18n;
  const typeLabel = useTypeLabel();
  const def = settingsFor(s, ctx.shop!.id).makingDefault;
  const [f, setF] = useState({ type: "ring" as ItemType, karat: "21", weight: "", ar: "", en: "", supplier: "", cost: "", basis: def.basis as MakingBasis, making: String(def.basis === "percent_gold" ? def.value / 100 : def.value / 1000), fees: "0" });
  const set = (k: keyof typeof f) => (e: { target: { value: string } }) => setF({ ...f, [k]: e.target.value });
  const submit = () => {
    const w = Number(f.weight);
    if (!(w > 0) || !f.ar.trim()) return attempt(i18n, () => { throw new DemoError("VALIDATION"); });
    const making = Number(f.making) || 0;
    const r = attempt(
      i18n,
      () => registerItems(ctx.account.id, ctx.branch!.id, [{
        type: f.type, karat: Number(f.karat) as Karat, weightMg: gramsToMg(w), descriptionAr: f.ar.trim(), descriptionEn: f.en.trim() || f.ar.trim(),
        supplier: f.supplier.trim(), costFils: bhdToFils(Number(f.cost) || 0), makingBasis: f.basis,
        makingValue: f.basis === "percent_gold" ? Math.round(making * 100) : bhdToFils(making), feesFils: bhdToFils(Number(f.fees) || 0), photo: null,
      }]),
      tx("تمت إضافة القطعة", "Item added"),
    );
    if (r) onClose();
  };
  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent className="max-w-lg">
        <DialogHeader><DialogTitle>{tx("إضافة قطعة ذهب", "Add gold item")}</DialogTitle></DialogHeader>
        <div className="grid grid-cols-2 gap-3">
          <Field label={t("item.type")}><NativeSelect className="w-full" value={f.type} onChange={set("type")}>{TYPES.map((x) => <option key={x} value={x}>{typeLabel(x)}</option>)}</NativeSelect></Field>
          <Field label={t("item.karat")}><NativeSelect className="w-full" value={f.karat} onChange={set("karat")}>{KARATS.map((k) => <option key={k} value={k}>{k}K</option>)}</NativeSelect></Field>
          <Field label={`${t("item.description")} (عربي)`}><Input value={f.ar} onChange={set("ar")} /></Field>
          <Field label={`${t("item.description")} (EN)`}><Input dir="ltr" value={f.en} onChange={set("en")} /></Field>
          <Field label={`${t("item.weight")} (g)`}><Input inputMode="decimal" dir="ltr" value={f.weight} onChange={set("weight")} /></Field>
          <Field label={t("item.supplier")}><Input value={f.supplier} onChange={set("supplier")} /></Field>
          <Field label={`${t("item.cost")} (BHD)`}><Input inputMode="decimal" dir="ltr" value={f.cost} onChange={set("cost")} /></Field>
          <Field label={`${t("item.fees")} (BHD)`}><Input inputMode="decimal" dir="ltr" value={f.fees} onChange={set("fees")} /></Field>
          <Field label={t("item.making")}><NativeSelect className="w-full" value={f.basis} onChange={set("basis")}>{(["per_gram", "per_item", "percent_gold"] as const).map((b) => <option key={b} value={b}>{t(`basis.${b}` as DictKey)}</option>)}</NativeSelect></Field>
          <Field label={f.basis === "percent_gold" ? "%" : "BHD"}><Input inputMode="decimal" dir="ltr" value={f.making} onChange={set("making")} /></Field>
        </div>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{t("common.cancel")}</Button>
          <Button onClick={submit}>{t("common.save")}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
