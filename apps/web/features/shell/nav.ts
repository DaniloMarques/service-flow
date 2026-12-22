import {
  Building2,
  ClipboardList,
  HardHat,
  LayoutDashboard,
  Settings,
  SquareKanban,
  User,
  Users,
  Wrench,
  type LucideIcon,
} from "lucide-react";

import { m } from "@/shared/i18n";

export type Role =
  "owner" | "administrator" | "dispatcher" | "technician" | "customer";
export type NavGroup = "operation" | "registers" | "settings";

export type NavItem = {
  key: string;
  label: (role: string) => string;
  href: string;
  icon: LucideIcon;
  group: NavGroup;
  /** Roles that see the item. The API is the real control (BR-PER-01). */
  roles: readonly Role[];
};

const OFFICE: readonly Role[] = ["owner", "administrator", "dispatcher"];
const ADMIN: readonly Role[] = ["owner", "administrator"];

// MVP items. Items of a future version (Agenda, Plano e assinatura) stay hidden (UX-05).
export const NAV_ITEMS: readonly NavItem[] = [
  {
    key: "dashboard",
    label: (role) => (role === "technician" ? m.nav.summary : m.nav.dashboard),
    href: "/dashboard",
    icon: LayoutDashboard,
    group: "operation",
    roles: [...OFFICE, "technician"],
  },
  {
    key: "work-orders",
    label: () => m.nav.workOrders,
    href: "/work-orders",
    icon: ClipboardList,
    group: "operation",
    roles: OFFICE,
  },
  {
    key: "board",
    label: () => m.nav.board,
    href: "/work-orders?view=board",
    icon: SquareKanban,
    group: "operation",
    roles: OFFICE,
  },
  {
    key: "my-work",
    label: () => m.nav.myWork,
    href: "/my-work",
    icon: ClipboardList,
    group: "operation",
    roles: ["technician"],
  },
  {
    key: "customers",
    label: () => m.nav.customers,
    href: "/customers",
    icon: Building2,
    group: "registers",
    roles: OFFICE,
  },
  {
    key: "services",
    label: () => m.nav.services,
    href: "/services",
    icon: Wrench,
    group: "registers",
    roles: OFFICE,
  },
  {
    key: "technicians",
    label: () => m.nav.technicians,
    href: "/technicians",
    icon: HardHat,
    group: "registers",
    roles: OFFICE,
  },
  {
    key: "users",
    label: () => m.nav.users,
    href: "/settings/users",
    icon: Users,
    group: "settings",
    roles: ADMIN,
  },
  {
    key: "company",
    label: () => m.nav.company,
    href: "/settings/company",
    icon: Settings,
    group: "settings",
    roles: ADMIN,
  },
];

/** Technician on a narrow screen: three fixed destinations instead of the sidebar. */
export const TECHNICIAN_BOTTOM_BAR: readonly {
  key: string;
  label: string;
  href: string;
  icon: LucideIcon;
}[] = [
  {
    key: "my-work",
    label: m.nav.myWork,
    href: "/my-work",
    icon: ClipboardList,
  },
  {
    key: "summary",
    label: m.nav.summary,
    href: "/dashboard",
    icon: LayoutDashboard,
  },
  { key: "profile", label: m.nav.profile, href: "/account", icon: User },
];

export const GROUP_LABELS: Record<NavGroup, string> = {
  operation: m.shell.groups.operation,
  registers: m.shell.groups.registers,
  settings: m.shell.groups.settings,
};

export function itemsFor(role: string): NavItem[] {
  return NAV_ITEMS.filter((item) =>
    (item.roles as readonly string[]).includes(role),
  );
}

/** Routes that exist as destinations but have no screen yet (shell placeholder) besides the nav items. */
export const EXTRA_PLACEHOLDER_ROUTES: Record<
  string,
  { title: string; roles: readonly Role[] }
> = {};

export type PlaceholderRoute = { title: string; roles: readonly Role[] };

const FIELD: readonly Role[] = [...OFFICE, "technician"];

/**
 * The inner screens of the MVP that have no page yet: create, edit and detail routes. Order matters:
 * `/new` is matched before the `[id]` pattern. Whoever builds one of these screens deletes its line here and
 * adds the page under app/(app); the API stays the real control of who may see what (BR-PER-01).
 */
const PLACEHOLDER_PATTERNS: readonly (PlaceholderRoute & {
  pattern: RegExp;
})[] = [
  { pattern: /^\/work-orders\/new$/, title: "Nova ordem", roles: OFFICE },
  {
    pattern: /^\/work-orders\/[^/]+\/edit$/,
    title: "Editar ordem",
    roles: OFFICE,
  },
  { pattern: /^\/work-orders\/[^/]+$/, title: "Ordem", roles: FIELD },
];

export function findPlaceholder(pathname: string): PlaceholderRoute | null {
  const extra = EXTRA_PLACEHOLDER_ROUTES[pathname];
  if (extra) return extra;
  const inner = PLACEHOLDER_PATTERNS.find(({ pattern }) =>
    pattern.test(pathname),
  );
  if (inner) return { title: inner.title, roles: inner.roles };
  const item = NAV_ITEMS.find(
    (candidate) => candidate.href.split("?")[0] === pathname,
  );
  return item ? { title: item.label(""), roles: item.roles } : null;
}

/** Active state: same path, and for the "Quadro" item the `view=board` query that tells it apart from "Ordens". */
export function isActive(
  item: NavItem,
  pathname: string,
  view: string | null,
): boolean {
  const [path, query] = item.href.split("?");
  if (pathname !== path && !pathname.startsWith(`${path}/`)) return false;
  const wantsBoard = new URLSearchParams(query).get("view") === "board";
  if (path === "/work-orders")
    return wantsBoard ? view === "board" : view !== "board";
  return true;
}
