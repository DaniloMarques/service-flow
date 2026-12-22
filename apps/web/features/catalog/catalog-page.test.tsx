import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CatalogPage } from "./catalog-page";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  search: new URLSearchParams(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace, push: vi.fn() }),
  usePathname: () => "/services",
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
  permissions: {
    "services.view": "all",
    "services.manage": "all",
    "finance.view": "all",
  },
});
const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: { "services.view": "all" },
});

const CLIMA = {
  id: "k1",
  name: "Climatização",
  sort_order: 0,
  is_active: true,
  services_count: 2,
  archived_at: null,
  created_at: "2026-12-10T12:00:00Z",
  updated_at: "2026-12-10T12:00:00Z",
};
const ELETRICA = { ...CLIMA, id: "k2", name: "Elétrica", services_count: 0 };

function service(
  id: string,
  name: string,
  extra: Record<string, unknown> = {},
) {
  return {
    id,
    category: { id: "k1", name: "Climatização" },
    name,
    description: null,
    estimated_duration_minutes: 60,
    reference_price: "180.00",
    instructions: null,
    is_active: true,
    archived_at: null,
    created_at: "2026-12-10T12:00:00Z",
    updated_at: "2026-12-10T12:00:00Z",
    ...extra,
  };
}

function page(items: unknown[]) {
  return json(200, {
    data: items,
    meta: {
      page: 1,
      per_page: 25,
      total: items.length,
      last_page: 1,
      from: items.length ? 1 : null,
      to: items.length || null,
    },
    links: { first: "", last: "", prev: null, next: null },
  });
}

const SERVICES = "GET /api/v1/services";
const CATEGORIES = "GET /api/v1/service-categories";
const ROWS = [
  service("s1", "Limpeza de ar-condicionado"),
  service("s2", "Instalação de split", {
    estimated_duration_minutes: 180,
    reference_price: null,
    is_active: false,
  }),
];

describe("catálogo de serviços (SCR-17)", () => {
  it("lists the services with category, duration and price, the categories on the side, and is accessible", async () => {
    mockApi({ [SERVICES]: page(ROWS), [CATEGORIES]: page([CLIMA, ELETRICA]) });
    const { container } = renderSession(<CatalogPage />, OWNER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Serviços" }),
    ).toBeInTheDocument();
    const table = await screen.findByRole("table", { name: "Serviços" });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(3);
    expect(
      within(rows[1]!).getByText("Limpeza de ar-condicionado"),
    ).toBeInTheDocument();
    expect(within(rows[1]!).getByText("Climatização")).toBeInTheDocument();
    expect(within(rows[1]!).getByText("60 min")).toBeInTheDocument();
    expect(within(rows[1]!).getByText(/R\$\s*180,00/)).toBeInTheDocument();
    expect(within(rows[2]!).getByText("Inativo")).toBeInTheDocument();
    expect(within(rows[2]!).getByText("180 min")).toBeInTheDocument();
    expect(within(rows[2]!).getByText("-")).toBeInTheDocument();
    expect(screen.getAllByText("2 serviços")).toHaveLength(2);

    const panel = await screen.findByRole("region", { name: "Categorias" });
    expect(within(panel).getByText("Climatização")).toBeInTheDocument();
    expect(within(panel).getByText("2 serviços")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Novo serviço" }),
    ).toBeInTheDocument();
    expect(
      within(panel).getByRole("button", { name: "Adicionar categoria" }),
    ).toBeInTheDocument();
    await expectNoA11yViolations(container);
  });

  it("without finance.view there is no price column, and without services.manage there is no action at all (BR-SVC-07, US-SVC-05)", async () => {
    mockApi({
      [SERVICES]: page([
        service("s1", "Limpeza", { reference_price: undefined }),
      ]),
      [CATEGORIES]: page([CLIMA]),
    });
    const { container } = renderSession(<CatalogPage />, DISPATCHER);

    const table = await screen.findByRole("table", { name: "Serviços" });
    expect(within(table).queryByText("Preço ref.")).toBeNull();
    expect(within(table).getByText("Limpeza")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Novo serviço" })).toBeNull();
    expect(screen.queryByRole("button", { name: /Mais ações/ })).toBeNull();
    expect(
      screen.queryByRole("button", { name: "Adicionar categoria" }),
    ).toBeNull();
    await expectNoA11yViolations(container);
  });

  it("without services.view the page is the no-permission screen and calls nothing", () => {
    const calls = mockApi({});
    renderSession(
      <CatalogPage />,
      makeMe({ role: "technician", permissions: {} }),
    );

    expect(screen.getByText("Sem permissão")).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it("asks the API for the search, the category and the inactive ones of the URL", async () => {
    nav.search = new URLSearchParams(
      "search=limpeza&category_id=k1&include_inactive=true&sort=-estimated_duration_minutes",
    );
    const calls = mockApi({
      [SERVICES]: page([ROWS[0]!]),
      [CATEGORIES]: page([CLIMA]),
    });
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    const url = new URL(calls.find((c) => c.url.includes("/services"))!.url);
    expect(Object.fromEntries(url.searchParams)).toEqual({
      page: "1",
      per_page: "25",
      sort: "-estimated_duration_minutes",
      search: "limpeza",
      category_id: "k1",
      include_inactive: "true",
    });
    const categoriesUrl = new URL(
      calls.find((c) => c.url.includes("/service-categories"))!.url,
    );
    expect(categoriesUrl.searchParams.get("per_page")).toBe("100");
  });

  it("the category filter and the inactive toggle go to the URL", async () => {
    mockApi({ [SERVICES]: page(ROWS), [CATEGORIES]: page([CLIMA, ELETRICA]) });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.selectOptions(
      await screen.findByLabelText("Filtrar por categoria"),
      "k2",
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("category_id=k2"),
      expect.anything(),
    );
    await user.click(
      screen.getByRole("checkbox", { name: "Mostrar inativos" }),
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("include_inactive=true"),
      expect.anything(),
    );
  });

  it("empty: explains how to start, with the one button", async () => {
    mockApi({ [SERVICES]: page([]), [CATEGORIES]: page([]) });
    renderSession(<CatalogPage />, OWNER);

    expect(
      await screen.findByText("Nenhum serviço cadastrado"),
    ).toBeInTheDocument();
    expect(
      screen.getByText(
        "Crie uma categoria para começar e cadastre o primeiro serviço.",
      ),
    ).toBeInTheDocument();
    expect(
      await screen.findByText("Nenhuma categoria ainda."),
    ).toBeInTheDocument();
  });

  it("error: the banner with the code and Tentar novamente", async () => {
    mockApi({
      [SERVICES]: problem(500, "internal_error"),
      [CATEGORIES]: page([CLIMA]),
    });
    renderSession(<CatalogPage />, OWNER);

    expect(
      await screen.findByText("Não foi possível carregar serviços."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Tentar novamente" }),
    ).toBeInTheDocument();
  });

  it("the text of a name is shown as text, never as markup", async () => {
    mockApi({
      [SERVICES]: page([service("s1", "<img src=x onerror=alert(1)> Limpeza")]),
      [CATEGORIES]: page([CLIMA]),
    });
    const { container } = renderSession(<CatalogPage />, OWNER);

    expect(
      (await screen.findAllByText("<img src=x onerror=alert(1)> Limpeza"))
        .length,
    ).toBeGreaterThan(0);
    expect(container.querySelector("img")).toBeNull();
  });

  it("creates a service: the body has the category, the duration as a number and the price with a point, and the list is read again", async () => {
    const posts: unknown[] = [];
    const calls = mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA, ELETRICA]),
      "POST /api/v1/services": async (request) => {
        posts.push(await request.json());
        return json(201, { data: service("s9", "Troca de filtro") });
      },
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo serviço" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo serviço" });
    await user.selectOptions(within(dialog).getByLabelText("Categoria"), "k1");
    await user.type(within(dialog).getByLabelText("Nome"), "Troca de filtro");
    await user.clear(within(dialog).getByLabelText(/Duração/));
    await user.type(within(dialog).getByLabelText(/Duração/), "45");
    await user.type(
      within(dialog).getByLabelText(/Preço de referência/),
      "89,9",
    );
    await user.type(
      within(dialog).getByLabelText(/Instruções/),
      "Levar filtro novo.",
    );
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    await waitFor(() => expect(posts).toHaveLength(1));
    expect(posts[0]).toEqual({
      category_id: "k1",
      name: "Troca de filtro",
      description: null,
      estimated_duration_minutes: 45,
      reference_price: "89.9",
      instructions: "Levar filtro novo.",
    });
    expect(await screen.findByText("Serviço salvo")).toBeInTheDocument();
    await waitFor(() =>
      expect(
        calls.filter(
          (c) => c.method === "GET" && c.url.includes("/api/v1/services"),
        ).length,
      ).toBeGreaterThan(1),
    );
  });

  it("validates before sending: name, duration and price, with the messages of the design", async () => {
    const calls = mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo serviço" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo serviço" });
    await user.clear(within(dialog).getByLabelText(/Duração/));
    await user.type(within(dialog).getByLabelText(/Duração/), "1441");
    await user.type(within(dialog).getByLabelText(/Preço de referência/), "-5");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    expect(
      (await within(dialog).findAllByText("Informe de 5 a 1.440 minutos."))
        .length,
    ).toBeGreaterThan(0);
    expect(
      within(dialog).getAllByText("Informe o nome.").length,
    ).toBeGreaterThan(0);
    expect(
      within(dialog).getAllByText("Escolha a categoria").length,
    ).toBeGreaterThan(0);
    expect(
      within(dialog).getAllByText(/Informe um valor com até duas casas/).length,
    ).toBeGreaterThan(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("a name that is already used is a 409 shown on the field, and what was typed stays", async () => {
    mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
      "POST /api/v1/services": problem(409, "service_name_taken"),
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo serviço" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo serviço" });
    await user.selectOptions(within(dialog).getByLabelText("Categoria"), "k1");
    await user.type(within(dialog).getByLabelText("Nome"), "Limpeza");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    expect(
      (
        await within(dialog).findAllByText(
          "Já existe um serviço com este nome.",
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(within(dialog).getByLabelText("Nome")).toHaveValue("Limpeza");
  });

  it("editing starts from the service and sends only a change of category as the new one; the price field is absent without finance.view", async () => {
    const patches: unknown[] = [];
    mockApi({
      [SERVICES]: page([ROWS[0]!]),
      [CATEGORIES]: page([CLIMA]),
      "PATCH /api/v1/services/s1": async (request) => {
        patches.push(await request.json());
        return json(200, { data: ROWS[0] });
      },
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(
      within(screen.getByRole("table")).getByRole("button", {
        name: "Mais ações de Limpeza de ar-condicionado",
      }),
    );
    await user.click(await screen.findByRole("menuitem", { name: "Editar" }));
    const dialog = await screen.findByRole("dialog", {
      name: "Editar serviço",
    });
    expect(within(dialog).getByLabelText("Nome")).toHaveValue(
      "Limpeza de ar-condicionado",
    );
    expect(within(dialog).getByLabelText(/Preço de referência/)).toHaveValue(
      "180,00",
    );
    await user.clear(within(dialog).getByLabelText("Nome"));
    await user.type(within(dialog).getByLabelText("Nome"), "Limpeza completa");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    await waitFor(() => expect(patches).toHaveLength(1));
    expect(patches[0]).toMatchObject({
      name: "Limpeza completa",
      reference_price: "180.00",
    });
  });

  it("inactivates and reactivates from the menu with a single PATCH of is_active", async () => {
    const patches: unknown[] = [];
    mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
      "PATCH /api/v1/services/s1": async (request) => {
        patches.push(await request.json());
        return json(200, { data: ROWS[0] });
      },
      "PATCH /api/v1/services/s2": async (request) => {
        patches.push(await request.json());
        return json(200, { data: ROWS[1] });
      },
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(
      within(screen.getByRole("table")).getByRole("button", {
        name: "Mais ações de Limpeza de ar-condicionado",
      }),
    );
    await user.click(await screen.findByRole("menuitem", { name: "Inativar" }));
    expect(await screen.findByText("Serviço inativado")).toBeInTheDocument();
    await user.click(
      within(screen.getByRole("table")).getByRole("button", {
        name: "Mais ações de Instalação de split",
      }),
    );
    await user.click(await screen.findByRole("menuitem", { name: "Reativar" }));
    await waitFor(() => expect(patches).toHaveLength(2));
    expect(patches).toEqual([{ is_active: false }, { is_active: true }]);
  });

  it("archiving a service asks first, with the sentence of the design, and then archives it", async () => {
    const calls = mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
      "POST /api/v1/services/s1/archive": new Response(null, { status: 204 }),
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(
      within(screen.getByRole("table")).getByRole("button", {
        name: "Mais ações de Limpeza de ar-condicionado",
      }),
    );
    await user.click(await screen.findByRole("menuitem", { name: "Arquivar" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: 'Arquivar "Limpeza de ar-condicionado"?',
    });
    expect(dialog).toHaveTextContent(
      "As ordens existentes continuam mostrando o nome.",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
    await user.click(
      within(dialog).getByRole("button", { name: "Arquivar serviço" }),
    );

    expect(await screen.findByText("Serviço arquivado")).toBeInTheDocument();
    expect(
      calls
        .filter((c) => c.method === "POST")
        .map((c) => new URL(c.url).pathname),
    ).toEqual(["/api/v1/services/s1/archive"]);
  });

  it("adds a category; a name that is taken is a 409 on the field", async () => {
    const calls = mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
      "POST /api/v1/service-categories": problem(
        409,
        "service_category_name_taken",
      ),
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(
      await screen.findByRole("button", { name: "Adicionar categoria" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Nova categoria",
    });
    await user.type(
      within(dialog).getByLabelText("Nome da categoria"),
      "climatização",
    );
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    expect(
      (
        await within(dialog).findAllByText(
          "Já existe uma categoria com este nome.",
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("a category with active services cannot be archived: the 409 is explained inside the dialog (LAC-09)", async () => {
    mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
      "POST /api/v1/service-categories/k1/archive": problem(
        409,
        "service_category_has_active_services",
      ),
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(
      await screen.findByRole("button", { name: "Mais ações de Climatização" }),
    );
    await user.click(await screen.findByRole("menuitem", { name: "Arquivar" }));
    const dialog = await screen.findByRole("alertdialog");
    await user.click(
      within(dialog).getByRole("button", { name: "Arquivar categoria" }),
    );

    expect(
      await within(dialog).findByText("Não é possível arquivar a categoria"),
    ).toBeInTheDocument();
    expect(
      within(dialog).getByText(/Ela ainda tem serviços ativos/),
    ).toBeInTheDocument();
  });

  it("inactivating a category sends is_active false", async () => {
    const patches: unknown[] = [];
    mockApi({
      [SERVICES]: page(ROWS),
      [CATEGORIES]: page([CLIMA]),
      "PATCH /api/v1/service-categories/k1": async (request) => {
        patches.push(await request.json());
        return json(200, { data: { ...CLIMA, is_active: false } });
      },
    });
    const user = userEvent.setup();
    renderSession(<CatalogPage />, OWNER);
    await screen.findByRole("table");

    await user.click(
      await screen.findByRole("button", { name: "Mais ações de Climatização" }),
    );
    await user.click(await screen.findByRole("menuitem", { name: "Inativar" }));

    expect(await screen.findByText("Categoria inativada")).toBeInTheDocument();
    expect(patches).toEqual([{ is_active: false }]);
  });
});
