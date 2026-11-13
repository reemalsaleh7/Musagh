import {
  ArrowLeftRight,
  Building2,
  CreditCard,
  History,
  LayoutDashboard,
  LifeBuoy,
  Package,
  ReceiptText,
  ScanBarcode,
  Settings,
  Sparkles,
  Store,
  Undo2,
  UserCircle,
  RefreshCcw,
} from "lucide-react";
import type { Account } from "@/lib/demo/types";
import type { DictKey } from "@/lib/i18n/dict";

export interface NavItem {
  to: string;
  label: DictKey;
  icon: typeof LayoutDashboard;
}

export function navFor(account: Account): NavItem[] {
  if (account.role === "admin") {
    return [
      { to: "/admin", label: "nav.overview", icon: LayoutDashboard },
      { to: "/admin/shops", label: "nav.shops", icon: Store },
      { to: "/admin/renewals", label: "nav.renewals", icon: RefreshCcw },
      { to: "/support", label: "nav.support", icon: LifeBuoy },
      { to: "/account", label: "nav.account", icon: UserCircle },
    ];
  }
  if (account.role === "manager") {
    return [
      { to: "/overview", label: "nav.overview", icon: LayoutDashboard },
      { to: "/sales", label: "nav.sales", icon: ScanBarcode },
      { to: "/inventory", label: "nav.inventory", icon: Package },
      { to: "/transfers", label: "nav.transfers", icon: ArrowLeftRight },
      { to: "/invoices", label: "nav.invoices", icon: ReceiptText },
      { to: "/returns", label: "nav.returnsApprovals", icon: Undo2 },
      { to: "/branches", label: "nav.branches", icon: Building2 },
      { to: "/insights", label: "nav.insights", icon: Sparkles },
      { to: "/activity", label: "nav.activity", icon: History },
      { to: "/support", label: "nav.support", icon: LifeBuoy },
      { to: "/subscription", label: "nav.subscription", icon: CreditCard },
      { to: "/settings", label: "nav.settings", icon: Settings },
    ];
  }
  const p = account.permissions;
  const items: NavItem[] = [];
  if (p.sales) items.push({ to: "/sales", label: "nav.sales", icon: ScanBarcode });
  items.push({ to: "/inventory", label: "nav.inventory", icon: Package });
  if (p.transfers) items.push({ to: "/transfers", label: "nav.transfers", icon: ArrowLeftRight });
  items.push({ to: "/invoices", label: "nav.invoices", icon: ReceiptText });
  if (p.sales) items.push({ to: "/returns", label: "nav.returns", icon: Undo2 });
  if (p.support) items.push({ to: "/support", label: "nav.support", icon: LifeBuoy });
  return items;
}

export function activeNav(items: NavItem[], pathname: string) {
  return [...items].sort((a, b) => b.to.length - a.to.length).find((i) => pathname === i.to || pathname.startsWith(i.to + "/"));
}
