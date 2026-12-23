import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { detail, summary } from "./test-data";
import { WorkOrdersPage } from "./work-orders-page";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  search: new URLSearchParams("view=board"),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace, push: vi.fn() }),
  usePathname: () => "/work-orders",
  useSearchParams: () => nav.search,
}));

beforeEach(() => {
  nav.search = new URLSearchParams("view=board");
});
afterEach(() => {
  vi.unstubAllGlobals();
  nav.replace.mockReset();
});

const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: {
    "work_orders.view": "all",
    "work_orders.create": "all",
    "customers.view": "all",
  },
});

const BOARD = "GET /api/v1/work-orders/board";
const COLUMN = "GET /api/v1/work-orders/board/open";
const TECHNICIANS = "GET /api/v1/technicians";

function column(
  status: string,
  items: unknown[],
  total = items.length,
  next: string | null = null,
) {
  return { status, total, items, next_cursor: next };
}

const COLUMNS = [
  column(
    "open",
    [
      summary("1", { status: "open", technician: null, scheduled_at: null }),
      summary("2", { status: "open", priority: "urgent" }),
    ],
    4,
    "cursor-1",
  ),
  column("assigned", [
    summary("3", {
      status: "assigned",
      allowed_actions: ["schedule", "cancel"],
      priority: "high",
      is_overdue: true,
      due_at: "2026-12-01T21:00:00Z",
    }),
  ]),
  column("scheduled", []),
  column("in_progress", []),
  column("waiting", []),
  column("completed", []),
];

const technicians = json(200, {
  data: [],
  meta: {
    page: 1,
    per_page: 100,
    total: 0,
    last_page: 1,
    from: null,
    to: null,
  },
  links: { first: "", last: "", prev: null, next: null },
});

describe("quadro de ordens (SCR-09)", () => {
  it("shows the six columns with the total in the title and the cards, and is accessible", async () => {
    const calls = mockApi({
      [BOARD]: json(200, { data: { columns: COLUMNS } }),
      [TECHNICIANS]: technicians,
    });
    const { container } = renderSession(<WorkOrdersPage />, DISPATCHER);

    const open = await screen.findByRole("region", { name: "Aberta (4)" });
    expect(within(open).getAllByRole("listitem")).toHaveLength(2);
    expect(
      within(open).getByRole("link", { name: "Abrir ordem OS-2026-000001" }),
    ).toHaveAttribute("href", "/work-orders/1");
    expect(within(open).getByText("Urgente")).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Atribuída (1)" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Agendada (0)" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Concluída (0)" }),
    ).toBeInTheDocument();
    // High is bold text and overdue is said in words; the one button is the next action of the order
    const assigned = screen.getByRole("region", { name: "Atribuída (1)" });
    expect(within(assigned).getByText("Alta")).toBeInTheDocument();
    expect(within(assigned).getByText(/Atrasada há/)).toBeInTheDocument();
    expect(within(assigned).getAllByRole("button")).toHaveLength(1);
    expect(screen.getAllByText("Nenhuma ordem").length).toBeGreaterThanOrEqual(
      4,
    );

    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders/board",
      )!.url,
    );
    expect(Object.fromEntries(request.searchParams)).toEqual({ limit: "25" });
    await expectNoA11yViolations(container);
  });

  it("the button of a card reads the order and opens the same dialog as the detail; an order being executed has no button", async () => {
    mockApi({
      [BOARD]: json(200, {
        data: {
          columns: [
            column("open", [
              summary("1", { status: "open", allowed_actions: ["cancel"] }),
              summary("2", { status: "completed", allowed_actions: ["close"] }),
              summary("4", {
                status: "in_progress",
                allowed_actions: ["complete", "pause"],
              }),
            ]),
          ],
        },
      }),
      "GET /api/v1/work-orders/2": json(200, {
        data: detail("2", { status: "completed", allowed_actions: ["close"] }),
      }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    const open = await screen.findByRole("region", { name: "Aberta (3)" });
    // "Cancelar" is never the action of a card, and nothing is offered to the office while the order is executed
    expect(within(open).getAllByRole("button")).toHaveLength(1);
    await user.click(
      within(open).getByRole("button", { name: "Fechar (OS-2026-000002)" }),
    );

    await waitFor(
      () => expect(screen.getByRole("alertdialog")).toBeInTheDocument(),
      {
        timeout: 3000,
      },
    );
  });

  it("'Carregar mais' of a column asks for the next cards by cursor, repeats the filters, and ends when there is no more", async () => {
    nav.search = new URLSearchParams(
      "view=board&priority=urgent,high&search=aurora",
    );
    let page = 0;
    const calls = mockApi({
      [BOARD]: json(200, { data: { columns: COLUMNS } }),
      [COLUMN]: () =>
        json(200, {
          data: [summary(`${10 + page++}`, { status: "open" })],
          meta: {
            limit: 25,
            has_more: false,
            next_cursor: null,
            prev_cursor: null,
            total: 4,
          },
        }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    const open = await screen.findByRole("region", { name: "Aberta (4)" });
    await user.click(
      within(open).getByRole("button", {
        name: "Carregar mais ordens de Aberta",
      }),
    );

    await waitFor(() =>
      expect(within(open).getAllByRole("listitem")).toHaveLength(3),
    );
    expect(
      within(open).queryByRole("button", { name: /Carregar mais/ }),
    ).toBeNull();
    const request = new URL(
      calls.find(
        (call) =>
          new URL(call.url).pathname === "/api/v1/work-orders/board/open",
      )!.url,
    );
    expect(Object.fromEntries(request.searchParams)).toEqual({
      priority: "urgent,high",
      search: "aurora",
      limit: "25",
      cursor: "cursor-1",
    });
  });

  it("a failure while loading more keeps the cards and says so inside the column", async () => {
    mockApi({
      [BOARD]: json(200, { data: { columns: COLUMNS } }),
      [COLUMN]: problem(422, "validation_failed", {
        errors: { cursor: [{ code: "invalid_format", message: "x" }] },
      }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    const open = await screen.findByRole("region", { name: "Aberta (4)" });
    await user.click(
      within(open).getByRole("button", { name: /Carregar mais/ }),
    );

    expect(
      await within(open).findByText(
        /Não foi possível carregar mais ordens desta coluna/,
      ),
    ).toBeInTheDocument();
    expect(within(open).getAllByRole("listitem")).toHaveLength(2);
  });

  it("'Mostrar fechadas e canceladas' is a filter of the URL and the API gets include_closed", async () => {
    nav.search = new URLSearchParams("view=board&include_closed=true");
    const calls = mockApi({
      [BOARD]: json(200, {
        data: {
          columns: [...COLUMNS, column("closed", []), column("cancelled", [])],
        },
      }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(
      await screen.findByRole("region", { name: "Fechada (0)" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("region", { name: "Cancelada (0)" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("checkbox", { name: "Mostrar fechadas e canceladas" }),
    ).toBeChecked();
    const request = new URL(
      calls.find(
        (call) => new URL(call.url).pathname === "/api/v1/work-orders/board",
      )!.url,
    );
    expect(request.searchParams.get("include_closed")).toBe("true");

    await user.click(
      screen.getByRole("checkbox", { name: "Mostrar fechadas e canceladas" }),
    );
    expect(nav.replace).toHaveBeenLastCalledWith("/work-orders?view=board", {
      scroll: false,
    });
  });

  it("on a narrow screen a select chooses the column that is shown, and the others are hidden", async () => {
    mockApi({
      [BOARD]: json(200, { data: { columns: COLUMNS } }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);
    await screen.findByRole("region", { name: "Aberta (4)" });

    const select = screen.getByRole("combobox", { name: "Coluna" });
    expect(within(select).getAllByRole("option")).toHaveLength(6);
    await user.selectOptions(select, "assigned");

    expect(
      screen.getByRole("region", { name: "Aberta (4)", hidden: true }),
    ).toHaveClass("max-md:hidden");
    expect(
      screen.getByRole("region", { name: "Atribuída (1)" }),
    ).not.toHaveClass("max-md:hidden");
  });

  it("states: loading, and a failure with a retry", async () => {
    let attempts = 0;
    mockApi({
      [BOARD]: () =>
        ++attempts === 1
          ? problem(500, "internal_error")
          : json(200, { data: { columns: COLUMNS } }),
      [TECHNICIANS]: technicians,
    });
    const user = userEvent.setup();
    renderSession(<WorkOrdersPage />, DISPATCHER);

    expect(screen.getByText("Carregando o quadro")).toBeInTheDocument();
    expect(
      await screen.findByText("Não foi possível carregar o quadro."),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(
      await screen.findByRole("region", { name: "Aberta (4)" }),
    ).toBeInTheDocument();
  });

  it("the way back to the list is a link, and the board is the current view", async () => {
    mockApi({
      [BOARD]: json(200, { data: { columns: COLUMNS } }),
      [TECHNICIANS]: technicians,
    });
    renderSession(<WorkOrdersPage />, DISPATCHER);

    const tabs = await screen.findByRole("navigation", {
      name: "Visões da lista",
    });
    expect(within(tabs).getByRole("link", { name: "Ordens" })).toHaveAttribute(
      "href",
      "/work-orders",
    );
    expect(within(tabs).getByRole("link", { name: "Quadro" })).toHaveAttribute(
      "aria-current",
      "page",
    );
  });
});
