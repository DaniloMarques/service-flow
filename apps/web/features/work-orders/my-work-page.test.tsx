import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { groupOrders, MyWorkPage } from "./my-work-page";
import { page, summary } from "./test-data";

const nav = vi.hoisted(() => ({ search: new URLSearchParams() }));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: vi.fn(), push: vi.fn() }),
  usePathname: () => "/my-work",
  useSearchParams: () => nav.search,
}));

beforeEach(() => {
  nav.search = new URLSearchParams();
  vi.useFakeTimers({ toFake: ["Date"] });
  vi.setSystemTime(new Date("2026-12-23T12:00:00Z"));
});
afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const TECHNICIAN = makeMe({
  role: "technician",
  permissions: { "work_orders.view": "own" },
});
const LIST = "GET /api/v1/work-orders";

const ORDERS = [
  summary("1", { status: "in_progress", scheduled_at: "2026-12-23T12:00:00Z" }),
  summary("2", {
    status: "scheduled",
    priority: "high",
    scheduled_at: "2026-12-23T17:00:00Z",
  }),
  summary("3", { status: "assigned", scheduled_at: "2026-12-24T17:00:00Z" }),
  summary("4", { status: "waiting", scheduled_at: "2026-12-22T17:00:00Z" }),
  summary("5", { status: "assigned", scheduled_at: null }),
  summary("6", {
    status: "scheduled",
    scheduled_at: "2026-12-21T17:00:00Z",
    is_overdue: true,
    due_at: "2026-12-20T17:00:00Z",
  }),
];

describe("agrupamento de Minhas ordens", () => {
  it("puts the one in progress on top, then today (with what was left behind), the next days, the waiting ones and the ones without a date", () => {
    const groups = groupOrders(
      ORDERS as never,
      "America/Sao_Paulo",
      new Date("2026-12-23T12:00:00Z"),
    );

    expect(
      groups.map((group) => [group.key, group.orders.map((order) => order.id)]),
    ).toEqual([
      ["in_progress", ["1"]],
      ["today", ["2", "6"]],
      ["next", ["3"]],
      ["waiting", ["4"]],
      ["no_date", ["5"]],
    ]);
  });

  it("uses the day of the company, not of UTC: 02:00Z of the 24th is still the 23rd in São Paulo", () => {
    const groups = groupOrders(
      [
        summary("1", {
          status: "scheduled",
          scheduled_at: "2026-12-24T02:00:00Z",
        }),
      ] as never,
      "America/Sao_Paulo",
      new Date("2026-12-23T12:00:00Z"),
    );

    expect(groups[0]?.key).toBe("today");
  });

  it("leaves out the groups that are empty", () => {
    expect(groupOrders([], "America/Sao_Paulo")).toEqual([]);
  });
});

describe("minhas ordens (SCR-12)", () => {
  it("shows the groups with a card per order: status, hour, customer, address, service and number, and is accessible", async () => {
    const calls = mockApi({ [LIST]: page(ORDERS) });
    const { container } = renderSession(<MyWorkPage />, TECHNICIAN);

    expect(
      screen.getByRole("heading", { level: 1, name: "Minhas ordens" }),
    ).toBeInTheDocument();
    const today = await screen.findByRole("region", { name: "Hoje" });
    const cards = within(today).getAllByRole("link");
    expect(cards).toHaveLength(2);
    expect(cards[0]).toHaveAttribute("href", "/work-orders/2");
    expect(within(cards[0]!).getByText("Agendada")).toBeInTheDocument();
    expect(within(cards[0]!).getByText("14:00")).toBeInTheDocument();
    expect(within(cards[0]!).getByText("Alta")).toBeInTheDocument();
    expect(
      within(cards[0]!).getByText("Condomínio Aurora"),
    ).toBeInTheDocument();
    expect(
      within(cards[0]!).getByText("Rua das Flores, 10"),
    ).toBeInTheDocument();
    expect(
      within(cards[0]!).getByText(
        "Limpeza de ar-condicionado · OS-2026-000002",
      ),
    ).toBeInTheDocument();
    expect(within(cards[1]!).getByText(/Atrasada há/)).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Em execução" }),
    ).toBeInTheDocument();
    expect(
      within(screen.getByRole("region", { name: "Próximas" })).getByText(
        "24/12 14:00",
      ),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Aguardando" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Sem data" }),
    ).toBeInTheDocument();

    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders",
      )!.url,
    );
    expect(Object.fromEntries(request.searchParams)).toEqual({
      view: "active",
      per_page: "100",
      sort: "scheduled_at",
    });
    await expectNoA11yViolations(container);
  });

  it("the tab 'Concluídas' asks for the finished ones, newest first, and is a link with its own address", async () => {
    nav.search = new URLSearchParams("tab=completed");
    const calls = mockApi({
      [LIST]: page([summary("9", { status: "closed" })]),
    });
    renderSession(<MyWorkPage />, TECHNICIAN);

    const tabs = await screen.findByRole("navigation", {
      name: "Minhas ordens por situação",
    });
    expect(within(tabs).getByRole("link", { name: "Ativas" })).toHaveAttribute(
      "href",
      "/my-work",
    );
    expect(
      within(tabs).getByRole("link", { name: "Concluídas" }),
    ).toHaveAttribute("aria-current", "page");
    expect(
      await screen.findByRole("region", { name: "Concluídas" }),
    ).toBeInTheDocument();
    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders",
      )!.url,
    );
    expect(request.searchParams.get("view")).toBe("completed");
    expect(request.searchParams.get("sort")).toBe("-status_changed_at");
  });

  it("states: loading, then empty", async () => {
    mockApi({ [LIST]: page([]) });
    renderSession(<MyWorkPage />, TECHNICIAN);

    expect(screen.getByText("Carregando ordens")).toBeInTheDocument();
    expect(
      await screen.findByText("Nenhuma ordem atribuída a você no momento"),
    ).toBeInTheDocument();
  });

  it("the finished tab has its own empty state", async () => {
    nav.search = new URLSearchParams("tab=completed");
    mockApi({ [LIST]: page([]) });
    renderSession(<MyWorkPage />, TECHNICIAN);

    expect(
      await screen.findByText("Nenhuma ordem concluída"),
    ).toBeInTheDocument();
  });

  it("a failure keeps the last list on the screen, says it, shows the time of the last update and retries", async () => {
    let attempts = 0;
    mockApi({
      [LIST]: () =>
        ++attempts === 2 ? problem(500, "internal_error") : page(ORDERS),
    });
    const user = userEvent.setup();
    renderSession(<MyWorkPage />, TECHNICIAN);

    await screen.findByRole("region", { name: "Hoje" });
    await user.click(screen.getByRole("button", { name: "Atualizar lista" }));

    expect(
      await screen.findByText("Sem conexão ou falha ao carregar"),
    ).toBeInTheDocument();
    expect(screen.getByText(/Atualizado às \d{2}:\d{2}/)).toBeInTheDocument();
    expect(screen.getByRole("region", { name: "Hoje" })).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    await waitFor(() =>
      expect(screen.queryByText("Sem conexão ou falha ao carregar")).toBeNull(),
    );
  });

  it("a user that is not a Technician sees the forbidden screen (the office uses the list SCR-08)", async () => {
    mockApi({});
    renderSession(
      <MyWorkPage />,
      makeMe({
        role: "dispatcher",
        permissions: { "work_orders.view": "all" },
      }),
    );

    expect(
      await screen.findByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
  });
});
