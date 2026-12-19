"use client";

import * as React from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import { Menu } from "lucide-react";

import { m } from "@/shared/i18n";
import { cn } from "@/shared/lib/utils";
import { Brand } from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Button } from "@/shared/ui/button";
import { Sheet, SheetContent, SheetTrigger } from "@/shared/ui/sheet";

import { TECHNICIAN_BOTTOM_BAR } from "./nav";
import { NavList, Sidebar } from "./sidebar";
import { UserMenu } from "./user-menu";

function BottomBar() {
  const pathname = usePathname();
  return (
    <nav
      aria-label={m.shell.bottomBar}
      className="fixed inset-x-0 bottom-0 z-(--z-index-header) flex h-(--size-layout-bottom-bar) border-t border-header-border bg-header-bg lg:hidden"
    >
      {TECHNICIAN_BOTTOM_BAR.map((item) => {
        const active =
          pathname === item.href || pathname.startsWith(`${item.href}/`);
        return (
          <Link
            key={item.key}
            href={item.href}
            prefetch={false}
            aria-current={active ? "page" : undefined}
            className={cn(
              "flex flex-1 flex-col items-center justify-center gap-0.5 border-t-2 border-transparent type-caption text-text-secondary",
              active &&
                "border-border-selected font-semibold text-text-default",
            )}
          >
            <item.icon className="size-5" aria-hidden="true" />
            {item.label}
          </Link>
        );
      })}
    </nav>
  );
}

/**
 * The authenticated layout (design-system 7.1, wireframes 2.1): skip link, fixed sidebar from 1024 px, header of 56 px
 * with the company and the account menu, drawer below 1024 px for the office roles and a bottom bar for the technician.
 */
export function AppShell({ children }: { children: React.ReactNode }) {
  const { me } = useSession();
  const role = me.membership.role_key;
  const isTechnician = role === "technician";
  const pathname = usePathname();
  const [drawerOpen, setDrawerOpen] = React.useState(false);
  const mainRef = React.useRef<HTMLElement>(null);
  const firstRender = React.useRef(true);

  // On a route change the focus goes to the page title (wireframes 2.3); the first render keeps the browser default
  React.useEffect(() => {
    if (firstRender.current) {
      firstRender.current = false;
      return;
    }
    const heading = mainRef.current?.querySelector<HTMLElement>("h1");
    (heading ?? mainRef.current)?.focus();
  }, [pathname]);

  return (
    <div className="min-h-dvh">
      <a
        href="#main-content"
        className="sr-only focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:z-(--z-index-tooltip) focus:rounded-control focus:bg-bg-surface-default focus:px-3 focus:py-2 focus:type-button focus:shadow-popover"
      >
        {m.common.skipToContent}
      </a>

      <Sidebar role={role} />

      <header className="fixed inset-x-0 top-0 z-(--z-index-header) flex h-(--size-layout-header) items-center gap-3 border-b border-header-border bg-header-bg px-4 md:px-6 lg:left-(--size-layout-sidebar-collapsed) xl:left-(--size-layout-sidebar)">
        {!isTechnician ? (
          <Sheet open={drawerOpen} onOpenChange={setDrawerOpen}>
            <SheetTrigger asChild>
              <Button
                variant="tertiary"
                size="sm"
                className="lg:hidden"
                aria-label={m.shell.menu}
              >
                <Menu aria-hidden="true" />
                {m.shell.menu}
              </Button>
            </SheetTrigger>
            <SheetContent title={m.shell.menu}>
              <NavList
                role={role}
                collapsible={false}
                onNavigate={() => setDrawerOpen(false)}
              />
            </SheetContent>
          </Sheet>
        ) : null}
        <Brand size={24} className="lg:hidden" />
        <p
          className="hidden min-w-0 truncate type-label sm:block"
          title={me.company.name}
        >
          <span className="sr-only">{m.shell.company}: </span>
          {me.company.name}
        </p>
        <div className="ml-auto">
          <UserMenu />
        </div>
      </header>

      <main
        id="main-content"
        ref={mainRef}
        tabIndex={-1}
        className={cn(
          "pt-(--size-layout-header) outline-none lg:pl-(--size-layout-sidebar-collapsed) xl:pl-(--size-layout-sidebar)",
          isTechnician && "max-lg:pb-(--size-layout-bottom-bar)",
        )}
      >
        <div className="mx-auto max-w-(--size-layout-page-default) px-(--spacing-page-inline-mobile) py-(--spacing-page-block) md:px-(--spacing-page-inline)">
          {children}
        </div>
      </main>

      {isTechnician ? <BottomBar /> : null}
    </div>
  );
}
