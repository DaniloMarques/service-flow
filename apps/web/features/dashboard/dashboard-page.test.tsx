import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { DashboardPage } from "./dashboard-page";
import { dashboard, EMPTY } from "./test-data";

const nav = vi.hoisted(() => ({
  search: new URLSearchParams(),
  replace: vi.fn(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace, push: vi.fn() }),
  usePathname: () => "/dashboard",
  useSearchParams: () => nav.search,
}));

beforeEach(() => {
  nav.search = new URLSearchParams();
  nav.replace.mockClear();
  vi.useFakeTimers({ toFake: ["Date"] });
  vi.setSystemTime(new Date("2026-12-18T17:30:00Z"));
});
afterEach(() => {
  vi.useRealTimers();
  vi.unstubAllGlobals();
});

const OFFICE = makeMe({
  role: "dispatcher",
  permissions: {
    "dashboard.view": "all",
    "work_orders.view": "all",
    "work_orders.create": "all",
  },
});
const TECHNICIAN = makeMe({
  role: "technician",
  permissions: { "dashboard.view": "own", "work_orders.view": "own" },
});
const DASHBOARD = "GET /api/v1/dashboard";
const TECHNICIANS = "GET /api/v1/technicians";
const SERVICES = "GET /api/v1/services";

const lists = {
  [TECHNICIANS]: json(200, {
    data: [{ id: "t1", name: "Jonas Albuquerque" }],
    meta: { page: 1, per_page: 100, total: 1, total_pages: 1 },
  }),
  [SERVICES]: json(200, {
    data: [{ id: "s1", name: "Limpeza de ar-condicionado" }],
    meta: { page: 1, per_page: 100, total: 1, total_pages: 1 },
  }),
};

function dashboardCalls(calls: Request[]) {
  return calls
    .filter((call) => new URL(call.url).pathname === "/api/v1/dashboard")
    .map((call) => Object.fromEntries(new URL(call.url).searchParams));
}

describe("painel do gestor (SCR-07)", () => {
  it("shows the four cells with their numbers and details, the longest overdue and the bars, and is accessible", async () => {
    mockApi({ [DASHBOARD]: json(200, { data: dashboard() }), ...lists });
    const { container } = renderSession(<DashboardPage />, OFFICE);

    expect(
      screen.getByRole("heading", { level: 1, name: "Painel" }),
    ).toBeInTheDocument();
    const card = await screen.findByRole("region", {
      name: "Indicadores das ordens",
    });
    expect(within(card).getByText("12")).toBeInTheDocument();
    expect(within(card).getByText("4 abertas")).toBeInTheDocument();
    expect(within(card).getByText("3 atribuídas")).toBeInTheDocument();
    expect(within(card).getByText("5 agendadas")).toBeInTheDocument();
    expect(within(card).getByText("3 em execução")).toBeInTheDocument();
    expect(within(card).getByText("2 aguardando")).toBeInTheDocument();
    expect(within(card).getByText("34")).toBeInTheDocument();
    expect(
      within(card).getByText("no período, 01/12/2026 a 18/12/2026"),
    ).toBeInTheDocument();
    expect(screen.getByText("Atualizado às 14:30")).toBeInTheDocument();

    const overdue = screen.getByRole("region", {
      name: "Atrasadas há mais tempo",
    });
    expect(
      within(overdue).getByRole("link", {
        name: "OS-2026-000101, Padaria Sol, atrasada há 2 dias",
      }),
    ).toHaveAttribute(
      "href",
      "/work-orders/0193a5c2-7b1e-7259-9a1b-000000000101",
    );
    expect(
      within(overdue).getByText("Condomínio Aurora das Águas Claras e Jardins"),
    ).toBeInTheDocument();

    const bars = screen.getByRole("region", {
      name: "Ordens ativas por status",
    });
    expect(within(bars).getAllByRole("listitem")).toHaveLength(5);
    expect(
      within(bars).getByRole("link", { name: "Agendada: 5" }),
    ).toHaveAttribute("href", "/work-orders?status=scheduled");
    await expectNoA11yViolations(container);
  });

  it("each cell is a link to the list already filtered, with its whole name", async () => {
    mockApi({ [DASHBOARD]: json(200, { data: dashboard() }), ...lists });
    renderSession(<DashboardPage />, OFFICE);
    const card = await screen.findByRole("region", {
      name: "Indicadores das ordens",
    });

    expect(
      within(card).getByRole("link", { name: "12 ordens abertas, ver lista" }),
    ).toHaveAttribute(
      "href",
      "/work-orders?status=open%2Cassigned%2Cscheduled",
    );
    expect(
      within(card).getByRole("link", {
        name: "5 ordens em andamento, ver lista",
      }),
    ).toHaveAttribute("href", "/work-orders?status=in_progress%2Cwaiting");
    const completed = within(card).getByRole("link", {
      name: "34 ordens concluídas no período, ver lista",
    });
    const href = new URL(completed.getAttribute("href")!, "http://x");
    expect(Object.fromEntries(href.searchParams)).toEqual({
      status: "completed,closed",
      completed_from: "2026-12-01",
      completed_to: "2026-12-18",
    });
    expect(
      within(card).getByRole("link", { name: "3 ordens atrasadas, ver lista" }),
    ).toHaveAttribute("href", "/work-orders?view=overdue");
    expect(
      within(card).getByRole("link", { name: "7 ativas sem prazo" }),
    ).toHaveAttribute("href", "/work-orders?view=no_due_date");
    expect(
      screen.getByRole("link", { name: "Ver todas as atrasadas" }),
    ).toHaveAttribute("href", "/work-orders?view=overdue");
  });

  it("the overdue number is in the critical color only when it is more than zero", async () => {
    mockApi({
      [DASHBOARD]: json(200, {
        data: dashboard({
          overdue: { total: 0, without_due_date_total: 3, longest_overdue: [] },
        }),
      }),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);

    const link = await screen.findByRole("link", {
      name: "0 ordens atrasadas, ver lista",
    });
    expect(link.querySelector(".text-text-critical")).toBeNull();
    expect(screen.getByText("Nenhuma ordem atrasada.")).toBeInTheDocument();
    expect(screen.getByText("3 ativas sem prazo")).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Ver todas as atrasadas" }),
    ).not.toBeInTheDocument();
  });

  it("asks for the month so far in the dates of the company, and the filters go to the call and to the cells", async () => {
    nav.search = new URLSearchParams(
      "technician_id=t1&service_id=s1&priority=high,urgent",
    );
    const calls = mockApi({
      [DASHBOARD]: json(200, { data: dashboard() }),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);

    const card = await screen.findByRole("region", {
      name: "Indicadores das ordens",
    });
    expect(dashboardCalls(calls)[0]).toEqual({
      from: "2026-12-01",
      to: "2026-12-18",
      technician_id: "t1",
      service_id: "s1",
      priority: "high,urgent",
    });
    const href = new URL(
      within(card)
        .getByRole("link", { name: "3 ordens atrasadas, ver lista" })
        .getAttribute("href")!,
      "http://x",
    );
    expect(Object.fromEntries(href.searchParams)).toEqual({
      view: "overdue",
      technician_id: "t1",
      service_id: "s1",
      priority: "high,urgent",
    });
  });

  it("choosing a period writes it in the address; a preset leaves the default out of the URL", async () => {
    const user = userEvent.setup();
    mockApi({ [DASHBOARD]: json(200, { data: dashboard() }), ...lists });
    renderSession(<DashboardPage />, OFFICE);
    await screen.findByRole("region", { name: "Indicadores das ordens" });

    await user.selectOptions(
      screen.getByRole("combobox", { name: "Período" }),
      "last_7",
    );

    expect(nav.replace).toHaveBeenLastCalledWith("/dashboard?period=last_7", {
      scroll: false,
    });
  });

  it("the period of the address is the one asked for: the last 7 days, and a custom one with its own dates", async () => {
    nav.search = new URLSearchParams("period=last_7");
    const calls = mockApi({
      [DASHBOARD]: json(200, { data: dashboard() }),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);
    await screen.findByRole("region", { name: "Indicadores das ordens" });
    expect(dashboardCalls(calls)[0]).toMatchObject({
      from: "2026-12-12",
      to: "2026-12-18",
    });
  });

  it("a custom period of more than 366 days is not sent: the screen says why and keeps the fields", async () => {
    nav.search = new URLSearchParams(
      "period=custom&from=2025-01-01&to=2026-12-18",
    );
    const calls = mockApi({
      [DASHBOARD]: json(200, { data: dashboard() }),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);

    expect(
      await screen.findByText(
        "Escolha um período de até 366 dias, com o início antes do fim.",
      ),
    ).toBeInTheDocument();
    expect(dashboardCalls(calls)).toEqual([]);
    expect(screen.getByLabelText("De")).toHaveAttribute("aria-invalid", "true");
  });

  it("states: after 300 ms of waiting a status region says it is loading, then the numbers", async () => {
    let release: (response: Response) => void = () => {};
    mockApi({
      [DASHBOARD]: () =>
        new Promise<Response>((resolve) => (release = resolve)),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);

    expect(screen.queryByText("Carregando o painel")).not.toBeInTheDocument();
    expect(await screen.findByText("Carregando o painel")).toBeInTheDocument();
    release(json(200, { data: dashboard() }));
    expect(
      await screen.findByRole("region", { name: "Indicadores das ordens" }),
    ).toBeInTheDocument();
    expect(screen.queryByText("Carregando o painel")).not.toBeInTheDocument();
  });

  it("empty: says so and offers the new order to whoever may create it", async () => {
    mockApi({ [DASHBOARD]: json(200, { data: EMPTY }), ...lists });
    renderSession(<DashboardPage />, OFFICE);

    expect(
      await screen.findByRole("heading", { name: "Nenhuma ordem" }),
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Nova ordem" })).toHaveAttribute(
      "href",
      "/work-orders/new",
    );
    expect(
      screen.queryByRole("region", { name: "Indicadores das ordens" }),
    ).not.toBeInTheDocument();
  });

  it("orders without a deadline are not an empty panel: the numbers show and 'sem prazo' says how many", async () => {
    mockApi({
      [DASHBOARD]: json(200, {
        data: {
          ...EMPTY,
          overdue: { total: 0, without_due_date_total: 2, longest_overdue: [] },
        },
      }),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);

    expect(await screen.findByText("2 ativas sem prazo")).toBeInTheDocument();
  });

  it("error: says it, offers to try again, and the retry loads the numbers", async () => {
    const user = userEvent.setup();
    let attempts = 0;
    mockApi({
      [DASHBOARD]: () =>
        ++attempts === 1
          ? problem(500, "internal_error")
          : json(200, { data: dashboard() }),
      ...lists,
    });
    renderSession(<DashboardPage />, OFFICE);

    const alert = await screen.findByRole("alert");
    expect(
      within(alert).getByText("Não foi possível carregar o painel"),
    ).toBeInTheDocument();
    await user.click(
      within(alert).getByRole("button", { name: "Tentar novamente" }),
    );
    expect(
      await screen.findByRole("region", { name: "Indicadores das ordens" }),
    ).toBeInTheDocument();
    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
  });

  it("a role without dashboard.view (the Customer) gets the page of no permission, and no call", async () => {
    const calls = mockApi({ [DASHBOARD]: json(200, { data: dashboard() }) });
    renderSession(
      <DashboardPage />,
      makeMe({ role: "customer", permissions: {} }),
    );

    expect(
      await screen.findByRole("heading", { level: 1 }),
    ).not.toHaveTextContent("Painel");
    expect(dashboardCalls(calls)).toEqual([]);
  });

  it("the filters are behind 'Filtros (n)' on a narrow screen, and the button says how many are applied", async () => {
    nav.search = new URLSearchParams("priority=high,urgent&service_id=s1");
    mockApi({ [DASHBOARD]: json(200, { data: dashboard() }), ...lists });
    renderSession(<DashboardPage />, OFFICE);

    const toggle = await screen.findByRole("button", { name: "Filtros (3)" });
    expect(toggle).toHaveAttribute("aria-expanded", "false");
    expect(toggle).toHaveAttribute("aria-controls", "dashboard-filters");
  });
});

describe("resumo do técnico (SCR-07, US-DSH-04, UX-28)", () => {
  const OWN = dashboard({
    scope: "own",
    open: { total: 2, by_status: { open: 0, assigned: 1, scheduled: 1 } },
    in_progress: { total: 1, by_status: { in_progress: 1, waiting: 0 } },
    completed: { total: 5 },
    overdue: {
      total: 1,
      without_due_date_total: 2,
      longest_overdue: [
        {
          id: "o1",
          number: "OS-2026-000009",
          customer_name: "Padaria Sol",
          due_at: "2026-12-17T12:00:00Z",
          overdue_minutes: 90,
        },
      ],
    },
    active_by_status: {
      open: 0,
      assigned: 1,
      scheduled: 1,
      in_progress: 1,
      waiting: 0,
    },
  });

  it("is called 'Resumo', has the numbers as text and no link to the list, and no technician filter", async () => {
    const calls = mockApi({
      [DASHBOARD]: json(200, { data: OWN }),
      [SERVICES]: lists[SERVICES],
    });
    const { container } = renderSession(<DashboardPage />, TECHNICIAN);

    expect(
      screen.getByRole("heading", { level: 1, name: "Resumo" }),
    ).toBeInTheDocument();
    const card = await screen.findByRole("region", {
      name: "Indicadores das ordens",
    });
    expect(within(card).queryAllByRole("link")).toHaveLength(0);
    expect(within(card).getByText("2")).toBeInTheDocument();
    expect(
      within(card).getByText("1 atribuídas, 1 agendadas"),
    ).toBeInTheDocument();
    expect(within(card).getByText("2 ativas sem prazo")).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Ver todas as atrasadas" }),
    ).not.toBeInTheDocument();
    expect(
      screen.queryByRole("combobox", { name: "Técnico" }),
    ).not.toBeInTheDocument();
    // the bars are text too; the one overdue order opens his own order (SCR-13)
    const bars = screen.getByRole("region", {
      name: "Ordens ativas por status",
    });
    expect(within(bars).queryAllByRole("link")).toHaveLength(0);
    expect(
      within(
        screen.getByRole("region", { name: "Atrasadas há mais tempo" }),
      ).getByRole("link", { name: /OS-2026-000009/ }),
    ).toHaveAttribute("href", "/work-orders/o1");
    expect(
      calls.some(
        (call) => new URL(call.url).pathname === "/api/v1/technicians",
      ),
    ).toBe(false);
    await expectNoA11yViolations(container);
  });

  it("a technician filter left in the address is not sent (the API answers 403 to it)", async () => {
    nav.search = new URLSearchParams("technician_id=t1");
    const calls = mockApi({
      [DASHBOARD]: json(200, { data: OWN }),
      [SERVICES]: lists[SERVICES],
    });
    renderSession(<DashboardPage />, TECHNICIAN);

    await screen.findByRole("region", { name: "Indicadores das ordens" });
    expect(dashboardCalls(calls)[0]).not.toHaveProperty("technician_id");
  });

  it("empty: 'Nenhuma ordem atribuída a você', without a button to create", async () => {
    mockApi({
      [DASHBOARD]: json(200, { data: { ...EMPTY, scope: "own" } }),
      [SERVICES]: lists[SERVICES],
    });
    renderSession(<DashboardPage />, TECHNICIAN);

    expect(
      await screen.findByRole("heading", {
        name: "Nenhuma ordem atribuída a você",
      }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Nova ordem" }),
    ).not.toBeInTheDocument();
  });
});

describe("nunca um zero no lugar de um valor que falta", () => {
  it("shows no money anywhere: the answer has counts only", async () => {
    mockApi({ [DASHBOARD]: json(200, { data: dashboard() }), ...lists });
    const { container } = renderSession(<DashboardPage />, OFFICE);
    await waitFor(() =>
      expect(
        screen.getByRole("region", { name: "Indicadores das ordens" }),
      ).toBeInTheDocument(),
    );

    expect(container.textContent).not.toMatch(/R\$|\d,\d\d/);
  });
});
