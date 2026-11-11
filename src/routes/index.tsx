import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { useEffect, useState, type FormEvent } from "react";
import { ArrowLeft, ArrowRight, Building2, Crown, Languages, ShieldCheck, Store } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Logo } from "@/components/app/Logo";
import { DemoNote } from "@/components/app/primitives";
import { useI18n } from "@/lib/i18n";
import { getSession, homePathFor, signInDemo } from "@/lib/session";
import { ACCOUNT } from "@/lib/demo/seed";
import { getState } from "@/lib/demo/store";

export const Route = createFileRoute("/")({
  head: () => ({
    meta: [
      { title: "Sign in · Musagh | مُصاغ" },
      { name: "description", content: "Sign in to Musagh or open the demo as a shop manager, branch account or platform administrator." },
      { property: "og:title", content: "Sign in · Musagh | مُصاغ" },
      { property: "og:description", content: "Gold shop operations for Bahrain: pricing, sales, invoices, inventory and transfers." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary_large_image" },
    ],
  }),
  component: LoginPage,
});

const DEMOS = [
  { id: ACCOUNT.manager, icon: Crown, ar: "مدير المحل", en: "Shop Manager", dAr: "لوحة المتابعة، الموافقات، الإعدادات", dEn: "Dashboard, approvals, settings" },
  { id: ACCOUNT.manama, icon: Store, ar: "فرع المنامة", en: "Manama Branch", dAr: "البيع والتسعير، المخزون، التحويلات", dEn: "Sales, inventory, transfers" },
  { id: ACCOUNT.riffa, icon: Building2, ar: "فرع الرفاع", en: "Riffa Branch", dAr: "طلب خصم بانتظار الموافقة", dEn: "Has a discount awaiting approval" },
  { id: ACCOUNT.admin, icon: ShieldCheck, ar: "مسؤول المنصة", en: "Platform Administrator", dAr: "المحلات، الاشتراكات، الدعم", dEn: "Shops, subscriptions, support" },
] as const;

function LoginPage() {
  const { tx, lang, setLang, t, L } = useI18n();
  const navigate = useNavigate();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [errors, setErrors] = useState<{ email?: string; password?: string; form?: string }>({});
  const [current, setCurrent] = useState<{ name: string; role: string; path: string } | null>(null);
  const Arrow = lang === "ar" ? ArrowLeft : ArrowRight;

  useEffect(() => {
    const s = getSession();
    if (!s) return;
    const acc = getState().accounts.find((a) => a.id === s.accountId);
    if (acc) setCurrent({ name: L(acc.displayName), role: acc.role, path: homePathFor(acc.role) });
  }, [lang]); // eslint-disable-line react-hooks/exhaustive-deps

  const openDemo = (id: string) => {
    const acc = signInDemo(id);
    navigate({ to: homePathFor(acc.role) });
  };

  const submit = (e: FormEvent) => {
    e.preventDefault();
    const next: typeof errors = {};
    if (!/^\S+@\S+\.\S+$/.test(email)) next.email = tx("أدخل بريدًا إلكترونيًا صحيحًا", "Enter a valid email address");
    if (password.length < 8) next.password = tx("كلمة المرور 8 أحرف على الأقل", "Password must be at least 8 characters");
    if (!next.email && !next.password)
      next.form = tx(
        "خدمة المصادقة غير متصلة في هذه النسخة التجريبية، لذلك لا يمكن التحقق من كلمات المرور. استخدم أحد حسابات العرض أدناه.",
        "The authentication service isn't connected in this demo build, so passwords can't be verified. Use one of the demo accounts below.",
      );
    setErrors(next);
  };

  return (
    <div className="flex min-h-screen bg-background">
      <aside className="relative hidden w-[42%] max-w-[560px] flex-col justify-between bg-primary p-10 text-primary-foreground lg:flex">
        <Logo className="h-16 w-auto self-start" />
        <div className="space-y-4">
          <p className="text-2xl font-semibold leading-snug text-champagne">
            {tx("كل قطعة ذهب، بسعرها الصحيح، في مكانها الصحيح.", "Every gold piece, priced right, in the right place.")}
          </p>
          <ul className="space-y-2 text-sm text-primary-foreground/80">
            <li>{tx("مسح الباركود وتسعير فوري حسب العيار والوزن", "Scan and price instantly by karat and weight")}</li>
            <li>{tx("فواتير محفوظة، مخزون وتحويلات بين الفروع", "Preserved invoices, stock and branch transfers")}</li>
            <li>{tx("موافقات المدير على الخصومات والمرتجعات", "Manager approvals for discounts and returns")}</li>
          </ul>
        </div>
        <p className="text-xs text-primary-foreground/60">© 2026 Musagh · {tx("مملكة البحرين", "Kingdom of Bahrain")}</p>
      </aside>

      <main className="flex flex-1 flex-col">
        <div className="flex items-center justify-between px-5 py-4 sm:px-8">
          <div className="lg:hidden">
            <div className="rounded-lg bg-primary px-3 py-2">
              <Logo className="h-9 w-auto" />
            </div>
          </div>
          <div className="flex-1" />
          <Button variant="ghost" size="sm" onClick={() => setLang(lang === "ar" ? "en" : "ar")} className="gap-1.5">
            <Languages /> {lang === "ar" ? "English" : "العربية"}
          </Button>
        </div>

        <div className="mx-auto flex w-full max-w-[460px] flex-1 flex-col justify-center px-5 pb-10">
          <h1 className="text-2xl font-semibold">{tx("تسجيل الدخول", "Sign in")}</h1>
          <p className="mt-1 text-sm text-muted-foreground">{tx("لمديري المحلات وحسابات الفروع ومسؤولي المنصة.", "For shop managers, branch accounts and platform administrators.")}</p>

          {current && (
            <button
              type="button"
              onClick={() => navigate({ to: current.path })}
              className="panel mt-5 flex items-center justify-between gap-3 px-4 py-3 text-start hover:border-gold"
            >
              <span>
                <span className="block text-xs text-muted-foreground">{tx("متابعة الجلسة الحالية", "Continue current session")}</span>
                <span className="font-medium">{current.name}</span>
              </span>
              <Arrow className="h-4 w-4 text-gold" />
            </button>
          )}

          <form onSubmit={submit} className="mt-6 space-y-4" noValidate>
            <div className="space-y-1.5">
              <Label htmlFor="email">{t("common.email")}</Label>
              <Input id="email" type="email" dir="ltr" autoComplete="email" value={email} onChange={(e) => setEmail(e.target.value)} aria-invalid={!!errors.email} className="h-11 bg-card" />
              {errors.email && <p className="text-xs text-destructive">{errors.email}</p>}
            </div>
            <div className="space-y-1.5">
              <div className="flex items-center justify-between">
                <Label htmlFor="password">{tx("كلمة المرور", "Password")}</Label>
                <Link to="/forgot-password" className="text-xs text-primary hover:underline">
                  {tx("نسيت كلمة المرور؟", "Forgot password?")}
                </Link>
              </div>
              <Input id="password" type="password" dir="ltr" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} aria-invalid={!!errors.password} className="h-11 bg-card" />
              {errors.password && <p className="text-xs text-destructive">{errors.password}</p>}
            </div>
            {errors.form && <DemoNote>{errors.form}</DemoNote>}
            <Button type="submit" size="touch" className="w-full">
              {tx("تسجيل الدخول", "Sign in")}
            </Button>
            <p className="text-center text-xs text-muted-foreground">
              {tx("لديك دعوة تفعيل؟", "Have an activation invite?")}{" "}
              <Link to="/activate" search={{ token: undefined }} className="text-primary hover:underline">
                {tx("تفعيل الحساب", "Activate account")}
              </Link>
            </p>
          </form>

          <div className="mt-8">
            <div className="mb-3 flex items-center gap-3">
              <span className="h-px flex-1 bg-border" />
              <span className="text-xs font-medium text-gold">{tx("دخول العرض التجريبي", "Demo access")}</span>
              <span className="h-px flex-1 bg-border" />
            </div>
            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
              {DEMOS.map((d) => (
                <button
                  key={d.id}
                  type="button"
                  onClick={() => openDemo(d.id)}
                  className="panel group flex items-start gap-3 px-3 py-3 text-start transition-colors hover:border-gold"
                >
                  <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-secondary text-primary group-hover:bg-primary group-hover:text-primary-foreground">
                    <d.icon className="h-4 w-4" />
                  </span>
                  <span className="min-w-0">
                    <span className="block text-sm font-medium">{lang === "ar" ? d.ar : d.en}</span>
                    <span className="block text-xs text-muted-foreground">{lang === "ar" ? d.dAr : d.dEn}</span>
                  </span>
                </button>
              ))}
            </div>
            <p className="mt-3 text-xs text-muted-foreground">
              {tx(
                "جلسات العرض تستخدم بيانات محل خيالي محفوظة في هذا المتصفح فقط، ولا تتجاوز المصادقة الفعلية.",
                "Demo sessions use a fictional shop's data stored only in this browser and never bypass real authentication.",
              )}
            </p>
          </div>
        </div>
      </main>
    </div>
  );
}
