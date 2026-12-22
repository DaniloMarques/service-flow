import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CustomerOrdersCard, TechnicianOrdersCard } from "./history-cards";
import { page, summary } from "./test-data";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/customers/c1",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
});

const OFFICE = makeMe({
  role: "dispatcher",
  permissions: { "work_orders.view": "all", "customers.view": "all" },
});
const TECHNICIAN = makeMe({
  role: "technician",
  permissions: { "work_orders.view": "own", "technicians.view": "own" },
});
const CUSTOMER_ORDERS = "GET /api/v1/customers/c1/work-orders";
const TECHNICIAN_ORDERS = "GET /api/v1/technicians/t1/work-orders";

describe("cartão Ordens do cliente (SCR-15)", () => {
  it("lists the orders of the customer with number, service, status, visit and deadline, links to the whole list, and is accessible", async () => {
    const calls = mockApi({
      [CUSTOMER_ORDERS]: page([
        summary("1", { status: "in_progress" }),
        summary("2", { status: "closed", scheduled_at: null, due_at: null }),
      ]),
    });
    const { container } = renderSession(
      <CustomerOrdersCard customerId="c1" />,
      OFFICE,
    );

    const card = await screen.findByRole("region", { name: "Ordens" });
    const table = await within(card).findByRole("table", { name: "Ordens" });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(3);
    expect(
      within(rows[1]!).getByRole("link", { name: "OS-2026-000001" }),
    ).toHaveAttribute("href", "/work-orders/1");
    expect(within(rows[1]!).getByText("Em execução")).toBeInTheDocument();
    expect(within(rows[2]!).getByText("Fechada")).toBeInTheDocument();
    expect(
      within(card).getByRole("link", {
        name: "Ver todas as ordens do cliente",
      }),
    ).toHaveAttribute("href", "/work-orders?customer_id=c1");
    const request = new URL(calls[0]!.url);
    expect(request.searchParams.get("sort")).toBe("-number");
    expect(request.searchParams.get("per_page")).toBe("10");
    await expectNoA11yViolations(container);
  });

  it("states: empty, a failure with a retry, and no link to the whole list when there is nothing to list", async () => {
    mockApi({ [CUSTOMER_ORDERS]: page([]) });
    const empty = renderSession(<CustomerOrdersCard customerId="c1" />, OFFICE);
    expect(
      await screen.findByText("As ordens deste cliente aparecem aqui."),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("link", { name: "Ver todas as ordens do cliente" }),
    ).toBeNull();
    empty.unmount();

    let attempts = 0;
    mockApi({
      [CUSTOMER_ORDERS]: () =>
        ++attempts === 1
          ? problem(500, "internal_error")
          : page([summary("1")]),
    });
    const user = userEvent.setup();
    renderSession(<CustomerOrdersCard customerId="c1" />, OFFICE);
    expect(
      await screen.findByText("Não foi possível carregar ordens."),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(
      (await screen.findAllByRole("link", { name: "OS-2026-000001" })).length,
    ).toBeGreaterThan(0);
  });

  it("pages the history with the footer of the lists", async () => {
    const calls = mockApi({
      [CUSTOMER_ORDERS]: json(200, {
        data: [summary("1")],
        meta: {
          page: 1,
          per_page: 10,
          total: 25,
          last_page: 3,
          from: 1,
          to: 10,
        },
        links: { first: "", last: "", prev: null, next: "x" },
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerOrdersCard customerId="c1" />, OFFICE);

    await screen.findAllByRole("link", { name: "OS-2026-000001" });
    await user.click(screen.getByRole("button", { name: "Próxima" }));

    await waitFor(() => expect(calls).toHaveLength(2));
    expect(new URL(calls.at(-1)!.url).searchParams.get("page")).toBe("2");
  });
});

describe("cartão Histórico de ordens do técnico (SCR-19)", () => {
  const ITEMS = [
    summary("1", { status: "assigned", relation: "current" }),
    summary("2", {
      status: "closed",
      relation: "previous",
      technician: { id: "t2", name: "Outro" },
    }),
  ];

  it("lists the current and previous orders with the vínculo, and filters by it", async () => {
    const calls = mockApi({ [TECHNICIAN_ORDERS]: page(ITEMS) });
    const user = userEvent.setup();
    const { container } = renderSession(
      <TechnicianOrdersCard technicianId="t1" />,
      OFFICE,
    );

    const card = await screen.findByRole("region", {
      name: "Histórico de ordens",
    });
    const rows = within(await within(card).findByRole("table")).getAllByRole(
      "row",
    );
    expect(within(rows[1]!).getByText("Atual")).toBeInTheDocument();
    expect(within(rows[2]!).getByText("Anterior")).toBeInTheDocument();
    expect(new URL(calls[0]!.url).searchParams.get("relation")).toBe("any");

    await user.selectOptions(
      within(card).getByRole("combobox", { name: "Vínculo" }),
      "previous",
    );
    await within(card).findByRole("table");
    expect(new URL(calls.at(-1)!.url).searchParams.get("relation")).toBe(
      "previous",
    );
    await expectNoA11yViolations(container);
  });

  it("the Technician reading his own profile has no filter: he sees only the orders that are his now", async () => {
    mockApi({ [TECHNICIAN_ORDERS]: page([ITEMS[0]!]) });
    renderSession(<TechnicianOrdersCard technicianId="t1" />, TECHNICIAN);

    const card = await screen.findByRole("region", {
      name: "Histórico de ordens",
    });
    expect(
      within(card).queryByRole("combobox", { name: "Vínculo" }),
    ).toBeNull();
    expect(await within(card).findByText("Atual")).toBeInTheDocument();
  });

  it("states: empty with its explanation, and an empty result of the filter with a way to clear it", async () => {
    mockApi({ [TECHNICIAN_ORDERS]: page([]) });
    const user = userEvent.setup();
    renderSession(<TechnicianOrdersCard technicianId="t1" />, OFFICE);

    expect(
      await screen.findByText(
        /As ordens que este técnico atendeu aparecem aqui/,
      ),
    ).toBeInTheDocument();
    await user.selectOptions(
      screen.getByRole("combobox", { name: "Vínculo" }),
      "current",
    );
    expect(
      await screen.findByText("Nenhuma ordem com esses filtros"),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Limpar filtros" }));
    expect(
      await screen.findByText(
        /As ordens que este técnico atendeu aparecem aqui/,
      ),
    ).toBeInTheDocument();
  });
});
