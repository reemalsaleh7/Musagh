import { useEffect, useRef, type ReactNode } from "react";
import JsBarcode from "jsbarcode";
import { Gem, Info, Lock } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { useI18n } from "@/lib/i18n";
import { photoUrl } from "@/lib/item-photos";
import type { GoldItem, ItemStatus, ItemType } from "@/lib/demo/types";
import type { DictKey } from "@/lib/i18n/dict";
import { cn } from "@/lib/utils";

export function Money({ fils, className, plain }: { fils: number; className?: string; plain?: boolean }) {
  const { fmt } = useI18n();
  return <span className={cn("num ltr whitespace-nowrap", className)}>{plain ? fmt.amount(fils) : fmt.money(fils)}</span>;
}

export function Weight({ mg, className }: { mg: number; className?: string }) {
  const { fmt } = useI18n();
  return <span className={cn("num ltr whitespace-nowrap", className)}>{fmt.weight(mg)}</span>;
}

export function Code({ children, className }: { children: ReactNode; className?: string }) {
  return <span className={cn("num ltr font-mono text-[0.8125rem] tracking-tight whitespace-nowrap", className)}>{children}</span>;
}

export function Ltr({ children, className }: { children: ReactNode; className?: string }) {
  return <span className={cn("ltr", className)}>{children}</span>;
}

export function DateTime({ iso, mode = "dateTime", className }: { iso: string; mode?: "dateTime" | "date" | "time" | "relative"; className?: string }) {
  const { fmt } = useI18n();
  return (
    <time dateTime={iso} className={cn("num whitespace-nowrap", className)} title={fmt.dateTime(iso)}>
      {fmt[mode](iso)}
    </time>
  );
}

const statusVariant: Record<string, "success" | "neutral" | "info" | "warning" | "danger" | "gold"> = {
  available: "success",
  sold: "neutral",
  in_transit: "info",
  pending_inspection: "warning",
  received: "success",
  issue_reported: "danger",
  resolved: "neutral",
  pending: "warning",
  approved: "info",
  rejected: "danger",
  refunded: "neutral",
  used: "neutral",
  open: "warning",
  in_progress: "info",
  closed: "neutral",
  active: "success",
  expiring: "warning",
  expired: "danger",
  pending_activation: "warning",
  invited: "warning",
  disabled: "neutral",
  in_review: "info",
  completed: "success",
};

export function StatusBadge({ status, prefix }: { status: string; prefix: "status" | "trf" | "ret" | "dap" | "tkt" | "sub" | "ren" | "shop" | "acc" }) {
  const { t } = useI18n();
  return <Badge variant={statusVariant[status] ?? "neutral"}>{t(`${prefix}.${status}` as DictKey)}</Badge>;
}

export function ItemStatusBadge({ status }: { status: ItemStatus }) {
  return <StatusBadge status={status} prefix="status" />;
}

export function ItemThumb({ item, size = 44, className }: { item: Pick<GoldItem, "photo" | "type"> & { code?: string }; size?: number; className?: string }) {
  const url = photoUrl(item.photo);
  return (
    <div
      className={cn("shrink-0 overflow-hidden rounded-lg border bg-gold-soft", className)}
      style={{ width: size, height: size }}
    >
      {url ? (
        <img src={url} alt="" loading="lazy" className="h-full w-full object-cover" width={size} height={size} />
      ) : (
        <div className="flex h-full w-full items-center justify-center text-gold">
          <Gem style={{ width: size * 0.4, height: size * 0.4 }} aria-hidden />
        </div>
      )}
    </div>
  );
}

export function useTypeLabel() {
  const { t } = useI18n();
  return (type: ItemType) => t(`type.${type}` as DictKey);
}

export function PageHeader({ title, description, actions, className }: { title: string; description?: ReactNode; actions?: ReactNode; className?: string }) {
  return (
    <div className={cn("mb-5 flex flex-wrap items-end justify-between gap-3", className)}>
      <div className="min-w-0">
        <h1 className="text-xl font-semibold text-foreground">{title}</h1>
        {description && <p className="mt-0.5 text-sm text-muted-foreground">{description}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  );
}

export function SectionTitle({ children, actions }: { children: ReactNode; actions?: ReactNode }) {
  return (
    <div className="mb-3 flex items-center justify-between gap-2">
      <h2 className="text-[0.9375rem] font-semibold text-foreground">{children}</h2>
      {actions}
    </div>
  );
}

export function EmptyState({ icon: Icon = Info, title, children, className }: { icon?: typeof Info; title: string; children?: ReactNode; className?: string }) {
  return (
    <div className={cn("flex flex-col items-center justify-center gap-2 px-6 py-10 text-center", className)}>
      <div className="flex h-10 w-10 items-center justify-center rounded-full bg-secondary text-muted-foreground">
        <Icon className="h-5 w-5" aria-hidden />
      </div>
      <p className="font-medium text-foreground">{title}</p>
      {children && <div className="max-w-sm text-sm text-muted-foreground">{children}</div>}
    </div>
  );
}

/** Labels a boundary where a real integration would plug in (never presented as live). */
export function DemoNote({ children, className }: { children: ReactNode; className?: string }) {
  return (
    <div className={cn("flex items-start gap-2 rounded-lg border border-dashed border-gold/50 bg-gold-soft/60 px-3 py-2 text-xs text-foreground/80", className)}>
      <Info className="mt-0.5 h-3.5 w-3.5 shrink-0 text-gold" aria-hidden />
      <div>{children}</div>
    </div>
  );
}

export function NoAccess() {
  const { tx } = useI18n();
  return (
    <div className="panel">
      <EmptyState icon={Lock} title={tx("لا تملك صلاحية الوصول لهذه الصفحة", "You don't have access to this page")}>
        {tx("تواصل مع مدير المحل لتعديل صلاحيات الحساب.", "Ask the shop manager to update this account's permissions.")}
      </EmptyState>
    </div>
  );
}

export function Barcode({ value, height = 44, width = 1.6, fontSize = 12, displayValue = true, className }: { value: string; height?: number; width?: number; fontSize?: number; displayValue?: boolean; className?: string }) {
  const ref = useRef<SVGSVGElement>(null);
  useEffect(() => {
    if (!ref.current) return;
    try {
      JsBarcode(ref.current, value, { format: "CODE128", height, width, fontSize, margin: 0, displayValue, font: "monospace", textMargin: 2, background: "transparent" });
    } catch (e) {
      console.error("Barcode render failed", e);
    }
  }, [value, height, width, fontSize, displayValue]);
  return <svg ref={ref} className={className} role="img" aria-label={`Code 128: ${value}`} />;
}

export function KV({ label, children, className }: { label: string; children: ReactNode; className?: string }) {
  return (
    <div className={cn("flex items-baseline justify-between gap-3 py-1.5 text-sm", className)}>
      <span className="text-muted-foreground">{label}</span>
      <span className="text-end text-foreground">{children}</span>
    </div>
  );
}
