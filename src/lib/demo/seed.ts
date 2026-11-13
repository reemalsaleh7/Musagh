import { bhdToFils, gramsToMg, roundDiv } from "../money";
import type { Karat, MakingBasis } from "../pricing";
import { buildQuote } from "./quote";
import type {
  Account,
  ActivityLog,
  Branch,
  DemoState,
  GoldItem,
  GoldRate,
  ItemType,
  PaymentMethod,
  Permissions,
  ReturnRequest,
  Sale,
  ShopSettings,
  Transfer,
} from "./types";

export const DEMO_VERSION = 3;
export const SHOP_ID = "shop_zain";
export const BRANCH = { manama: "br_manama", riffa: "br_riffa", muharraq: "br_muharraq" } as const;
export const ACCOUNT = {
  manager: "acc_manager",
  manama: "acc_manama",
  riffa: "acc_riffa",
  muharraq: "acc_muharraq",
  admin: "acc_admin",
} as const;
export const DEMO_SCAN_CODE = "MS-10003";
export const DEMO_RATE_SOURCE = "Musagh demo feed (simulated)";

function mulberry32(seed: number) {
  return () => {
    seed |= 0;
    seed = (seed + 0x6d2b79f5) | 0;
    let t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

const allPerms: Permissions = { inventory: true, transfers: true, sales: true, invoicePrint: true, support: true };

export function iso(ms: number) {
  return new Date(ms).toISOString();
}

/** Builds a fresh, internally consistent demo dataset relative to `now`. */
export function seedDemo(now = Date.now()): DemoState {
  const H = 3600_000;
  const D = 24 * H;
  const rand = mulberry32(20261111);
  const activity: ActivityLog[] = [];
  let logSeq = 0;
  const log = (a: Omit<ActivityLog, "id">) => activity.push({ id: `log_${++logSeq}`, ...a });

  const shopCreated = iso(now - 330 * D);
  const shops: DemoState["shops"] = [
    {
      id: SHOP_ID,
      name: { ar: "دار الزين للذهب والمجوهرات", en: "Dar Al Zain Gold & Jewellery" },
      crNumber: "154872-1",
      address: { ar: "مجمع 304، طريق 383، المنامة، مملكة البحرين", en: "Block 304, Road 383, Manama, Kingdom of Bahrain" },
      phone: "+973 1722 8800",
      email: "info@daralzain-demo.bh",
      status: "active",
      createdAt: shopCreated,
    },
    {
      id: "shop_noor",
      name: { ar: "مجوهرات النور", en: "Al Noor Jewellers" },
      crNumber: "98231-4",
      address: { ar: "شارع الشيخ عبدالله، المحرق", en: "Shaikh Abdulla Avenue, Muharraq" },
      phone: "+973 1734 2210",
      email: "contact@alnoor-demo.bh",
      status: "active",
      createdAt: iso(now - 200 * D),
    },
    {
      id: "shop_seef",
      name: { ar: "بيت السيف للذهب", en: "Seef Gold House" },
      crNumber: "171904-2",
      address: { ar: "ضاحية السيف، المنامة", en: "Seef District, Manama" },
      phone: "+973 1758 0099",
      email: "hello@seefgold-demo.bh",
      status: "pending_activation",
      createdAt: iso(now - 2 * D),
    },
  ];

  const branches: Branch[] = [
    {
      id: BRANCH.manama,
      shopId: SHOP_ID,
      name: { ar: "فرع المنامة", en: "Manama Branch" },
      address: { ar: "سوق الذهب، باب البحرين، المنامة", en: "Gold Souq, Bab Al Bahrain, Manama" },
      phone: "+973 1722 8801",
      discountLimitBp: 300,
      active: true,
    },
    {
      id: BRANCH.riffa,
      shopId: SHOP_ID,
      name: { ar: "فرع الرفاع", en: "Riffa Branch" },
      address: { ar: "شارع الرفاع، الرفاع الشرقي", en: "Riffa Avenue, East Riffa" },
      phone: "+973 1777 4402",
      discountLimitBp: 200,
      active: true,
    },
    {
      id: BRANCH.muharraq,
      shopId: SHOP_ID,
      name: { ar: "فرع المحرق", en: "Muharraq Branch" },
      address: { ar: "سوق القيصرية، المحرق", en: "Qaisariya Souq, Muharraq" },
      phone: "+973 1732 5503",
      discountLimitBp: 250,
      active: true,
    },
  ];

  const accounts: Account[] = [
    {
      id: ACCOUNT.manager,
      role: "manager",
      shopId: SHOP_ID,
      branchId: null,
      branchIds: [BRANCH.manama, BRANCH.riffa, BRANCH.muharraq],
      displayName: { ar: "مريم الزين", en: "Maryam Al Zain" },
      email: "maryam@daralzain-demo.bh",
      phone: "+973 3300 1122",
      status: "active",
      permissions: allPerms,
      createdAt: shopCreated,
    },
    ...[
      [ACCOUNT.manama, BRANCH.manama, "فرع المنامة", "Manama Branch", "manama", allPerms],
      [ACCOUNT.riffa, BRANCH.riffa, "فرع الرفاع", "Riffa Branch", "riffa", allPerms],
      [
        ACCOUNT.muharraq,
        BRANCH.muharraq,
        "فرع المحرق",
        "Muharraq Branch",
        "muharraq",
        { ...allPerms, inventory: false },
      ],
    ].map(
      ([id, branchId, ar, en, slug, permissions]) =>
        ({
          id,
          role: "branch",
          shopId: SHOP_ID,
          branchId,
          displayName: { ar: `حساب ${ar}`, en: `${en} account` },
          email: `${slug}@daralzain-demo.bh`,
          status: "active",
          permissions,
          createdAt: shopCreated,
        }) as Account,
    ),
    {
      id: ACCOUNT.admin,
      role: "admin",
      shopId: null,
      branchId: null,
      displayName: { ar: "إدارة منصة مُصاغ", en: "Musagh Platform Admin" },
      email: "admin@musagh-demo.bh",
      status: "active",
      permissions: allPerms,
      createdAt: iso(now - 400 * D),
    },
    {
      id: "acc_noor_mgr",
      role: "manager",
      shopId: "shop_noor",
      branchId: null,
      branchIds: [],
      displayName: { ar: "خالد النعيمي", en: "Khalid Al Nuaimi" },
      email: "khalid@alnoor-demo.bh",
      phone: "+973 3611 4455",
      status: "active",
      permissions: allPerms,
      createdAt: iso(now - 200 * D),
    },
    {
      id: "acc_seef_mgr",
      role: "manager",
      shopId: "shop_seef",
      branchId: null,
      branchIds: [],
      displayName: { ar: "نورة الكعبي", en: "Noora Al Kaabi" },
      email: "noora@seefgold-demo.bh",
      phone: "+973 3922 7788",
      status: "invited",
      activationToken: "act_seef_demo_7f3k9q",
      permissions: allPerms,
      createdAt: iso(now - 2 * D),
    },
  ];

  const settings: ShopSettings[] = [
    {
      shopId: SHOP_ID,
      makingDefault: { basis: "per_gram", value: 2500 },
      feesDefaultFils: 500,
      tax: { enabled: true, rateBp: 1000, base: "value_add" },
      currency: "BHD",
      rounding: "half_up_fils",
      rateRefreshMinutes: 60,
      rateMaxAgeHours: 24,
      returnWindowHours: 72,
      rateProvider: "demo",
    },
  ];

  // ── Gold rates: 150 days of daily demo quotes (24K + 21K), latest one 25 minutes ago ──
  const rates: GoldRate[] = [];
  let p24 = 44.6;
  const days = 150;
  for (let d = days; d >= 1; d--) {
    p24 = p24 * (1 + (rand() - 0.47) * 0.012);
    const at = startOfBahrainDay(now - d * D) + 9 * H;
    pushRate(rates, p24, at);
  }
  p24 = p24 * 1.002;
  pushRate(rates, p24, now - 25 * 60_000);

  // ── Items ──
  type Spec = [ItemType, Karat, number, string, string, string, number?, MakingBasis?];
  const photo: Record<ItemType, string[]> = {
    ring: ["ring-1", "ring-2"],
    bracelet: ["bracelet-1", "bracelet-2"],
    necklace: ["necklace-1", "necklace-2"],
    earrings: ["earrings-1", "earrings-2"],
  };
  const desc: Record<string, [string, string]> = {
    filigree_ring: ["خاتم مخرّم بنقشة زهرة", "Filigree flower ring"],
    solitaire_ring: ["خاتم سوليتير بفص أبيض", "Solitaire ring with white stone"],
    band_ring: ["دبلة ناعمة", "Classic plain band"],
    engraved_bangle: ["بنجري محفور بنقوش هندسية", "Engraved geometric bangle"],
    link_bracelet: ["إسوارة سلسلة خليجية", "Gulf link bracelet"],
    slim_bangle: ["بنجري ناعم", "Slim bangle"],
    pendant_necklace: ["عقد بدلاية ناعمة", "Pendant necklace"],
    coin_choker: ["قلادة تراثية بالجنيهات", "Heritage coin choker"],
    chain_necklace: ["سلسلة كارتير", "Cartier chain necklace"],
    crescent_earrings: ["حلق هلال متدلٍ", "Crescent drop earrings"],
    hoop_earrings: ["حلق دائري مطروق", "Hammered hoop earrings"],
    stud_earrings: ["حلق صغير مثبت", "Petite stud earrings"],
  };
  const photoFor: Record<string, string> = {
    filigree_ring: "ring-1",
    solitaire_ring: "ring-2",
    band_ring: "ring-1",
    engraved_bangle: "bracelet-1",
    link_bracelet: "bracelet-2",
    slim_bangle: "bracelet-1",
    pendant_necklace: "necklace-1",
    coin_choker: "necklace-2",
    chain_necklace: "necklace-1",
    crescent_earrings: "earrings-1",
    hoop_earrings: "earrings-2",
    stud_earrings: "earrings-1",
  };
  void photo;
  const suppliers = ["Al Fardan Wholesale", "Gulf Craft Gold LLC", "Dubai Gold Atelier", "Bahrain Goldsmiths Co."];
  // [type, karat, grams, descKey, branch, supplier, makingValue?, basis?]
  const specs: Spec[] = [
    // Manama (stock)
    ["ring", 21, 4.85, "filigree_ring", BRANCH.manama, suppliers[0]],
    ["ring", 18, 2.62, "solitaire_ring", BRANCH.manama, suppliers[2], 35000, "per_item"],
    ["bracelet", 22, 18.4, "engraved_bangle", BRANCH.manama, suppliers[1], 3000],
    ["bracelet", 21, 22.75, "link_bracelet", BRANCH.manama, suppliers[0]],
    ["necklace", 21, 9.3, "pendant_necklace", BRANCH.manama, suppliers[1]],
    ["necklace", 22, 48.6, "coin_choker", BRANCH.manama, suppliers[3], 3500],
    ["earrings", 18, 3.4, "crescent_earrings", BRANCH.manama, suppliers[2], 1200, "percent_gold"],
    ["earrings", 21, 6.15, "hoop_earrings", BRANCH.manama, suppliers[0]],
    ["bracelet", 21, 12.2, "slim_bangle", BRANCH.manama, suppliers[3]],
    // Riffa (stock)
    ["ring", 21, 5.4, "band_ring", BRANCH.riffa, suppliers[0]],
    ["bracelet", 21, 24.1, "link_bracelet", BRANCH.riffa, suppliers[0]],
    ["necklace", 18, 7.25, "chain_necklace", BRANCH.riffa, suppliers[2], 1500, "percent_gold"],
    ["earrings", 22, 5.8, "hoop_earrings", BRANCH.riffa, suppliers[1], 3000],
    ["bracelet", 22, 16.9, "engraved_bangle", BRANCH.riffa, suppliers[1], 3000],
    ["ring", 18, 3.1, "solitaire_ring", BRANCH.riffa, suppliers[2], 32000, "per_item"],
    ["necklace", 21, 11.45, "pendant_necklace", BRANCH.riffa, suppliers[3]],
    // Muharraq (stock)
    ["necklace", 22, 52.3, "coin_choker", BRANCH.muharraq, suppliers[3], 3500],
    ["bracelet", 21, 13.05, "slim_bangle", BRANCH.manama, suppliers[0]], // later transferred to Muharraq
    ["earrings", 21, 2.95, "stud_earrings", BRANCH.muharraq, suppliers[0]],
    ["ring", 22, 6.2, "filigree_ring", BRANCH.muharraq, suppliers[1], 3000],
    ["bracelet", 18, 9.8, "link_bracelet", BRANCH.muharraq, suppliers[2], 1500, "percent_gold"],
    ["earrings", 22, 4.4, "crescent_earrings", BRANCH.muharraq, suppliers[1], 3000],
    // Transit / inspection candidates
    ["bracelet", 21, 19.6, "link_bracelet", BRANCH.riffa, suppliers[0]], // in transit → Manama
    ["ring", 21, 12.1, "band_ring", BRANCH.muharraq, suppliers[0]], // issue reported → Riffa
    // Sold history (24+)
    ["ring", 21, 4.2, "filigree_ring", BRANCH.manama, suppliers[0]],
    ["bracelet", 21, 21.3, "link_bracelet", BRANCH.manama, suppliers[0]],
    ["necklace", 21, 8.75, "pendant_necklace", BRANCH.manama, suppliers[1]],
    ["earrings", 21, 5.9, "hoop_earrings", BRANCH.manama, suppliers[0]],
    ["bracelet", 22, 17.2, "engraved_bangle", BRANCH.manama, suppliers[1], 3000],
    ["ring", 18, 2.8, "solitaire_ring", BRANCH.manama, suppliers[2], 35000, "per_item"],
    ["necklace", 22, 45.9, "coin_choker", BRANCH.riffa, suppliers[3], 3500],
    ["bracelet", 21, 23.4, "link_bracelet", BRANCH.riffa, suppliers[0]],
    ["earrings", 18, 3.25, "crescent_earrings", BRANCH.riffa, suppliers[2], 1200, "percent_gold"],
    ["ring", 21, 5.05, "band_ring", BRANCH.riffa, suppliers[0]],
    ["bracelet", 21, 11.8, "slim_bangle", BRANCH.muharraq, suppliers[3]],
    ["necklace", 21, 10.2, "pendant_necklace", BRANCH.muharraq, suppliers[1]],
    ["earrings", 21, 3.15, "stud_earrings", BRANCH.muharraq, suppliers[0]],
    ["ring", 22, 6.6, "filigree_ring", BRANCH.muharraq, suppliers[1], 3000],
    ["bracelet", 21, 20.4, "link_bracelet", BRANCH.manama, suppliers[0]],
    ["earrings", 21, 6.4, "hoop_earrings", BRANCH.riffa, suppliers[0]],
    ["ring", 21, 4.7, "filigree_ring", BRANCH.riffa, suppliers[0]],
    ["necklace", 21, 9.9, "pendant_necklace", BRANCH.manama, suppliers[1]],
  ];
  const items: GoldItem[] = specs.map((s, i) => {
    const [type, karat, grams, key, branchId, supplier, mv, basis] = s;
    const weightMg = gramsToMg(grams);
    const makingBasis: MakingBasis = basis ?? "per_gram";
    const makingValue = mv ?? 2500;
    const registeredAt = now - (60 - (i % 20)) * D - (i % 7) * H;
    const rateAtPurchase = rateAt(rates, 24, iso(registeredAt));
    const purchaseRate = roundDiv(rateAtPurchase * karat, 24);
    const costFils = roundDiv(weightMg * purchaseRate, 1000) + roundDiv(weightMg * 900, 1000);
    const code = `MS-${10001 + i}`;
    const item: GoldItem = {
      id: `itm_${10001 + i}`,
      code,
      shopId: SHOP_ID,
      branchId,
      type,
      description: { ar: desc[key][0], en: desc[key][1] },
      photo: photoFor[key],
      karat,
      weightMg,
      supplier,
      costFils,
      makingBasis,
      makingValue,
      feesFils: type === "necklace" && grams > 40 ? 1500 : 500,
      status: "available",
      createdAt: iso(registeredAt),
      createdBy: accountForBranch(branchId),
    };
    log({
      at: item.createdAt,
      shopId: SHOP_ID,
      branchId,
      accountId: item.createdBy,
      action: "item_registered",
      recordType: "item",
      recordId: item.id,
      details: `${code} · ${karat}K · ${grams.toFixed(3)} g`,
    });
    return item;
  });
  const byCode = (code: string) => items.find((i) => i.code === code)!;

  // ── Sales ──
  const sales: Sale[] = [];
  const invoiceCounter: Record<string, number> = { [SHOP_ID]: 1040 };
  const shop = shops[0];
  const setting = settings[0];
  const makeSale = (
    codes: string[],
    branchId: string,
    atMs: number,
    method: PaymentMethod,
    discountFils = 0,
    customerName = "",
  ) => {
    const saleItems = codes.map(byCode);
    const at = iso(atMs);
    const q = buildQuote(rates, setting, saleItems, discountFils, at);
    const branch = branches.find((b) => b.id === branchId)!;
    const accountId = accountForBranch(branchId);
    const acc = accounts.find((a) => a.id === accountId)!;
    invoiceCounter[SHOP_ID] += 1;
    const sale: Sale = {
      id: `sale_${invoiceCounter[SHOP_ID]}`,
      invoiceNo: `INV-${invoiceCounter[SHOP_ID]}`,
      shopId: SHOP_ID,
      branchId,
      accountId,
      createdAt: at,
      paymentMethod: method,
      paymentRef: method === "cash" ? "" : method === "card" ? `AUTH-${400000 + sales.length * 137}` : `TRF-${880000 + sales.length * 71}`,
      paymentConfirmed: true,
      customerName,
      lines: q.lines.map((l, idx) => ({
        id: `line_${invoiceCounter[SHOP_ID]}_${idx + 1}`,
        itemId: l.item.id,
        itemCode: l.item.code,
        type: l.item.type,
        description: l.item.description,
        karat: l.item.karat,
        weightMg: l.item.weightMg,
        rateId: l.selected.rate.id,
        rateSource: l.selected.rate.source,
        rateFetchedAt: l.selected.rate.fetchedAt,
        karatRateFils: l.selected.karatRateFils,
        rateDerived: l.selected.derived,
        makingBasis: l.item.makingBasis,
        makingValue: l.item.makingValue,
        goldFils: l.goldFils,
        makingFils: l.makingFils,
        feesFils: l.feesFils,
        subtotalFils: l.subtotalFils,
        discountFils: l.discountFils,
        taxableFils: l.taxableFils,
        vatFils: l.vatFils,
        totalFils: l.totalFils,
        costFils: l.item.costFils,
      })),
      totals: q.totals,
      tax: setting.tax,
      discountApprovalId: null,
      idempotencyKey: `seed_${invoiceCounter[SHOP_ID]}`,
      shopSnapshot: { name: shop.name, crNumber: shop.crNumber, address: shop.address, phone: shop.phone, email: shop.email },
      branchSnapshot: { name: branch.name, address: branch.address, phone: branch.phone },
      accountSnapshot: acc.displayName,
    };
    saleItems.forEach((it) => (it.status = "sold"));
    sales.push(sale);
    log({
      at,
      shopId: SHOP_ID,
      branchId,
      accountId,
      action: "sale_completed",
      recordType: "sale",
      recordId: sale.id,
      details: `${sale.invoiceNo} · ${codes.join(", ")}`,
    });
    return sale;
  };

  const at = (daysAgo: number, hour: number) => startOfBahrainDay(now - daysAgo * D) + hour * H;
  makeSale(["MS-10025"], BRANCH.manama, at(34, 11), "cash");
  makeSale(["MS-10031"], BRANCH.riffa, at(31, 18), "card", 0, "Fatema A.");
  makeSale(["MS-10035", "MS-10037"], BRANCH.muharraq, at(27, 17), "cash");
  makeSale(["MS-10026"], BRANCH.manama, at(23, 19), "bank_transfer");
  makeSale(["MS-10032"], BRANCH.riffa, at(19, 12), "card");
  makeSale(["MS-10029"], BRANCH.manama, at(16, 20), "card", 1500);
  const refundedSale = makeSale(["MS-10036"], BRANCH.muharraq, at(12, 16), "cash");
  const inspectedSale = makeSale(["MS-10034"], BRANCH.riffa, at(9, 18), "card");
  makeSale(["MS-10027", "MS-10028"], BRANCH.manama, at(7, 11), "cash", 2000);
  const expiredSale = makeSale(["MS-10030"], BRANCH.manama, at(6, 19), "card", 0, "Ali H.");
  makeSale(["MS-10038"], BRANCH.muharraq, at(4, 13), "bank_transfer");
  makeSale(["MS-10033"], BRANCH.riffa, at(3, 20), "cash");
  const approvedSale = makeSale(["MS-10040"], BRANCH.riffa, now - 40 * H, "card", 0, "Huda M.");
  const openSale = makeSale(["MS-10041"], BRANCH.riffa, now - 30 * H, "cash");
  const pendingSale = makeSale(["MS-10039", "MS-10042"], BRANCH.manama, now - 20 * H, "card", 0, "Sara K.");
  void expiredSale;
  void openSale;

  // ── Returns ──
  const returns: ReturnRequest[] = [];
  const mkReturn = (sale: Sale, lineIdx: number, reason: string, hoursAfter: number): ReturnRequest => {
    const line = sale.lines[lineIdx];
    const r: ReturnRequest = {
      id: `ret_${returns.length + 1}`,
      shopId: SHOP_ID,
      saleId: sale.id,
      lineId: line.id,
      itemId: line.itemId,
      branchId: sale.branchId,
      reason,
      status: "pending",
      requestedBy: sale.accountId,
      requestedAt: iso(new Date(sale.createdAt).getTime() + hoursAfter * H),
      paidFils: line.totalFils,
    };
    returns.push(r);
    log({
      at: r.requestedAt,
      shopId: SHOP_ID,
      branchId: sale.branchId,
      accountId: sale.accountId,
      action: "return_requested",
      recordType: "return",
      recordId: r.id,
      details: `${sale.invoiceNo} · ${line.itemCode}`,
    });
    return r;
  };
  const decide = (r: ReturnRequest, approve: boolean, reason: string, hoursAfter: number) => {
    r.status = approve ? "approved" : "rejected";
    r.decision = { by: ACCOUNT.manager, at: iso(new Date(r.requestedAt).getTime() + hoursAfter * H), reason };
    log({
      at: r.decision.at,
      shopId: SHOP_ID,
      branchId: r.branchId,
      accountId: ACCOUNT.manager,
      action: "return_decided",
      recordType: "return",
      recordId: r.id,
      details: approve ? "approved" : "rejected",
    });
  };
  const refund = (
    r: ReturnRequest,
    condition: "good" | "needs_inspection",
    restock: boolean,
    hoursAfter: number,
  ) => {
    const s = sales.find((x) => x.id === r.saleId)!;
    r.status = "refunded";
    r.refund = {
      amountFils: r.paidFils,
      method: s.paymentMethod,
      condition,
      restock,
      by: r.branchId === BRANCH.muharraq ? ACCOUNT.muharraq : accountForBranch(r.branchId),
      at: iso(new Date(r.decision!.at).getTime() + hoursAfter * H),
    };
    const it = items.find((i) => i.id === r.itemId)!;
    it.status = restock ? "available" : "pending_inspection";
    log({
      at: r.refund.at,
      shopId: SHOP_ID,
      branchId: r.branchId,
      accountId: r.refund.by,
      action: "refund_completed",
      recordType: "return",
      recordId: r.id,
      details: `${(r.paidFils / 1000).toFixed(3)} BHD`,
    });
  };
  const r1 = mkReturn(refundedSale, 0, "Customer changed their mind (unworn)", 20);
  decide(r1, true, "Within policy, item unworn", 2);
  refund(r1, "good", true, 1);
  const r2 = mkReturn(inspectedSale, 0, "Clasp feels loose", 30);
  decide(r2, true, "Accept for inspection", 3);
  refund(r2, "needs_inspection", false, 1);
  const r3 = mkReturn(approvedSale, 0, "Size does not fit", 26);
  decide(r3, true, "Approved — size exchange not available", 2);
  mkReturn(pendingSale, 0, "Gift duplicate, tags intact", 18);

  // ── Transfers ──
  const transfers: Transfer[] = [];
  const t1Item = byCode("MS-10023");
  t1Item.status = "in_transit";
  transfers.push({
    id: "trf_1",
    shopId: SHOP_ID,
    itemId: t1Item.id,
    fromBranchId: BRANCH.riffa,
    toBranchId: BRANCH.manama,
    status: "in_transit",
    note: "Customer reserved at Manama",
    dispatchedBy: ACCOUNT.riffa,
    dispatchedAt: iso(now - 3 * H),
  });
  const t2Item = byCode("MS-10024");
  t2Item.status = "in_transit";
  transfers.push({
    id: "trf_2",
    shopId: SHOP_ID,
    itemId: t2Item.id,
    fromBranchId: BRANCH.muharraq,
    toBranchId: BRANCH.riffa,
    status: "issue_reported",
    note: "Stock balancing",
    dispatchedBy: ACCOUNT.muharraq,
    dispatchedAt: iso(now - 50 * H),
    issue: { reason: "Weight mismatch: label 12.100 g, shop scale 11.840 g", by: ACCOUNT.riffa, at: iso(now - 46 * H) },
  });
  const t3Item = byCode("MS-10018");
  t3Item.branchId = BRANCH.muharraq;
  transfers.push({
    id: "trf_3",
    shopId: SHOP_ID,
    itemId: t3Item.id,
    fromBranchId: BRANCH.manama,
    toBranchId: BRANCH.muharraq,
    status: "received",
    note: "",
    dispatchedBy: ACCOUNT.manama,
    dispatchedAt: iso(now - 10 * D - 4 * H),
    receivedBy: ACCOUNT.muharraq,
    receivedAt: iso(now - 10 * D),
  });
  for (const t of transfers) {
    log({ at: t.dispatchedAt, shopId: SHOP_ID, branchId: t.fromBranchId, accountId: t.dispatchedBy, action: "item_dispatched", recordType: "transfer", recordId: t.id, details: items.find((i) => i.id === t.itemId)!.code });
    if (t.receivedAt) log({ at: t.receivedAt, shopId: SHOP_ID, branchId: t.toBranchId, accountId: t.receivedBy!, action: "item_received", recordType: "transfer", recordId: t.id, details: items.find((i) => i.id === t.itemId)!.code });
    if (t.issue) log({ at: t.issue.at, shopId: SHOP_ID, branchId: t.toBranchId, accountId: t.issue.by, action: "transfer_issue", recordType: "transfer", recordId: t.id, details: t.issue.reason });
  }

  // ── Pending discount approval (Riffa, 6% vs 2% limit) ──
  const daItems = [byCode("MS-10011"), byCode("MS-10013")];
  const daQuote = buildQuote(rates, setting, daItems, 0);
  const daDiscount = roundDiv(daQuote.totals.subtotalFils * 600, 10000);
  const discountApprovals: DemoState["discountApprovals"] = [
    {
      id: "dap_1",
      shopId: SHOP_ID,
      branchId: BRANCH.riffa,
      requestedBy: ACCOUNT.riffa,
      requestedAt: iso(now - 35 * 60_000),
      itemIds: daItems.map((i) => i.id),
      discountFils: daDiscount,
      subtotalFils: daQuote.totals.subtotalFils,
      quoteKey: `${BRANCH.riffa}|${daItems.map((i) => i.id).sort().join(",")}|${daDiscount}`,
      note: "Returning customer buying a set",
      status: "pending",
    },
  ];
  log({ at: iso(now - 35 * 60_000), shopId: SHOP_ID, branchId: BRANCH.riffa, accountId: ACCOUNT.riffa, action: "discount_requested", recordType: "discount", recordId: "dap_1", details: "6.00%" });

  // ── Support ──
  const tickets: DemoState["tickets"] = [
    {
      id: "tkt_1",
      number: "T-1001",
      shopId: SHOP_ID,
      branchId: BRANCH.manama,
      accountId: ACCOUNT.manama,
      subject: "Scanner reads some labels twice",
      description: "The USB scanner at counter 2 sometimes enters the same code twice when the label is wrinkled.",
      screenshots: [],
      status: "in_progress",
      createdAt: iso(now - 3 * D),
      updatedAt: iso(now - 2 * D),
      replies: [
        { id: "rep_1", by: ACCOUNT.admin, role: "admin", at: iso(now - 2 * D), message: "Thanks — duplicate scans are ignored by the system, but please send the scanner model so we can share the recommended suffix settings." },
      ],
    },
    {
      id: "tkt_2",
      number: "T-1002",
      shopId: SHOP_ID,
      branchId: BRANCH.riffa,
      accountId: ACCOUNT.riffa,
      subject: "Invoice printer cuts the footer",
      description: "The signature area is cut off on our A4 printer.",
      screenshots: [],
      status: "open",
      createdAt: iso(now - 6 * H),
      updatedAt: iso(now - 6 * H),
      replies: [],
    },
    {
      id: "tkt_3",
      number: "T-1003",
      shopId: SHOP_ID,
      branchId: null,
      accountId: ACCOUNT.manager,
      subject: "Adding a fourth branch",
      description: "We plan to open in Seef next quarter. Is a new branch account included in our plan?",
      screenshots: [],
      status: "resolved",
      createdAt: iso(now - 14 * D),
      updatedAt: iso(now - 13 * D),
      replies: [
        { id: "rep_2", by: ACCOUNT.admin, role: "admin", at: iso(now - 13 * D), message: "Yes, the Professional plan includes up to five branches. You can add it from Branches & Access." },
      ],
    },
  ];

  const subscriptions: DemoState["subscriptions"] = [
    { id: "sub_zain", shopId: SHOP_ID, plan: "professional", startDate: iso(now - 340 * D), endDate: iso(now + 25 * D), status: "expiring" },
    { id: "sub_noor", shopId: "shop_noor", plan: "basic", startDate: iso(now - 200 * D), endDate: iso(now + 165 * D), status: "active" },
    { id: "sub_seef", shopId: "shop_seef", plan: "professional", startDate: iso(now + 1 * D), endDate: iso(now + 366 * D), status: "pending" },
  ];
  const renewals: DemoState["renewals"] = [
    { id: "ren_1", shopId: SHOP_ID, subscriptionId: "sub_zain", plan: "professional", months: 12, note: "Please renew for another year.", status: "pending", createdAt: iso(now - 2 * D) },
  ];
  log({ at: iso(now - 2 * D), shopId: SHOP_ID, branchId: null, accountId: ACCOUNT.manager, action: "renewal_requested", recordType: "renewal", recordId: "ren_1", details: "Professional · 12 months" });
  log({ at: iso(now - 2 * D), shopId: "shop_seef", branchId: null, accountId: ACCOUNT.admin, action: "shop_registered", recordType: "shop", recordId: "shop_seef", details: "Seef Gold House" });

  activity.sort((a, b) => b.at.localeCompare(a.at));

  return {
    version: DEMO_VERSION,
    rev: 1,
    seededAt: iso(now),
    shops,
    branches,
    accounts,
    subscriptions,
    renewals,
    items,
    rates,
    sales,
    transfers,
    returns,
    discountApprovals,
    tickets,
    activity,
    settings,
    displaySessions: [],
    forecasts: [],
    counters: { invoice: invoiceCounter, item: 10001 + specs.length, ticket: 1003 },
  };
}

function accountForBranch(branchId: string) {
  return branchId === BRANCH.manama ? ACCOUNT.manama : branchId === BRANCH.riffa ? ACCOUNT.riffa : ACCOUNT.muharraq;
}

export function pushRate(rates: GoldRate[], p24Bhd: number, atMs: number, source = DEMO_RATE_SOURCE) {
  const p24Fils = bhdToFils(p24Bhd);
  const at = iso(atMs);
  const n = rates.length;
  rates.push({ id: `rate_${n + 1}_24`, karat: 24, currency: "BHD", unit: "g", pricePerUnitFils: p24Fils, source, fetchedAt: at, isDemo: true });
  // The demo feed also quotes 21K directly, so 21K items use it without converting twice.
  rates.push({ id: `rate_${n + 1}_21`, karat: 21, currency: "BHD", unit: "g", pricePerUnitFils: roundDiv(p24Fils * 21, 24), source, fetchedAt: at, isDemo: true });
}

function rateAt(rates: GoldRate[], karat: Karat, at: string) {
  const r = rates.filter((x) => x.karat === karat && x.fetchedAt <= at).sort((a, b) => b.fetchedAt.localeCompare(a.fetchedAt))[0];
  return (r ?? rates.find((x) => x.karat === karat)!).pricePerUnitFils;
}

/** UTC ms for 00:00 Asia/Bahrain (UTC+3, no DST) of the given instant. */
export function startOfBahrainDay(ms: number) {
  const offset = 3 * 3600_000;
  return Math.floor((ms + offset) / 86400_000) * 86400_000 - offset;
}
