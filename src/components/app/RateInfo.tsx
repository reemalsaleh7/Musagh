import { RefreshCw } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { useI18n } from "@/lib/i18n";
import { useDemoState } from "@/lib/demo/store";
import { refreshDemoRates, settingsFor } from "@/lib/demo/actions";
import { rateHealth } from "@/lib/demo/quote";
import { selectRate, type Karat } from "@/lib/pricing";
import { useSession } from "@/lib/session";
import { Money } from "./primitives";
import { cn } from "@/lib/utils";
import { toast } from "sonner";

/** Compact strip with the latest rate for selected karats, source and update time. */
export function RateStrip({ karats = [24, 22, 21, 18], className, showRefresh = true }: { karats?: Karat[]; className?: string; showRefresh?: boolean }) {
  const s = useDemoState();
  const ctx = useSession();
  const { t, tx, fmt } = useI18n();
  const shopId = ctx?.shop?.id ?? "shop_zain";
  const settings = settingsFor(s, shopId);
  const latest = selectRate(s.rates, 24);
  const health = rateHealth(latest?.rate.fetchedAt ?? null, settings);
  return (
    <div className={cn("panel flex flex-wrap items-center gap-x-5 gap-y-2 px-4 py-2.5", className)}>
      <div className="flex items-center gap-2">
        <span className="text-xs font-medium text-muted-foreground">{t("price.rate")}</span>
        <Badge variant={health === "fresh" ? "success" : health === "stale" ? "warning" : "danger"}>{t(`rate.${health}`)}</Badge>
      </div>
      {karats.map((k) => {
        const sel = selectRate(s.rates, k);
        return (
          <div key={k} className="flex items-baseline gap-1.5 text-sm">
            <span className="font-semibold text-gold">{k}K</span>
            {sel ? <Money fils={sel.karatRateFils} plain className="font-medium" /> : <span>—</span>}
            <span className="text-xs text-muted-foreground">{tx("د.ب/غ", "BHD/g")}</span>
          </div>
        );
      })}
      <div className="ms-auto flex items-center gap-3 text-xs text-muted-foreground">
        <span>
          {t("rate.source")}: {t("rate.demoFeed")}
        </span>
        {latest && (
          <span className="num">
            {t("rate.updated")}: {fmt.dateTime(latest.rate.fetchedAt)}
          </span>
        )}
        {showRefresh && ctx && (
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={t("rate.refresh")}
            title={t("rate.refresh")}
            onClick={() => {
              refreshDemoRates(ctx.account.id);
              toast.success(tx("تم جلب سعر تجريبي جديد", "Fetched a new demo rate"));
            }}
          >
            <RefreshCw />
          </Button>
        )}
      </div>
    </div>
  );
}
