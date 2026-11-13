import type { Account, DemoState } from "@/lib/demo/types";

export interface Notice {
  id: string;
  to: string;
  title: [string, string];
  detail: string;
  at: string;
}

export function noticesFor(s: DemoState, a: Account): Notice[] {
  const out: Notice[] = [];
  const code = (itemId: string) => s.items.find((i) => i.id === itemId)?.code ?? "";
  const bname = (id: string) => s.branches.find((b) => b.id === id)?.name.en ?? "";
  if (a.role === "manager") {
    const mine = (bid: string) => a.branchIds?.includes(bid);
    for (const d of s.discountApprovals.filter((d) => d.status === "pending" && mine(d.branchId)))
      out.push({ id: d.id, to: "/returns", title: ["طلب خصم يتجاوز الحد", "Discount above limit"], detail: bname(d.branchId), at: d.requestedAt });
    for (const r of s.returns.filter((r) => r.status === "pending" && mine(r.branchId)))
      out.push({ id: r.id, to: "/returns", title: ["طلب إرجاع بانتظار الموافقة", "Return awaiting approval"], detail: code(r.itemId), at: r.requestedAt });
    for (const t of s.transfers.filter((t) => t.status === "issue_reported" && mine(t.fromBranchId)))
      out.push({ id: t.id, to: "/transfers", title: ["مشكلة في تحويل", "Transfer issue reported"], detail: code(t.itemId), at: t.issue!.at });
    for (const r of s.renewals.filter((r) => r.shopId === a.shopId && r.processedAt))
      out.push({ id: r.id, to: "/subscription", title: ["تحديث على طلب التجديد", "Renewal request updated"], detail: r.status, at: r.processedAt! });
  } else if (a.role === "branch") {
    for (const t of s.transfers.filter((t) => t.status === "in_transit" && t.toBranchId === a.branchId))
      out.push({ id: t.id, to: "/transfers", title: ["تحويل وارد بانتظار الاستلام", "Incoming transfer to receive"], detail: code(t.itemId), at: t.dispatchedAt });
    for (const r of s.returns.filter((r) => r.status === "approved" && r.branchId === a.branchId))
      out.push({ id: r.id, to: "/returns", title: ["إرجاع معتمد بانتظار الاسترداد", "Approved return to refund"], detail: code(r.itemId), at: r.decision!.at });
    for (const d of s.discountApprovals.filter((d) => d.branchId === a.branchId && (d.status === "approved" || d.status === "rejected")))
      out.push({ id: d.id, to: "/sales", title: d.status === "approved" ? ["تمت الموافقة على الخصم", "Discount approved"] : ["تم رفض الخصم", "Discount rejected"], detail: "", at: d.decision!.at });
    for (const t of s.tickets.filter((t) => t.accountId === a.id && t.replies.at(-1)?.role === "admin"))
      out.push({ id: t.id, to: "/support", title: ["رد جديد من الدعم", "New support reply"], detail: t.number, at: t.replies.at(-1)!.at });
  } else {
    for (const r of s.renewals.filter((r) => r.status === "pending"))
      out.push({ id: r.id, to: "/admin/renewals", title: ["طلب تجديد جديد", "New renewal request"], detail: s.shops.find((x) => x.id === r.shopId)?.name.en ?? "", at: r.createdAt });
    for (const t of s.tickets.filter((t) => t.status === "open"))
      out.push({ id: t.id, to: "/support", title: ["تذكرة دعم مفتوحة", "Open support ticket"], detail: t.number, at: t.createdAt });
  }
  return out.sort((x, y) => y.at.localeCompare(x.at)).slice(0, 12);
}
