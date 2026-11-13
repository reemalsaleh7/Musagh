import { createFileRoute, Outlet, redirect } from "@tanstack/react-router";
import { AppShell } from "@/components/app/AppShell";
import { getSession } from "@/lib/session";

export const Route = createFileRoute("/_workspace")({
  ssr: false,
  beforeLoad: () => {
    if (!getSession()) throw redirect({ to: "/" });
  },
  component: WorkspaceLayout,
});

function WorkspaceLayout() {
  return (
    <AppShell>
      <Outlet />
    </AppShell>
  );
}
