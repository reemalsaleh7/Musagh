import { createFileRoute, Link, useNavigate } from "@tanstack/react-router";
import { useEffect, useState, type FormEvent } from "react";
import { CheckCircle2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { DemoNote } from "@/components/app/primitives";
import { useI18n } from "@/lib/i18n";
import { activateAccount } from "@/lib/demo/actions";
import { getState } from "@/lib/demo/store";
import { signInDemo, homePathFor } from "@/lib/session";
import { AuthFrame } from "@/components/app/AuthFrame";
import type { Account } from "@/lib/demo/types";

export const Route = createFileRoute("/activate")({
  validateSearch: (s: Record<string, unknown>) => ({ token: typeof s.token === "string" ? s.token : undefined }),
  head: () => ({
    meta: [
      { title: "Activate account · Musagh" },
      { name: "description", content: "Activate your Musagh account and create a password." },
      { property: "og:title", content: "Activate account · Musagh" },
      { property: "og:description", content: "Activate your Musagh account and create a password." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: Activate,
});

function Activate() {
  const { token } = Route.useSearch();
  const { tx, L } = useI18n();
  const navigate = useNavigate();
  const [code, setCode] = useState(token ?? "");
  const [account, setAccount] = useState<Account | null | undefined>(undefined);
  const [pw, setPw] = useState("");
  const [pw2, setPw2] = useState("");
  const [err, setErr] = useState("");
  const [done, setDone] = useState<Account | null>(null);

  useEffect(() => {
    if (!code) return setAccount(undefined);
    setAccount(getState().accounts.find((a) => a.activationToken === code) ?? null);
  }, [code]);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (!account) return;
    if (pw.length < 8 || !/[A-Za-z]/.test(pw) || !/\d/.test(pw)) return setErr(tx("8 أحرف على الأقل وتتضمن حرفًا ورقمًا", "At least 8 characters including a letter and a number"));
    if (pw !== pw2) return setErr(tx("كلمتا المرور غير متطابقتين", "Passwords don't match"));
    setErr("");
    setDone(activateAccount(code));
  };

  return (
    <AuthFrame title={tx("تفعيل الحساب", "Activate your account")}>
      {done ? (
        <div className="space-y-4 text-center">
          <CheckCircle2 className="mx-auto h-10 w-10 text-success" />
          <p className="font-medium">{tx("تم تفعيل الحساب", "Account activated")}</p>
          <p className="ltr text-sm text-muted-foreground">{done.email}</p>
          <Button
            className="w-full"
            size="touch"
            onClick={() => {
              const a = signInDemo(done.id);
              navigate({ to: homePathFor(a.role) });
            }}
          >
            {tx("الدخول إلى الحساب (عرض تجريبي)", "Open the account (demo)")}
          </Button>
        </div>
      ) : (
        <form onSubmit={submit} className="space-y-4" noValidate>
          <DemoNote>
            {tx(
              "مسار تفعيل تجريبي: في النسخة المتصلة يصل الرابط عبر البريد وتُحفظ كلمة المرور لدى خدمة المصادقة مشفّرة. هنا لا تُحفظ كلمة المرور إطلاقًا.",
              "Demo activation flow: in a connected build the link arrives by email and the password is stored hashed by the authentication service. Here the password is never stored.",
            )}
          </DemoNote>
          <div className="space-y-1.5">
            <Label htmlFor="code">{tx("رمز التفعيل", "Activation code")}</Label>
            <Input id="code" dir="ltr" value={code} onChange={(e) => setCode(e.target.value.trim())} className="h-11 bg-card font-mono" placeholder="act_…" />
            {account === null && <p className="text-xs text-destructive">{tx("الرمز غير صالح أو مستخدم", "This code is invalid or already used")}</p>}
            {account && (
              <p className="text-xs text-success">
                {L(account.displayName)} · <span className="ltr">{account.email}</span>
              </p>
            )}
            {!code && (
              <button type="button" className="text-xs text-primary hover:underline" onClick={() => setCode("act_seef_demo_7f3k9q")}>
                {tx("استخدم دعوة تجريبية (بيت السيف للذهب)", "Use a demo invite (Seef Gold House)")}
              </button>
            )}
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="pw">{tx("كلمة المرور الجديدة", "New password")}</Label>
            <Input id="pw" type="password" dir="ltr" value={pw} onChange={(e) => setPw(e.target.value)} className="h-11 bg-card" disabled={!account} />
          </div>
          <div className="space-y-1.5">
            <Label htmlFor="pw2">{tx("تأكيد كلمة المرور", "Confirm password")}</Label>
            <Input id="pw2" type="password" dir="ltr" value={pw2} onChange={(e) => setPw2(e.target.value)} className="h-11 bg-card" disabled={!account} />
            {err && <p className="text-xs text-destructive">{err}</p>}
          </div>
          <Button type="submit" size="touch" className="w-full" disabled={!account}>
            {tx("تفعيل الحساب", "Activate account")}
          </Button>
          <Link to="/" className="block text-center text-sm text-primary hover:underline">
            {tx("العودة لتسجيل الدخول", "Back to sign in")}
          </Link>
        </form>
      )}
    </AuthFrame>
  );
}
