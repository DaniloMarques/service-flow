import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CustomersPage } from "./customers-page";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  search: new URLSearchParams(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace, push: vi.fn() }),
  usePathname: () => "/customers",
  useSearchParams: () => nav.search,
}));

beforeEach(() => {
  nav.search = new URLSearchParams();
});
afterEach(() => {
  vi.unstubAllGlobals();
  nav.replace.mockReset();
});

const OWNER = makeMe({
  role: "owner",
  permissions: { "customers.view": "all", "customers.create": "all" },
});
const READER = makeMe({
  role: "dispatcher",
  permissions: { "customers.view": "all" },
});

function customer(
  id: string,
  name: string,
  extra: Record<string, unknown> = {},
) {
  return {
    id,
    type: "company",
    name,
    trade_name: null,
    email: `${id}@exemplo.test`,
    phone: "5511900000119",
    primary_city: "São Paulo",
    primary_state: "SP",
    active_orders_count: 2,
    archived_at: null,
    ...extra,
  };
}

const ROWS = [
  customer("c1", "Condomínio Aurora"),
  customer("c2", "Marta Silva", {
    type: "individual",
    primary_city: null,
    active_orders_count: 0,
  }),
  customer("c3", "Padaria Antiga", { archived_at: "2026-12-10T12:00:00Z" }),
];

function page(items: unknown[], total = items.length) {
  return json(200, {
    data: items,
    meta: {
      page: 1,
      per_page: 25,
      total,
      last_page: 1,
      from: items.length ? 1 : null,
      to: items.length || null,
    },
    links: { first: "", last: "", prev: null, next: null },
  });
}

const LIST = "GET /api/v1/customers";
const SEARCH = "POST /api/v1/customers/search";

describe("lista de clientes (SCR-14)", () => {
  it("lists the customers with type, contact, city and active orders, and is accessible", async () => {
    mockApi({ [LIST]: page(ROWS) });
    const { container } = renderSession(<CustomersPage />, OWNER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Clientes" }),
    ).toBeInTheDocument();
    const table = await screen.findByRole("table", { name: "Clientes" });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(4);
    expect(
      within(rows[1]!).getByRole("link", { name: "Condomínio Aurora" }),
    ).toHaveAttribute("href", "/customers/c1");
    expect(within(rows[1]!).getByText("PJ")).toBeInTheDocument();
    expect(
      within(rows[1]!).getByText(/\(11\) 90000-0119 · c1@exemplo\.test/),
    ).toBeInTheDocument();
    expect(within(rows[1]!).getByText("São Paulo")).toBeInTheDocument();
    expect(within(rows[2]!).getByText("PF")).toBeInTheDocument();
    expect(within(rows[3]!).getByText("Arquivado")).toBeInTheDocument();
    expect(screen.getByText("3 clientes")).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Novo cliente" })).toHaveAttribute(
      "href",
      "/customers/new",
    );
    await expectNoA11yViolations(container);
  });

  it("asks the API for the page, the order and the filters of the URL", async () => {
    nav.search = new URLSearchParams(
      "search=aurora&type=company&include_archived=true&sort=-created_at",
    );
    const calls = mockApi({ [LIST]: page([ROWS[0]!]) });
    renderSession(<CustomersPage />, OWNER);
    await screen.findByRole("table");

    const url = new URL(calls.find((c) => c.url.includes("/customers"))!.url);
    expect(Object.fromEntries(url.searchParams)).toEqual({
      page: "1",
      per_page: "25",
      sort: "-created_at",
      search: "aurora",
      type: "company",
      include_archived: "true",
    });
  });

  it("typing a name goes to the URL; choosing a type and showing the archived do too", async () => {
    mockApi({ [LIST]: page(ROWS) });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);
    await screen.findByRole("table");

    await user.type(
      screen.getByRole("searchbox", { name: "Buscar clientes" }),
      "aurora{Enter}",
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("search=aurora"),
      { scroll: false },
    );

    await user.selectOptions(
      screen.getByRole("combobox", { name: "Tipo" }),
      "individual",
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("type=individual"),
      { scroll: false },
    );

    await user.click(
      screen.getByRole("checkbox", { name: "Mostrar arquivados" }),
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("include_archived=true"),
      { scroll: false },
    );
  });

  it("a complete CPF goes to the exact search in the body of a POST, never to the URL or to the list", async () => {
    const calls = mockApi({
      [LIST]: page(ROWS),
      [SEARCH]: json(200, {
        data: [ROWS[1]],
        meta: { page: 1, per_page: 25, total: 1, last_page: 1, from: 1, to: 1 },
        links: { first: "", last: "", prev: null, next: null },
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);
    await screen.findByRole("table");

    await user.type(
      screen.getByRole("searchbox", { name: "Buscar clientes" }),
      "529.982.247-25{Enter}",
    );

    await screen.findByText("Busca por documento");
    expect(
      within(await screen.findByRole("table")).getByText("Marta Silva"),
    ).toBeInTheDocument();
    const post = calls.find(
      (c) => c.method === "POST" && c.url.includes("/customers/search"),
    )!;
    expect(await post.json()).toEqual({ document: "529.982.247-25" });
    // the number is in no address: not in the URL of the page, not in a list request
    expect(nav.replace).not.toHaveBeenCalledWith(
      expect.stringContaining("529"),
      expect.anything(),
    );
    expect(calls.filter((c) => c.url.includes("529"))).toHaveLength(0);

    await user.click(
      screen.getByRole("button", { name: "Limpar a busca por documento" }),
    );
    expect(screen.queryByText("Busca por documento")).toBeNull();
  });

  it("a name is a normal search and goes to the address of the page", async () => {
    const calls = mockApi({ [LIST]: page(ROWS) });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);
    await screen.findByRole("table");

    await user.type(
      screen.getByRole("searchbox", { name: "Buscar clientes" }),
      "Aurora{Enter}",
    );

    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("search=Aurora"),
      { scroll: false },
    );
    expect(
      calls.filter((c) => c.url.includes("/customers/search")),
    ).toHaveLength(0);
  });

  it("a term with 7 digits or more (a phone, a document that is not complete, one with a typo, a prefix or a letter) is searched but never put in the address of the page", async () => {
    const calls = mockApi({ [LIST]: page(ROWS) });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);
    await screen.findByRole("table");
    const box = screen.getByRole("searchbox", { name: "Buscar clientes" });

    for (const term of [
      "(11) 98888-7777",
      "123.456.78",
      "123.456.789-08",
      "12345678",
      "cpf 123.456.789-09",
      "123.456.78a",
      "12.345.678/0001-9x",
    ]) {
      await user.clear(box);
      await user.type(box, `${term}{Enter}`);
      await waitFor(() =>
        expect(
          calls.some(
            (c) =>
              c.method === "GET" &&
              new URL(c.url).searchParams.get("search") === term,
          ),
        ).toBe(true),
      );
    }

    // none of them reached the router (the address), none of them the exact search by document
    expect(nav.replace).not.toHaveBeenCalledWith(
      expect.stringMatching(/search=/),
      expect.anything(),
    );
    expect(
      calls.filter((c) => c.url.includes("/customers/search")),
    ).toHaveLength(0);

    // a short number, six digits, is an ordinary search (a street number, a zip fragment)
    await user.clear(box);
    await user.type(box, "123456{Enter}");
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("search=123456"),
      { scroll: false },
    );
  });

  it("the term in memory is cleared with the filters, and the list goes back to what the address holds", async () => {
    const calls = mockApi({ [LIST]: page([]) });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);
    await screen.findByText("Cadastre seu primeiro cliente");

    await user.type(
      screen.getByRole("searchbox", { name: "Buscar clientes" }),
      "123.456.78{Enter}",
    );
    await user.click(
      await screen.findByRole("button", { name: "Limpar filtros" }),
    );

    await waitFor(() => {
      const last = calls.filter((c) => c.method === "GET").at(-1)!;
      expect(new URL(last.url).searchParams.get("search")).toBeNull();
    });
  });

  it("shows 'Cadastre seu primeiro cliente' with the button on first use, and 'Limpar filtros' when a filter finds nothing", async () => {
    mockApi({ [LIST]: page([]) });
    const { unmount } = renderSession(<CustomersPage />, OWNER);

    expect(
      await screen.findByText("Cadastre seu primeiro cliente"),
    ).toBeInTheDocument();
    expect(
      screen.getAllByRole("link", { name: "Novo cliente" }).length,
    ).toBeGreaterThan(0);
    unmount();

    nav.search = new URLSearchParams("type=individual");
    mockApi({ [LIST]: page([]) });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);
    expect(
      await screen.findByText("Nenhum cliente com esses filtros"),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Limpar filtros" }));
    expect(nav.replace).toHaveBeenLastCalledWith("/customers", {
      scroll: false,
    });
  });

  it("shows the error with the request code and retries", async () => {
    let attempt = 0;
    mockApi({
      [LIST]: () => {
        attempt += 1;
        return attempt === 1 ? problem(500, "internal_error") : page(ROWS);
      },
    });
    const user = userEvent.setup();
    renderSession(<CustomersPage />, OWNER);

    expect(
      await screen.findByText("Não foi possível carregar clientes."),
    ).toBeInTheDocument();
    expect(screen.getByText(/req-test-1/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(await screen.findByRole("table")).toBeInTheDocument();
  });

  it("without customers.create there is no 'Novo cliente'", async () => {
    mockApi({ [LIST]: page(ROWS) });
    renderSession(<CustomersPage />, READER);
    await screen.findByRole("table");

    expect(screen.queryByRole("link", { name: "Novo cliente" })).toBeNull();
  });

  it("the roles without customers.view see the page of no permission and nothing is requested (BR-PER-06)", () => {
    const calls = mockApi({});
    renderSession(
      <CustomersPage />,
      makeMe({
        role: "technician",
        permissions: { "work_orders.view": "own" },
      }),
    );

    expect(
      screen.getByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it("a customer name is shown as text, never as markup", async () => {
    mockApi({ [LIST]: page([customer("c9", "<img src=x onerror=alert(1)>")]) });
    renderSession(<CustomersPage />, OWNER);

    // the table and the narrow list both render the name: as text in each
    const links = await screen.findAllByRole("link", {
      name: "<img src=x onerror=alert(1)>",
    });
    expect(links.length).toBeGreaterThan(0);
    for (const link of links) expect(link.querySelector("img")).toBeNull();
    await waitFor(() => expect(document.querySelector("img")).toBeNull());
  });
});
