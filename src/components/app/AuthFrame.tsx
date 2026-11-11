import type { ReactNode } from "react";
import { Logo } from "./Logo";

export function AuthFrame({ title, children }: { title: string; children: ReactNode }) {
  return (
    <div className="flex min-h-screen items-center justify-center bg-background px-4 py-10">
      <div className="w-full max-w-[420px]">
        <div className="mb-6 flex justify-center">
          <div className="rounded-xl bg-primary px-5 py-3">
            <Logo className="h-11 w-auto" />
          </div>
        </div>
        <div className="panel p-6">
          <h1 className="mb-4 text-lg font-semibold">{title}</h1>
          {children}
        </div>
      </div>
    </div>
  );
}
