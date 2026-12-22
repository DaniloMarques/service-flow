import { describe, expect, it } from "vitest";

import { findPlaceholder, itemsFor, NAV_ITEMS } from "./nav";

// the menu of the MVP by role. Items of a future version (Agenda, Plano e assinatura) stay hidden.
const MATRIX: Record<string, string[]> = {
  owner: [
    "Painel",
    "Ordens",
    "Quadro",
    "Clientes",
    "Serviços",
    "Técnicos",
    "Usuários",
    "Empresa",
  ],
  administrator: [
    "Painel",
    "Ordens",
    "Quadro",
    "Clientes",
    "Serviços",
    "Técnicos",
    "Usuários",
    "Empresa",
  ],
  dispatcher: [
    "Painel",
    "Ordens",
    "Quadro",
    "Clientes",
    "Serviços",
    "Técnicos",
  ],
  technician: ["Resumo", "Minhas ordens"],
  customer: [],
};

describe("the menu by role", () => {
  it.each(Object.entries(MATRIX))("%s sees %j", (role, labels) => {
    expect(itemsFor(role).map((item) => item.label(role))).toEqual(labels);
  });

  it("every MVP destination of the table exists, with its group and route", () => {
    const routes = Object.fromEntries(
      NAV_ITEMS.map((item) => [item.key, [item.group, item.href]]),
    );

    expect(routes).toEqual({
      dashboard: ["operation", "/dashboard"],
      "work-orders": ["operation", "/work-orders"],
      board: ["operation", "/work-orders?view=board"],
      "my-work": ["operation", "/my-work"],
      customers: ["registers", "/customers"],
      services: ["registers", "/services"],
      technicians: ["registers", "/technicians"],
      users: ["settings", "/settings/users"],
      company: ["settings", "/settings/company"],
    });
  });

  it("no item of a later phase is in the menu (UX-05)", () => {
    const text = NAV_ITEMS.map((item) => `${item.key} ${item.href}`).join(" ");
    expect(text).not.toMatch(/schedule|agenda|billing|portal|plan/i);
  });
});

describe("destinations without a screen yet render a placeholder for the right roles only", () => {
  it.each([
    ["/work-orders", ["owner", "administrator", "dispatcher"]],
    ["/work-orders/new", ["owner", "administrator", "dispatcher"]],
    [
      "/work-orders/0193a5c2-7b1e-7001-9a1b-000000000001",
      ["owner", "administrator", "dispatcher", "technician"],
    ],
    [
      "/work-orders/0193a5c2-7b1e-7001-9a1b-000000000001/edit",
      ["owner", "administrator", "dispatcher"],
    ],
    ["/customers", ["owner", "administrator", "dispatcher"]],
    ["/technicians", ["owner", "administrator", "dispatcher"]],
    ["/settings/users", ["owner", "administrator"]],
    ["/settings/company", ["owner", "administrator"]],
    ["/my-work", ["technician"]],
  ])("%s", (path, roles) => {
    expect(findPlaceholder(path)?.roles).toEqual(roles);
  });

  it("/work-orders/new is not taken for an order id, and the titles are written", () => {
    expect(findPlaceholder("/work-orders/new")?.title).toBe("Nova ordem");
    expect(findPlaceholder("/work-orders/abc/edit")?.title).toBe(
      "Editar ordem",
    );
  });

  it("anything else is not a destination (it becomes the 404 screen)", () => {
    for (const path of [
      "/nope",
      "/work-orders/a/b/c",
      "/customers/a/b/c",
      "/settings",
      "/customers//edit",
      // the customer screens exist: they are pages, no longer placeholders
      "/customers/new",
      "/customers/abc",
      "/customers/abc/edit",
      // the technician profile exists: a page, no longer a placeholder
      "/technicians/abc",
      "/schedule",
    ]) {
      expect(findPlaceholder(path), path).toBeNull();
    }
  });
});
