import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { makeMe, mockApi } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { AppShell } from "./app-shell";

const hardNavigate = vi.hoisted(() => vi.fn());
const nav = vi.hoisted(() => ({ pathname: "/dashboard", search: "" }));
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));
vi.mock("next/navigation", () => ({
  usePathname: () => nav.pathname,
  useSearchParams: () => new URLSearchParams(nav.search),
}));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
  nav.pathname = "/dashboard";
  nav.search = "";
});

function shell(
  role: Parameters<typeof makeMe>[0] extends infer O
    ? O extends { role?: infer R }
      ? R
      : never
    : never,
) {
  return renderSession(
    <AppShell>
      <h1>Página</h1>
    </AppShell>,
    makeMe({ role }),
  );
}

const sidebarLinks = () =>
  within(
    screen.getAllByRole("navigation", {
      name: "Navegação principal",
    })[0] as HTMLElement,
  )
    .getAllByRole("link")
    .map((link) => link.getAttribute("aria-label"));

describe("authenticated shell (design-system 7.1, sitemap 5)", () => {
  it("the owner sees the whole MVP menu, grouped", () => {
    shell("owner");

    expect(sidebarLinks()).toEqual([
      "Painel",
      "Ordens",
      "Quadro",
      "Clientes",
      "Serviços",
      "Técnicos",
      "Usuários",
      "Empresa",
    ]);
    expect(screen.getByText("Operação")).toBeInTheDocument();
    expect(screen.getByText("Cadastros")).toBeInTheDocument();
    expect(screen.getByText("Configurações")).toBeInTheDocument();
  });

  it("the dispatcher has no settings group", () => {
    shell("dispatcher");

    expect(sidebarLinks()).toEqual([
      "Painel",
      "Ordens",
      "Quadro",
      "Clientes",
      "Serviços",
      "Técnicos",
    ]);
    expect(screen.queryByText("Configurações")).toBeNull();
  });

  it("the technician sees Resumo and Minhas ordens, no registers, and has the bottom bar", () => {
    shell("technician");

    expect(sidebarLinks()).toEqual(["Resumo", "Minhas ordens"]);
    const bar = screen.getByRole("navigation", {
      name: "Navegação do técnico",
    });
    expect(
      within(bar)
        .getAllByRole("link")
        .map((l) => l.textContent),
    ).toEqual(["Minhas ordens", "Resumo", "Perfil"]);
    expect(screen.queryByRole("button", { name: "Menu" })).toBeNull();
  });

  it("the office roles get the menu button for the drawer below 1024 px, the technician does not", async () => {
    const user = userEvent.setup();
    shell("administrator");

    await user.click(screen.getByRole("button", { name: "Menu" }));

    const drawer = await screen.findByRole("dialog", { name: "Menu" });
    expect(
      within(drawer).getByRole("link", { name: "Usuários" }),
    ).toHaveAttribute("href", "/settings/users");
  });

  it("marks the current page with aria-current, and tells Ordens from Quadro by the view", () => {
    nav.pathname = "/work-orders";
    nav.search = "view=board";
    shell("owner");

    const current = screen.getAllByRole("link", { current: "page" });
    expect(current.map((l) => l.getAttribute("aria-label"))).toEqual([
      "Quadro",
    ]);
  });

  it("the skip link is the first tab stop and points at the content", async () => {
    const user = userEvent.setup();
    shell("owner");

    await user.tab();

    const skip = screen.getByRole("link", { name: "Ir para o conteúdo" });
    expect(skip).toHaveFocus();
    expect(skip).toHaveAttribute("href", "#main-content");
    expect(screen.getByRole("main")).toHaveAttribute("id", "main-content");
  });

  it("the header names the company, and the account menu has Meu perfil and Sair", async () => {
    const calls = mockApi({
      "POST /api/v1/auth/logout": new Response(null, { status: 204 }),
    });
    const user = userEvent.setup();
    shell("owner");

    expect(
      screen.getByText("Empresa Demo Refrigeração", { selector: "p" }),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Menu da conta" }));
    expect(
      await screen.findByRole("menuitem", { name: "Meu perfil" }),
    ).toHaveAttribute("href", "/account");

    await user.click(screen.getByRole("menuitem", { name: "Sair" }));

    await vi.waitFor(() => expect(hardNavigate).toHaveBeenCalledWith("/login"));
    expect(calls.some((c) => c.url.endsWith("/auth/logout"))).toBe(true);
  });

  it("has no automatic accessibility violations for the office and for the technician layouts", async () => {
    const office = shell("owner");
    await expectNoA11yViolations(office.container);
    office.unmount();

    const technician = shell("technician");
    await expectNoA11yViolations(technician.container);
  });
});
