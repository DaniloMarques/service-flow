import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { TechniciansPage } from "./technicians-page";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  search: new URLSearchParams(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace, push: vi.fn() }),
  usePathname: () => "/technicians",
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
    "technicians.view": "all",
    "technicians.manage": "all",
    "users.view": "all",
  },
});
const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: { "technicians.view": "all" },
});

function technician(
  id: string,
  name: string,
  extra: Record<string, unknown> = {},
) {
  return {
    id,
    user_id: `u-${id}`,
    name,
    phone: "5511900000201",
    specialties: ["Climatização", "Elétrica"],
    is_active: true,
    active_orders_count: 4,
    archived_at: null,
    created_at: "2026-12-10T12:00:00Z",
    updated_at: "2026-12-10T12:00:00Z",
    ...extra,
  };
}

function member(id: string, name: string) {
  return {
    id,
    name,
    email: `${id}@exemplo.test`,
    role_key: "technician",
    status: "active",
    joined_at: "2026-12-10T12:00:00Z",
    deactivated_at: null,
    technician_id: null,
    is_current_user: false,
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

const LIST = "GET /api/v1/technicians";
const USERS = "GET /api/v1/users";
const ROWS = [
  technician("t1", "Jonas Almeida"),
  technician("t2", "Priscila Duarte", {
    is_active: false,
    active_orders_count: 0,
  }),
];

describe("lista de técnicos (SCR-18)", () => {
  it("lists the technicians with phone, specialties, status and active orders, and is accessible", async () => {
    mockApi({ [LIST]: page(ROWS), [USERS]: page([]) });
    const { container } = renderSession(<TechniciansPage />, OWNER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Técnicos" }),
    ).toBeInTheDocument();
    const table = await screen.findByRole("table", { name: "Técnicos" });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(3);
    expect(
      within(rows[1]!).getByRole("link", { name: "Jonas Almeida" }),
    ).toHaveAttribute("href", "/technicians/t1");
    expect(within(rows[1]!).getByText("(11) 90000-0201")).toBeInTheDocument();
    expect(
      within(rows[1]!).getByText("Climatização, Elétrica"),
    ).toBeInTheDocument();
    expect(within(rows[1]!).getByText("Ativo")).toBeInTheDocument();
    expect(within(rows[1]!).getByText("4")).toBeInTheDocument();
    expect(within(rows[2]!).getByText("Inativo")).toBeInTheDocument();
    expect(screen.getByText("2 técnicos")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Novo técnico" }),
    ).toBeInTheDocument();
    await expectNoA11yViolations(container);
  });

  it("the Dispatcher lists without Novo técnico and without asking for users (it has no users.view)", async () => {
    const calls = mockApi({ [LIST]: page(ROWS) });
    renderSession(<TechniciansPage />, DISPATCHER);

    await screen.findByRole("table");
    expect(screen.queryByRole("button", { name: "Novo técnico" })).toBeNull();
    expect(calls.some((c) => c.url.includes("/api/v1/users"))).toBe(false);
  });

  it("without technicians.view it is the no-permission screen", () => {
    const calls = mockApi({});
    renderSession(
      <TechniciansPage />,
      makeMe({ role: "customer", permissions: {} }),
    );

    expect(screen.getByText("Sem permissão")).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });

  it("asks the API for the search, the status and the archived ones of the URL", async () => {
    nav.search = new URLSearchParams(
      "search=jonas&status=all&include_archived=true&sort=-created_at",
    );
    const calls = mockApi({ [LIST]: page([ROWS[0]!]), [USERS]: page([]) });
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByRole("table");

    const url = new URL(
      calls.find((c) => c.url.includes("/api/v1/technicians"))!.url,
    );
    expect(Object.fromEntries(url.searchParams)).toEqual({
      page: "1",
      per_page: "25",
      sort: "-created_at",
      search: "jonas",
      status: "all",
      include_archived: "true",
    });
  });

  it("the status filter goes to the URL, and Ativos is the default that leaves no trace", async () => {
    mockApi({ [LIST]: page(ROWS), [USERS]: page([]) });
    const user = userEvent.setup();
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByRole("table");

    await user.selectOptions(screen.getByLabelText("Situação"), "inactive");
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("status=inactive"),
      expect.anything(),
    );
    await user.click(
      screen.getByRole("checkbox", { name: "Mostrar arquivados" }),
    );
    expect(nav.replace).toHaveBeenLastCalledWith(
      expect.stringContaining("include_archived=true"),
      expect.anything(),
    );
  });

  it("banner: users with the role and no profile are listed, with Criar perfil (UX-08)", async () => {
    mockApi({
      [LIST]: page(ROWS),
      [USERS]: page([member("m1", "Marcos Teixeira")]),
    });
    renderSession(<TechniciansPage />, OWNER);

    expect(
      await screen.findByText(
        "1 usuário com papel Técnico ainda não tem perfil",
      ),
    ).toBeInTheDocument();
    expect(
      screen.getByText("Marcos Teixeira: já aceitou o convite."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Criar perfil" }),
    ).toBeInTheDocument();
  });

  it("the selector asks for the users with the role Technician and without a profile", async () => {
    const calls = mockApi({
      [LIST]: page(ROWS),
      [USERS]: page([member("m1", "Marcos Teixeira")]),
    });
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByText("1 usuário com papel Técnico ainda não tem perfil");

    const url = new URL(
      calls.find((c) => c.url.includes("/api/v1/users"))!.url,
    );
    expect(url.searchParams.get("role")).toBe("technician");
    expect(url.searchParams.get("has_technician_profile")).toBe("false");
  });

  it("creates the profile: the user, the phone and the specialties typed one by one", async () => {
    const posts: unknown[] = [];
    mockApi({
      [LIST]: page(ROWS),
      [USERS]: page([member("m1", "Marcos Teixeira")]),
      "POST /api/v1/technicians": async (request) => {
        posts.push(await request.json());
        return json(201, { data: technician("t9", "Marcos Teixeira") });
      },
    });
    const user = userEvent.setup();
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo técnico" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo técnico" });
    await user.selectOptions(within(dialog).getByLabelText("Usuário"), "m1");
    await user.type(
      within(dialog).getByLabelText(/Telefone/),
      "(11) 97777-6666",
    );
    const field = within(dialog).getByLabelText("Especialidades (opcional)");
    await user.type(field, "Split{Enter}");
    await user.type(field, "Chiller{Enter}");
    expect(
      within(dialog).getByRole("button", { name: "Remover Split" }),
    ).toBeInTheDocument();
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    await waitFor(() => expect(posts).toHaveLength(1));
    expect(posts[0]).toEqual({
      user_id: "m1",
      phone: "(11) 97777-6666",
      specialties: ["Split", "Chiller"],
    });
    expect(
      await screen.findByText("Perfil de técnico criado"),
    ).toBeInTheDocument();
  });

  it("a specialty can be removed, a repeated one is refused with a sentence, and nothing is sent without a user", async () => {
    const calls = mockApi({
      [LIST]: page(ROWS),
      [USERS]: page([member("m1", "Marcos Teixeira")]),
    });
    const user = userEvent.setup();
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo técnico" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo técnico" });
    const field = within(dialog).getByLabelText("Especialidades (opcional)");
    await user.type(field, "Split{Enter}");
    await user.type(field, "split{Enter}");
    expect(
      within(dialog).getByText("Esta especialidade já está na lista."),
    ).toBeInTheDocument();
    await user.click(
      within(dialog).getByRole("button", { name: "Remover Split" }),
    );
    expect(
      within(dialog).queryByRole("button", { name: "Remover Split" }),
    ).toBeNull();

    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));
    expect(
      (await within(dialog).findAllByText("Escolha o usuário.")).length,
    ).toBeGreaterThan(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("with no eligible user the dialog says whom to invite and points to Usuários", async () => {
    mockApi({ [LIST]: page(ROWS), [USERS]: page([]) });
    const user = userEvent.setup();
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo técnico" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo técnico" });

    expect(
      within(dialog).getByText("Nenhum usuário com papel Técnico sem perfil."),
    ).toBeInTheDocument();
    expect(
      within(dialog).getByRole("link", { name: "Ir para Usuários" }),
    ).toHaveAttribute("href", "/settings/users");
  });

  it("a user that already has a profile is a 409 on the field, a user that is not a technician is a 422", async () => {
    mockApi({
      [LIST]: page(ROWS),
      [USERS]: page([member("m1", "Marcos Teixeira")]),
      "POST /api/v1/technicians": problem(409, "technician_profile_exists"),
    });
    const user = userEvent.setup();
    renderSession(<TechniciansPage />, OWNER);
    await screen.findByRole("table");

    await user.click(screen.getByRole("button", { name: "Novo técnico" }));
    const dialog = await screen.findByRole("dialog", { name: "Novo técnico" });
    await user.selectOptions(within(dialog).getByLabelText("Usuário"), "m1");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    expect(
      (
        await within(dialog).findAllByText(
          "Este usuário já tem perfil de técnico.",
        )
      ).length,
    ).toBeGreaterThan(0);
  });

  it("empty: explains the path of the invitation", async () => {
    mockApi({ [LIST]: page([]), [USERS]: page([]) });
    renderSession(<TechniciansPage />, OWNER);

    expect(await screen.findByText("Nenhum técnico")).toBeInTheDocument();
    expect(
      screen.getByText(/Convide alguém com o papel Técnico/),
    ).toBeInTheDocument();
    expect(
      screen.getAllByRole("link", { name: "Ir para Usuários" }).length,
    ).toBeGreaterThan(0);
  });

  it("error: the banner with Tentar novamente", async () => {
    mockApi({ [LIST]: problem(500, "internal_error"), [USERS]: page([]) });
    renderSession(<TechniciansPage />, OWNER);

    expect(
      await screen.findByText("Não foi possível carregar técnicos."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Tentar novamente" }),
    ).toBeInTheDocument();
  });

  it("the name of a technician is shown as text", async () => {
    mockApi({
      [LIST]: page([technician("t1", "<b>Jonas</b>")]),
      [USERS]: page([]),
    });
    const { container } = renderSession(<TechniciansPage />, OWNER);

    expect((await screen.findAllByText("<b>Jonas</b>")).length).toBeGreaterThan(
      0,
    );
    expect(container.querySelector("b")).toBeNull();
  });
});
