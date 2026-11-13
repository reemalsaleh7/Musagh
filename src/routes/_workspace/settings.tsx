import { createFileRoute } from "@tanstack/react-router";
import { useState } from "react";
import { Guard } from "@/components/app/guard";
import { Field, NativeSelect } from "@/components/app/bits";
import { PageHeader, SectionTitle } from "@/components/app/primitives";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Switch } from "@/components/ui/switch";
import { settingsFor, updatePricingSettings, updateShopProfile } from "@/lib/demo/actions";
import { useDemoState } from "@/lib/demo/store";
import { useI18n } from "@/lib/i18n";
import type { DictKey } from "@/lib/i18n/dict";
import { pageHead } from "@/lib/head";
import type { MakingBasis } from "@/lib/pricing";
import type { SessionContext } from "@/lib/session";
import { attempt } from "@/lib/ui-errors";

export const Route = createFileRoute("/_workspace/settings")({
  head: () => pageHead("Settings", "Shop profile, VAT, making charges and pricing rules."),
  component: () => <Guard cap="settings">{(ctx) => (ctx.shop ? <Settings ctx={ctx} /> : null)}</Guard>,
});

function Settings({ ctx }: { ctx: SessionContext }) {
  const s = useDemoState();
  const i18n = useI18n();
  const { tx, t } = i18n;
  const shop = ctx.shop!;
  const cur = settingsFor(s, shop.id);
  const [p, setP] = useState({ nameAr: shop.name.ar, nameEn: shop.name.en, cr: shop.crNumber, addrAr: shop.address.ar, addrEn: shop.address.en, phone: shop.phone, email: shop.email });
  const [g, setG] = useState({
    basis: cur.makingDefault.basis as MakingBasis,
    making: String(cur.makingDefault.basis === "percent_gold" ? cur.makingDefault.value / 100 : cur.makingDefault.value / 1000),
    fees: String(cur.feesDefaultFils / 1000),
    vatOn: cur.tax.enabled,
    vat: String(cur.tax.rateBp / 100),
    base: cur.tax.base,
    refresh: String(cur.rateRefreshMinutes),
    maxAge: String(cur.rateMaxAgeHours),
  });
  const saveProfile = () =>
    attempt(i18n, () => updateShopProfile(ctx.account.id, { name: { ar: p.nameAr, en: p.nameEn }, crNumber: p.cr, address: { ar: p.addrAr, en: p.addrEn }, phone: p.phone, email: p.email }), t("common.saved"));
  const savePricing = () => {
    const m = Number(g.making) || 0;
    attempt(i18n, () => updatePricingSettings(ctx.account.id, {
      makingDefault: { basis: g.basis, value: g.basis === "percent_gold" ? Math.round(m * 100) : Math.round(m * 1000) },
      feesDefaultFils: Math.round((Number(g.fees) || 0) * 1000),
      tax: { enabled: g.vatOn, rateBp: Math.round((Number(g.vat) || 0) * 100), base: g.base },
      rateRefreshMinutes: Number(g.refresh) || 15,
      rateMaxAgeHours: Number(g.maxAge) || 6,
    }), t("common.saved"));
  };
  return (
    <div className="max-w-3xl space-y-8">
      <PageHeader title={t("nav.settings")} />
      <section>
        <SectionTitle>{tx("بيانات المحل", "Shop profile")}</SectionTitle>
        <div className="panel grid gap-3 sm:grid-cols-2">
          <Field label={`${t("common.name")} (عربي)`}><Input value={p.nameAr} onChange={(e) => setP({ ...p, nameAr: e.target.value })} /></Field>
          <Field label={`${t("common.name")} (EN)`}><Input dir="ltr" value={p.nameEn} onChange={(e) => setP({ ...p, nameEn: e.target.value })} /></Field>
          <Field label={tx("السجل التجاري", "CR number")}><Input dir="ltr" value={p.cr} onChange={(e) => setP({ ...p, cr: e.target.value })} /></Field>
          <Field label={t("common.phone")}><Input dir="ltr" value={p.phone} onChange={(e) => setP({ ...p, phone: e.target.value })} /></Field>
          <Field label={`${t("common.address")} (عربي)`}><Input value={p.addrAr} onChange={(e) => setP({ ...p, addrAr: e.target.value })} /></Field>
          <Field label={`${t("common.address")} (EN)`}><Input dir="ltr" value={p.addrEn} onChange={(e) => setP({ ...p, addrEn: e.target.value })} /></Field>
          <Field label={t("common.email")}><Input dir="ltr" value={p.email} onChange={(e) => setP({ ...p, email: e.target.value })} /></Field>
          <div className="flex items-end"><Button onClick={saveProfile}>{t("common.save")}</Button></div>
        </div>
      </section>
      <section>
        <SectionTitle>{tx("التسعير والضريبة", "Pricing & VAT")}</SectionTitle>
        <div className="panel grid gap-3 sm:grid-cols-2">
          <Field label={tx("أساس المصنعية الافتراضي", "Default making basis")}>
            <NativeSelect className="w-full" value={g.basis} onChange={(e) => setG({ ...g, basis: e.target.value as MakingBasis })}>
              {(["per_gram", "per_item", "percent_gold"] as const).map((b) => <option key={b} value={b}>{t(`basis.${b}` as DictKey)}</option>)}
            </NativeSelect>
          </Field>
          <Field label={g.basis === "percent_gold" ? tx("المصنعية %", "Making %") : tx("المصنعية (د.ب)", "Making (BHD)")}><Input dir="ltr" value={g.making} onChange={(e) => setG({ ...g, making: e.target.value })} /></Field>
          <Field label={tx("رسوم افتراضية (د.ب)", "Default fees (BHD)")}><Input dir="ltr" value={g.fees} onChange={(e) => setG({ ...g, fees: e.target.value })} /></Field>
          <Field label={tx("نسبة ضريبة القيمة المضافة %", "VAT rate %")}><Input dir="ltr" value={g.vat} onChange={(e) => setG({ ...g, vat: e.target.value })} /></Field>
          <Field label={tx("وعاء الضريبة", "VAT base")}>
            <NativeSelect className="w-full" value={g.base} onChange={(e) => setG({ ...g, base: e.target.value as typeof g.base })}>
              <option value="value_add">{tx("المصنعية والرسوم فقط", "Making charges & fees only")}</option>
              <option value="full">{tx("كامل قيمة القطعة", "Full item value")}</option>
            </NativeSelect>
          </Field>
          <label className="flex items-center justify-between gap-2 self-end rounded-md border px-3 py-2 text-sm">
            {tx("تفعيل الضريبة", "VAT enabled")}<Switch checked={g.vatOn} onCheckedChange={(v) => setG({ ...g, vatOn: v })} />
          </label>
          <Field label={tx("تحديث السعر كل (دقيقة)", "Rate refresh (minutes)")}><Input dir="ltr" value={g.refresh} onChange={(e) => setG({ ...g, refresh: e.target.value })} /></Field>
          <Field label={tx("أقصى عمر للسعر (ساعة)", "Max rate age (hours)")}><Input dir="ltr" value={g.maxAge} onChange={(e) => setG({ ...g, maxAge: e.target.value })} /></Field>
          <p className="text-xs text-muted-foreground sm:col-span-2">{tx("سعر العيار = سعر 24 × العيار ÷ 24. مهلة الإرجاع 72 ساعة.", "Karat rate = 24K rate × karat ÷ 24. Return window is 72 hours.")}</p>
          <div><Button onClick={savePricing}>{t("common.save")}</Button></div>
        </div>
      </section>
    </div>
  );
}
