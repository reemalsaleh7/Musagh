import { useEffect, useState, type ReactNode } from "react";
import { Link, useNavigate, useRouterState } from "@tanstack/react-router";
import { Bell, Building2, ChevronsLeft, ChevronsRight, Languages, LogOut, Menu, RotateCcw, UserRound } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Sheet, SheetContent, SheetTitle } from "@/components/ui/sheet";
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from "@/components/ui/alert-dialog";
import { Logo } from "./Logo";
import { activeNav, navFor, type NavItem } from "./nav";
import { noticesFor } from "./notifications";
import { useI18n } from "@/lib/i18n";
import { setActiveBranch, signOut, useSession, type SessionContext } from "@/lib/session";
import { resetDemo, useDemoState } from "@/lib/demo/store";
import { refreshDemoRates, settingsFor } from "@/lib/demo/actions";
import type { DictKey } from "@/lib/i18n/dict";
import { cn } from "@/lib/utils";

function useDemoRateFeed(ctx: SessionContext | null) {
  const state = useDemoState();
  useEffect(() => {
    if (!ctx?.shop) return;
    const settings = state.settings.find((s) => s.shopId === ctx.shop!.id);
    if (!settings) return;
    const check = () => {
      const latest = state.rates.reduce((m, r) => (r.fetchedAt > m ? r.fetchedAt : m), "");
      const ageMin = (Date.now() - new Date(latest).getTime()) / 60000;
      if (ageMin >= settings.rateRefreshMinutes) refreshDemoRates(null);
    };
    check();
    const id = window.setInterval(check, 60_000);
    return () => window.clearInterval(id);
  }, [ctx?.shop, state.rates, state.settings]);
}

export function AppShell({ children }: { children: ReactNode }) {
  const ctx = useSession();
  const i18n = useI18n();
  const { t, tx, L, lang, setLang } = i18n;
  const pathname = useRouterState({ select: (s) => s.location.pathname });
  const navigate = useNavigate();
  const state = useDemoState();
  const [collapsed, setCollapsed] = useState(false);
  const [mobileOpen, setMobileOpen] = useState(false);
  const [confirmReset, setConfirmReset] = useState(false);
  useDemoRateFeed(ctx);

  useEffect(() => {
    setCollapsed(window.localStorage.getItem("musagh.sidebar") === "collapsed");
  }, []);
  useEffect(() => setMobileOpen(false), [pathname]);

  if (!ctx) return null;
  const { account, shop, branch, branches } = ctx;
  const items = navFor(account);
  const current = activeNav(items, pathname);
  const notices = noticesFor(state, account);
  void settingsFor;

  const toggle = () => {
    const next = !collapsed;
    setCollapsed(next);
    window.localStorage.setItem("musagh.sidebar", next ? "collapsed" : "expanded");
  };

  const CollapseIcon = (lang === "ar") !== collapsed ? ChevronsRight : ChevronsLeft;

  return (
    <div className="flex min-h-screen w-full bg-background">
      {/* Desktop sidebar */}
      <aside
        className={cn(
          "no-print sticky top-0 hidden h-screen shrink-0 flex-col bg-sidebar text-sidebar-foreground transition-[width] duration-200 lg:flex",
          collapsed ? "w-[72px]" : "w-[248px]",
        )}
      >
        <div className={cn("flex h-[72px] items-center border-b border-sidebar-border", collapsed ? "justify-center px-2" : "px-5")}>
          <Link to="/" aria-label="Musagh">
            {collapsed ? <Logo symbolOnly className="h-9 w-9" /> : <Logo className="h-11 w-auto" />}
          </Link>
        </div>
        <SidebarNav items={items} current={current} collapsed={collapsed} />
        <div className="border-t border-sidebar-border p-2">
          <button
            type="button"
            onClick={toggle}
            className="flex h-9 w-full items-center gap-2 rounded-lg px-3 text-sm text-sidebar-muted hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"
            aria-label={collapsed ? tx("توسيع القائمة", "Expand sidebar") : tx("طي القائمة", "Collapse sidebar")}
          >
            <CollapseIcon className="h-4 w-4 shrink-0" />
            {!collapsed && <span>{tx("طي القائمة", "Collapse")}</span>}
          </button>
        </div>
      </aside>

      {/* Mobile sidebar */}
      <Sheet open={mobileOpen} onOpenChange={setMobileOpen}>
        <SheetContent side={lang === "ar" ? "right" : "left"} className="w-[260px] border-0 bg-sidebar p-0 text-sidebar-foreground">
          <SheetTitle className="sr-only">{tx("القائمة", "Menu")}</SheetTitle>
          <div className="flex h-[72px] items-center border-b border-sidebar-border px-5">
            <Logo className="h-11 w-auto" />
          </div>
          <SidebarNav items={items} current={current} collapsed={false} />
        </SheetContent>
      </Sheet>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="no-print sticky top-0 z-30 flex h-14 items-center gap-2 border-b bg-panel/95 px-3 backdrop-blur-sm sm:px-5">
          <Button variant="ghost" size="icon" className="lg:hidden" onClick={() => setMobileOpen(true)} aria-label={tx("فتح القائمة", "Open menu")}>
            <Menu />
          </Button>
          <div className="min-w-0 flex-1">
            <div className="truncate text-[0.9375rem] font-semibold">{current ? t(current.label) : t("app.name")}</div>
            <div className="truncate text-xs text-muted-foreground">
              {account.role === "admin" ? t("role.admin") : L(shop?.name)}
            </div>
          </div>

          {account.role === "manager" && branches.length > 0 && (
            <Select value={branch?.id} onValueChange={(v) => setActiveBranch(v)}>
              <SelectTrigger className="h-9 w-auto min-w-[150px] gap-2 bg-card" aria-label={tx("الفرع النشط", "Active branch")}>
                <Building2 className="h-4 w-4 text-muted-foreground" />
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {branches.map((b) => (
                  <SelectItem key={b.id} value={b.id}>
                    {L(b.name)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          )}
          {account.role === "branch" && branch && (
            <div className="hidden items-center gap-1.5 rounded-lg border bg-card px-3 py-1.5 text-sm sm:flex">
              <Building2 className="h-4 w-4 text-muted-foreground" />
              {L(branch.name)}
            </div>
          )}

          <Button
            variant="ghost"
            size="sm"
            className="h-9 gap-1.5"
            onClick={() => setLang(lang === "ar" ? "en" : "ar")}
            aria-label={t("common.language")}
          >
            <Languages />
            <span className="font-medium">{lang === "ar" ? "EN" : "عربي"}</span>
          </Button>

          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="icon" className="relative" aria-label={t("common.notifications")}>
                <Bell />
                {notices.length > 0 && (
                  <span className="num absolute end-1.5 top-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-primary px-1 text-[10px] font-semibold text-primary-foreground">
                    {notices.length}
                  </span>
                )}
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-80">
              <DropdownMenuLabel>{t("common.notifications")}</DropdownMenuLabel>
              <DropdownMenuSeparator />
              {notices.length === 0 && <div className="px-3 py-6 text-center text-sm text-muted-foreground">{t("common.noNotifications")}</div>}
              {notices.map((n) => (
                <DropdownMenuItem key={n.id} onSelect={() => navigate({ to: n.to })} className="flex flex-col items-start gap-0.5 py-2">
                  <span className="text-sm font-medium">{lang === "ar" ? n.title[0] : n.title[1]}</span>
                  <span className="flex w-full justify-between gap-2 text-xs text-muted-foreground">
                    <span className="ltr font-mono">{n.detail}</span>
                    <span className="num">{i18n.fmt.relative(n.at)}</span>
                  </span>
                </DropdownMenuItem>
              ))}
            </DropdownMenuContent>
          </DropdownMenu>

          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button variant="ghost" size="sm" className="h-9 gap-2 px-2" aria-label={tx("قائمة الحساب", "Account menu")}>
                <span className="flex h-7 w-7 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground">
                  <UserRound className="h-4 w-4" />
                </span>
                <span className="hidden max-w-[140px] truncate text-sm md:inline">{L(account.displayName)}</span>
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-64">
              <DropdownMenuLabel className="flex flex-col gap-0.5">
                <span>{L(account.displayName)}</span>
                <span className="ltr text-xs font-normal text-muted-foreground">{account.email}</span>
                <span className="text-xs font-normal text-gold">{t(`role.${account.role}` as DictKey)} · {t("demo.badge")}</span>
              </DropdownMenuLabel>
              <DropdownMenuSeparator />
              <DropdownMenuItem onSelect={() => navigate({ to: "/" })}>
                <UserRound /> {tx("تبديل حساب العرض", "Switch demo account")}
              </DropdownMenuItem>
              <DropdownMenuItem onSelect={() => setConfirmReset(true)}>
                <RotateCcw /> {t("demo.reset")}
              </DropdownMenuItem>
              <DropdownMenuSeparator />
              <DropdownMenuItem
                onSelect={() => {
                  signOut();
                  navigate({ to: "/", replace: true });
                }}
              >
                <LogOut /> {t("common.signOut")}
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </header>

        <main className="mx-auto w-full max-w-[1440px] flex-1 px-3 py-5 sm:px-5 lg:px-7">{children}</main>
      </div>

      <AlertDialog open={confirmReset} onOpenChange={setConfirmReset}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t("demo.reset")}</AlertDialogTitle>
            <AlertDialogDescription>
              {tx(
                "سيتم حذف جميع التغييرات التي أجريتها في هذا المتصفح وإعادة تحميل بيانات المحل التجريبية الأصلية. لا يمكن التراجع عن ذلك.",
                "All changes made in this browser will be discarded and the original sample shop data restored. This cannot be undone.",
              )}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{t("common.cancel")}</AlertDialogCancel>
            <AlertDialogAction
              className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
              onClick={() => {
                resetDemo();
                toast.success(tx("تمت إعادة ضبط بيانات العرض", "Demo data has been reset"));
              }}
            >
              {t("demo.reset")}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}

function SidebarNav({ items, current, collapsed }: { items: NavItem[]; current?: NavItem; collapsed: boolean }) {
  const { t, tx } = useI18n();
  return (
    <nav className="flex-1 overflow-y-auto px-2 py-3" aria-label={tx("التنقل الرئيسي", "Main navigation")}>
      <ul className="flex flex-col gap-0.5">
        {items.map((item) => {
          const active = current?.to === item.to;
          return (
            <li key={item.to}>
              <Link
                to={item.to}
                title={collapsed ? t(item.label) : undefined}
                aria-current={active ? "page" : undefined}
                className={cn(
                  "flex h-10 items-center gap-3 rounded-lg px-3 text-sm transition-colors",
                  collapsed && "justify-center px-0",
                  active
                    ? "bg-sidebar-primary font-medium text-sidebar-primary-foreground"
                    : "text-sidebar-foreground/85 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground",
                )}
              >
                <item.icon className="h-[18px] w-[18px] shrink-0" aria-hidden />
                {!collapsed && <span className="truncate">{t(item.label)}</span>}
              </Link>
            </li>
          );
        })}
      </ul>
    </nav>
  );
}
