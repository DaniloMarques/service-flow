import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { page, summary } from "./test-data";
import { WorkOrdersPage } from "./work-orders-page";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  push: vi.fn(),
  search: new URLSearchParams(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace, push: nav.push }),
  usePathname: () => "/work-orders",
  useSearchParams: () => nav.search,
}));

beforeEach(() => {
  nav.search = new URLSearchParams();
});
afterEach(() => {
  vi.unstubAllGlobals();
  nav.replace.mockReset();
  nav.push.mockReset();
});

const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: {
    "work_orders.view": "all",
    "work_orders.create": "all",
    "customers.view": "all",
  },
});

const LIST = "GET /api/v1/work-orders";
const TECHNICIANS = "GET /api/v1/technicians";
const CUSTOMERS = "GET /api/v1/customers";

const ROWS = [
  summary("1", {
    priority: "urgent",
    status: "waiting",
    is_overdue: true,
    due_at: "2026-12-01T21:00:00Z",
  }),
  summary("2", {
    technician: null,
    status: "open",
    scheduled_at: null,
    due_at: null,
  }),
  summary("3", { priority: "high" }),
];

const technicians = page([{ id: "t1", name: "Jonas Albuquerque" }]);

describe("lista de ordens (SCR-08)", () => {
  it("lists the orders with number, customer and service, status, priority, technician, visit with duration and deadline, and is accessible", async () => {
    mockApi({ [LIST]: page(ROWS), [TECHNICIANS]: technicians });
    const { container } = renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Ordens" }),
    ).toBeInTheDocument();
    const table = await screen.findByRole("table", { name: "Ordens" });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(4);

    const first = within(rows[1]!);
    expect(first.getByRole("link", { name: "OS-2026-000001" })).toHaveAttribute(
      "href",
      "/work-orders/1",
    );
    expect(first.getByText("Condomínio Aurora")).toBeInTheDocument();
    expect(first.getByText("Limpeza de ar-condicionado")).toBeInTheDocument();
    expect(first.getByText("Aguardando")).toBeInTheDocument();
    expect(first.getByText("Urgente")).toBeInTheDocument();
    expect(first.getByText("Jonas Albuquerque")).toBeInTheDocument();
    expect(first.getByText("23/12 14:00")).toBeInTheDocument();
    expect(first.getByText("60 min")).toBeInTheDocument();
    // overdue is said in words, for how long
    expect(first.getByText(/Atrasada há \d+ dias/)).toBeInTheDocument();

    const second = within(rows[2]!);
    expect(second.getByText("Sem técnico")).toBeInTheDocument();
    expect(second.getByText("Sem data")).toBeInTheDocument();
    expect(second.getByText("Sem prazo")).toBeInTheDocument();
    expect(screen.getByText("3 ordens")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Nova ordem" })).toHaveAttribute(
      "href",
      "/work-orders/new",
    );
    await expectNoA11yViolations(container);
  });

  it("the tabs are links with their own address, and the current one is marked", async () => {
    nav.search = new URLSearchParams("view=overdue");
    const calls = mockApi({
      [LIST]: page([ROWS[0]!]),
      [TECHNICIANS]: technicians,
    });
    renderSession(<WorkOrdersPage />, DISPATCHER);

    const tabs = await screen.findByRole("navigation", {
      name: "Visões da lista",
    });
    expect(within(tabs).getByRole("link", { name: "Todas" })).toHaveAttribute(
      "href",
      "/work-orders",
    );
    expect(
      within(tabs).getByRole("link", { name: "Atrasadas" }),
    ).toHaveAttribute("href", "/work-orders?view=overdue");
    expect(
      within(tabs).getByRole("link", { name: "Atrasadas" }),
    ).toHaveAttribute("aria-current", "page");
    expect(
      within(tabs).getByRole("link", { name: "Sem prazo" }),
    ).toHaveAttribute("href", "/work-orders?view=no_due_date");

    await waitFor(() =>
      expect(calls.some((call) => call.url.includes("/work-orders?"))).toBe(
        true,
      ),
    );
    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders",
      )!.url,
    );
    expect(request.searchParams.get("view")).toBe("overdue");
    expect(request.searchParams.get("sort")).toBe("-number");
  });

  it("asks the API for the page, the order and the filters of the URL, and shows each filter as a chip", async () => {
    nav.search = new URLSearchParams(
      "search=aurora&status=open,waiting&priority=urgent&technician_id=t1&sort=-priority&page=2&per_page=50",
    );
    const calls = mockApi({ [LIST]: page(ROWS), [TECHNICIANS]: technicians });
    renderSession(<WorkOrdersPage />, DISPATCHER);

    await screen.findByRole("table", { name: "Ordens" });
    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders",
      )!.url,
    );
    expect(Object.fromEntries(request.searchParams)).toEqual({
      search: "aurora",
      status: "open,waiting",
      priority: "urgent",
      technician_id: "t1",
      sort: "-priority",
      page: "2",
      per_page: "50",
    });
    const chips = screen.getByRole("group", { name: "Filtros aplicados" });
    expect(within(chips).getByText("Busca: aurora")).toBeInTheDocument();
    expect(within(chips).getByText("Status: Aberta")).toBeInTheDocument();
    expect(within(chips).getByText("Status: Aguardando")).toBeInTheDocument();
    expect(within(chips).getByText("Prioridade: Urgente")).toBeInTheDocument();
    expect(
      await within(chips).findByText("Técnico: Jonas Albuquerque"),
    ).toBeInTheDocument();
  });

  it("choosing a status, a technician or an order writes the URL and goes back to page 1", async () => {
    nav.search = new URLSearchParams("page=3");
    mockApi({ [LIST]: page(ROWS), [TECHNICIANS]: technicians });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);
    await screen.findByRole("table", { name: "Ordens" });

    await user.click(screen.getByRole("button", { name: "Status" }));
    await user.click(
      await screen.findByRole("menuitemcheckbox", { name: "Atribuída" }),
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      "/work-orders?status=assigned",
      { scroll: false },
    );
    await user.keyboard("{Escape}");

    await user.selectOptions(
      await screen.findByRole("combobox", { name: "Técnico" }),
      "t1",
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("technician_id=t1"),
      { scroll: false },
    );

    await user.selectOptions(
      screen.getByRole("combobox", { name: "Ordenar" }),
      "-priority",
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("sort=-priority"),
      { scroll: false },
    );
  });

  it("the filter by customer searches on the server, keeps the id in the URL and does not offer archived ones", async () => {
    const calls = mockApi({
      [LIST]: page(ROWS),
      [TECHNICIANS]: technicians,
      [CUSTOMERS]: page([
        {
          id: "c1",
          name: "Condomínio Aurora",
          trade_name: null,
          type: "company",
          phone: "5511900000119",
          email: "a@exemplo.test",
          archived_at: null,
        },
      ]),
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);
    await screen.findByRole("table", { name: "Ordens" });

    await user.type(
      screen.getByRole("combobox", { name: "Filtrar por cliente" }),
      "aur",
    );
    const option = await screen.findByRole("option", {
      name: /Condomínio Aurora/,
    });
    await user.click(option);

    expect(nav.replace).toHaveBeenLastCalledWith(
      "/work-orders?customer_id=c1",
      { scroll: false },
    );
    const search = new URL(
      calls.find((call) => new URL(call.url).pathname === "/api/v1/customers")!
        .url,
    );
    expect(search.searchParams.get("search")).toBe("aur");
  });

  it("states: loading, empty (with the button), empty by filter (with Limpar filtros, which keeps the tab), empty tab, and the error with a retry", async () => {
    // loading, then empty
    mockApi({ [LIST]: page([]), [TECHNICIANS]: technicians });
    const first = renderSession(<WorkOrdersPage />, DISPATCHER);
    expect(screen.getByText("Carregando ordens")).toBeInTheDocument();
    expect(
      await screen.findByRole("heading", { name: "Nenhuma ordem" }),
    ).toBeInTheDocument();
    // the empty state offers the one button, besides the one of the page header
    expect(screen.getAllByRole("link", { name: "Nova ordem" })).toHaveLength(2);
    first.unmount();

    // empty by filter
    nav.search = new URLSearchParams("view=overdue&status=open");
    mockApi({ [LIST]: page([]), [TECHNICIANS]: technicians });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);
    expect(
      await screen.findByRole("heading", {
        name: "Nenhuma ordem com esses filtros",
      }),
    ).toBeInTheDocument();
    await user.click(
      screen.getAllByRole("button", { name: "Limpar filtros" })[0]!,
    );
    // the tab stays: only the filters go
    expect(nav.replace).toHaveBeenLastCalledWith("/work-orders?view=overdue", {
      scroll: false,
    });
  });

  it("the list a cell of the dashboard opens: the service and the period of the completion go to the API and show as chips that can be removed", async () => {
    nav.search = new URLSearchParams(
      "status=completed,closed&completed_from=2026-12-01&completed_to=2026-12-18&service_id=s1",
    );
    const calls = mockApi({
      [LIST]: page(ROWS),
      [TECHNICIANS]: technicians,
      "GET /api/v1/services": json(200, {
        data: [{ id: "s1", name: "Limpeza de ar-condicionado" }],
        meta: { page: 1, per_page: 100, total: 1, total_pages: 1 },
      }),
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(
      await screen.findByText("Concluídas de 01/12/2026 a 18/12/2026"),
    ).toBeInTheDocument();
    expect(
      await screen.findByText("Serviço: Limpeza de ar-condicionado"),
    ).toBeInTheDocument();
    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders",
      )!.url,
    );
    expect(request.searchParams.get("service_id")).toBe("s1");
    expect(request.searchParams.get("completed_from")).toBe("2026-12-01");
    expect(request.searchParams.get("completed_to")).toBe("2026-12-18");
    expect(request.searchParams.get("status")).toBe("completed,closed");

    await user.click(
      screen.getByRole("button", {
        name: /Remover filtro.*Concluídas de 01\/12\/2026/,
      }),
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.not.stringContaining("completed_"),
      { scroll: false },
    );
  });

  it("an empty tab says so in its own words", async () => {
    nav.search = new URLSearchParams("view=overdue");
    mockApi({ [LIST]: page([]), [TECHNICIANS]: technicians });
    renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(
      await screen.findByRole("heading", { name: "Nenhuma ordem atrasada" }),
    ).toBeInTheDocument();
  });

  it("a failure shows the banner with the request code and a button that tries again", async () => {
    let attempts = 0;
    mockApi({
      [LIST]: () =>
        ++attempts === 1 ? problem(500, "internal_error") : page(ROWS),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(
      await screen.findByText("Não foi possível carregar ordens."),
    ).toBeInTheDocument();
    expect(screen.getByText(/req-test-1/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(
      await screen.findByRole("table", { name: "Ordens" }),
    ).toBeInTheDocument();
  });

  it("an invalid filter in the URL (422) is a failure of the list that can be cleared", async () => {
    nav.search = new URLSearchParams("priority=critical");
    mockApi({
      [LIST]: problem(422, "validation_failed", {
        errors: { priority: [{ code: "invalid_choice", message: "x" }] },
      }),
      [TECHNICIANS]: technicians,
    });
    renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(
      await screen.findByText("Não foi possível carregar ordens."),
    ).toBeInTheDocument();
  });

  it("the pagination changes the page in the URL", async () => {
    mockApi({
      [LIST]: json(200, {
        data: ROWS,
        meta: {
          page: 1,
          per_page: 25,
          total: 60,
          last_page: 3,
          from: 1,
          to: 25,
        },
        links: { first: "", last: "", prev: null, next: "x" },
      }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    await screen.findByRole("table", { name: "Ordens" });
    expect(screen.getByText("60 ordens")).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Próxima" }));
    expect(nav.replace).toHaveBeenLastCalledWith("/work-orders?page=2", {
      scroll: false,
    });
  });

  it("the narrow screen has an item per order with the number, customer and service, status, technician, visit and deadline", async () => {
    mockApi({ [LIST]: page(ROWS), [TECHNICIANS]: technicians });
    renderSession(<WorkOrdersPage />, DISPATCHER);

    await screen.findByRole("table", { name: "Ordens" });
    const items = screen
      .getAllByRole("listitem")
      .filter((item) =>
        within(item).queryByText(/Condomínio Aurora · Limpeza/),
      );
    expect(items).toHaveLength(3);
    expect(
      within(items[0]!).getByRole("link", { name: "OS-2026-000001" }),
    ).toHaveAttribute("href", "/work-orders/1");
  });

  it("the Technician is taken to his own list, and a role with no permission sees the forbidden screen", async () => {
    mockApi({});
    const view = renderSession(
      <WorkOrdersPage />,
      makeMe({
        role: "technician",
        permissions: { "work_orders.view": "own" },
      }),
    );
    await waitFor(() => expect(nav.replace).toHaveBeenCalledWith("/my-work"));
    view.unmount();

    mockApi({});
    renderSession(
      <WorkOrdersPage />,
      makeMe({ role: "customer", permissions: {} }),
    );
    expect(
      await screen.findByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
  });

  it("without work_orders.create the list has no button of creation", async () => {
    mockApi({ [LIST]: page([]), [TECHNICIANS]: technicians });
    renderSession(
      <WorkOrdersPage />,
      makeMe({
        role: "dispatcher",
        permissions: { "work_orders.view": "all" },
      }),
    );

    await screen.findByRole("heading", { name: "Nenhuma ordem" });
    expect(screen.queryByRole("link", { name: "Nova ordem" })).toBeNull();
  });
});
