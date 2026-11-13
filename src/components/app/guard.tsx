import type { ReactNode } from "react";
import { can, useSession, type Capability, type SessionContext } from "@/lib/session";
import { NoAccess } from "./primitives";

/** Renders children only when the signed-in account holds the capability. */
export function Guard({ cap, children }: { cap: Capability | Capability[]; children: (ctx: SessionContext) => ReactNode }) {
  const ctx = useSession();
  if (!ctx) return null;
  const caps = Array.isArray(cap) ? cap : [cap];
  if (!caps.some((c) => can(ctx.account, c))) return <NoAccess />;
  return <>{children(ctx)}</>;
}
