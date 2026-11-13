import { createFileRoute, Link } from "@tanstack/react-router";
import { useState, type FormEvent } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { AuthFrame } from "@/components/app/AuthFrame";
import { DemoNote } from "@/components/app/primitives";
import { useI18n } from "@/lib/i18n";

export const Route = createFileRoute("/forgot-password")({
  head: () => ({
    meta: [
      { title: "Reset password · Musagh" },
      { name: "description", content: "Request a password reset link for your Musagh account." },
      { property: "og:title", content: "Reset password · Musagh" },
      { property: "og:description", content: "Request a password reset link for your Musagh account." },
      { property: "og:type", content: "website" },
      { name: "twitter:card", content: "summary" },
    ],
  }),
  component: ForgotPassword,
});

function ForgotPassword() {
  const { tx, t } = useI18n();
  const [email, setEmail] = useState("");
  const [state, setState] = useState<"idle" | "invalid" | "sent">("idle");
  const submit = (e: FormEvent) => {
    e.preventDefault();
    setState(/^\S+@\S+\.\S+$/.test(email) ? "sent" : "invalid");
  };
  return (
    <AuthFrame title={tx("استعادة كلمة المرور", "Reset your password")}>
      <form onSubmit={submit} className="space-y-4" noValidate>
        <div className="space-y-1.5">
          <Label htmlFor="email">{t("common.email")}</Label>
          <Input id="email" type="email" dir="ltr" value={email} onChange={(e) => setEmail(e.target.value)} className="h-11 bg-card" aria-invalid={state === "invalid"} />
          {state === "invalid" && <p className="text-xs text-destructive">{tx("أدخل بريدًا إلكترونيًا صحيحًا", "Enter a valid email address")}</p>}
        </div>
        {state === "sent" && (
          <DemoNote>
            {tx(
              "في النسخة المتصلة ستصل رسالة تحتوي رابطًا آمنًا لإعادة التعيين. إرسال البريد غير مُعد في هذه النسخة التجريبية، لذلك لم تُرسل أي رسالة.",
              "In a connected build you'd receive a secure reset link by email. Email delivery isn't configured in this demo, so no message was sent.",
            )}
          </DemoNote>
        )}
        <Button type="submit" size="touch" className="w-full">
          {tx("إرسال رابط إعادة التعيين", "Send reset link")}
        </Button>
        <Link to="/" className="block text-center text-sm text-primary hover:underline">
          {tx("العودة لتسجيل الدخول", "Back to sign in")}
        </Link>
      </form>
    </AuthFrame>
  );
}
