import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { UsersPage } from "./users-page";

const nav = vi.hoisted(() => ({
  replace: vi.fn(),
  search: new URLSearchParams(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ replace: nav.replace }),
  usePathname: () => "/settings/users",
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
  permissions: { "users.view": "all", "users.manage": "all" },
});
const ADMIN = makeMe({
  role: "administrator",
  permissions: { "users.view": "all", "users.manage": "all" },
});

function member(
  id: string,
  name: string,
  role: string,
  extra: Record<string, unknown> = {},
) {
  return {
    id,
    name,
    email: `${name.split(" ")[0]!.toLowerCase()}@example.test`,
    role_key: role,
    status: "active",
    joined_at: "2026-12-10T12:00:00Z",
    deactivated_at: null,
    technician_id: null,
    is_current_user: false,
    ...extra,
  };
}

const MEMBERS = [
  member("u-owner", "Marta Ferreira", "owner", { is_current_user: true }),
  member("u-admin", "Camila Nogueira", "administrator"),
  member("u-tech", "Jonas Albuquerque", "technician"),
  member("u-off", "Bia Antiga", "dispatcher", {
    status: "inactive",
    deactivated_at: "2026-12-15T10:00:00Z",
  }),
];

function page(items: unknown[], extra: Record<string, unknown> = {}) {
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
    ...extra,
  });
}

function invitation(
  id: string,
  email: string,
  role: string,
  status: string,
  delivery: string | null,
  extra: Record<string, unknown> = {},
) {
  return {
    id,
    email,
    role_key: role,
    status,
    delivery_status: delivery,
    expires_at: new Date(Date.now() + 6 * 24 * 3600 * 1000).toISOString(),
    last_sent_at: "2026-12-18T14:30:00Z",
    accepted_at: null,
    created_by: { id: "u-owner", name: "Marta Ferreira" },
    created_at: "2026-12-18T14:30:00Z",
    ...extra,
  };
}

const USERS = "GET /api/v1/users";
const INVITATIONS = "GET /api/v1/invitations";

describe("usuários e permissões (SCR-20): aba Usuários", () => {
  it("lists the members with role and state, marks the current user, and is accessible", async () => {
    mockApi({ [USERS]: page(MEMBERS) });
    const { container } = renderSession(<UsersPage />, OWNER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Usuários e permissões" }),
    ).toBeInTheDocument();
    const table = await screen.findByRole("table", {
      name: "Usuários e permissões",
    });
    const rows = within(table).getAllByRole("row");
    expect(rows).toHaveLength(5);
    expect(within(rows[1]!).getByText("Marta Ferreira")).toBeInTheDocument();
    expect(within(rows[1]!).getByText("(você)")).toBeInTheDocument();
    // the Owner row has no select and no action
    expect(within(rows[1]!).queryByRole("combobox")).toBeNull();
    expect(within(rows[1]!).queryByRole("button")).toBeNull();
    expect(within(rows[4]!).getByText("Desativado")).toBeInTheDocument();
    expect(screen.getAllByText("Ativo").length).toBeGreaterThan(0);
    await expectNoA11yViolations(container);
  });

  it("asks the API for the page, the order and the filters of the URL", async () => {
    nav.search = new URLSearchParams(
      "search=jonas&role=technician&status=all&sort=-email",
    );
    const calls = mockApi({ [USERS]: page([MEMBERS[2]!]) });
    renderSession(<UsersPage />, OWNER);
    await screen.findByRole("table");

    const url = new URL(calls.find((c) => c.url.includes("/users"))!.url);
    expect(Object.fromEntries(url.searchParams)).toEqual({
      page: "1",
      per_page: "25",
      sort: "-email",
      search: "jonas",
      role: "technician",
      status: "all",
    });
  });

  it("changing a role asks for a confirmation, then calls PUT /users/{id}/role", async () => {
    const calls = mockApi({
      [USERS]: page(MEMBERS),
      "PUT /api/v1/users/u-tech/role": json(200, {
        data: member("u-tech", "Jonas Albuquerque", "dispatcher"),
      }),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);
    const select = within(await screen.findByRole("table")).getByRole(
      "combobox",
      { name: "Papel de Jonas Albuquerque" },
    );

    expect(
      within(select)
        .getAllByRole("option")
        .map((o) => o.textContent),
    ).toEqual(["Administrador", "Despachante", "Técnico"]);
    await user.selectOptions(select, "dispatcher");

    const dialog = await screen.findByRole("alertdialog", {
      name: "Alterar o papel?",
    });
    expect(dialog).toHaveTextContent(
      "Jonas Albuquerque passa de Técnico para Despachante",
    );
    expect(calls.filter((c) => c.method === "PUT")).toHaveLength(0);
    await user.click(
      within(dialog).getByRole("button", { name: "Alterar papel" }),
    );

    await waitFor(() =>
      expect(screen.getByText("Papel alterado")).toBeInTheDocument(),
    );
    expect(await calls.find((c) => c.method === "PUT")?.json()).toEqual({
      role_key: "dispatcher",
    });
  });

  it("an Administrator is not offered the Administrator role, nor any action on a peer or the Owner", async () => {
    mockApi({ [USERS]: page(MEMBERS) });
    renderSession(<UsersPage />, ADMIN);
    const table = await screen.findByRole("table");

    const select = within(table).getByRole("combobox", {
      name: "Papel de Jonas Albuquerque",
    });
    expect(
      within(select)
        .getAllByRole("option")
        .map((o) => o.textContent),
    ).toEqual(["Despachante", "Técnico"]);
    // Camila is an Administrator, Marta the Owner: text and no button
    const camila = within(table).getByText("Camila Nogueira").closest("tr")!;
    expect(within(camila).queryByRole("combobox")).toBeNull();
    expect(within(camila).queryByRole("button")).toBeNull();
    expect(within(camila).getByText("Administrador")).toBeInTheDocument();
  });

  it("deactivating is destructive, asks first, and shows the orders that block a technician (409 with the list)", async () => {
    const calls = mockApi({
      [USERS]: page(MEMBERS),
      "POST /api/v1/users/u-tech/deactivate": problem(
        409,
        "technician_has_active_orders",
        {
          blocking_orders: [
            { id: "o-1", number: "OS-2026-000123", status: "scheduled" },
            { id: "o-2", number: "OS-2026-000130", status: "in_progress" },
          ],
          blocking_orders_total: 3,
        },
      ),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);
    const row = within(await screen.findByRole("table"))
      .getByText("Jonas Albuquerque")
      .closest("tr")!;

    await user.click(within(row).getByRole("button", { name: "Desativar" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: "Desativar usuário?",
    });
    expect(dialog).toHaveTextContent("perde o acesso agora");
    await user.click(
      within(dialog).getByRole("button", { name: "Desativar usuário" }),
    );

    expect(
      await within(dialog).findByText("Este técnico tem ordens ativas"),
    ).toBeInTheDocument();
    expect(
      within(dialog).getByRole("link", { name: "OS-2026-000123" }),
    ).toHaveAttribute("href", "/work-orders/o-1");
    expect(within(dialog).getByText(/Em execução/)).toBeInTheDocument();
    expect(within(dialog).getByText("e mais 1 ordem")).toBeInTheDocument();
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("deactivates a user and reactivates another, each with its confirmation toast", async () => {
    const calls = mockApi({
      [USERS]: page(MEMBERS),
      "POST /api/v1/users/u-tech/deactivate": json(200, {
        data: member("u-tech", "Jonas Albuquerque", "technician", {
          status: "inactive",
        }),
      }),
      "POST /api/v1/users/u-off/reactivate": json(200, {
        data: member("u-off", "Bia Antiga", "dispatcher"),
      }),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);
    const table = await screen.findByRole("table");
    const tech = within(table).getByText("Jonas Albuquerque").closest("tr")!;

    await user.click(within(tech).getByRole("button", { name: "Desativar" }));
    await user.click(
      within(await screen.findByRole("alertdialog")).getByRole("button", {
        name: "Desativar usuário",
      }),
    );
    await waitFor(() =>
      expect(screen.getByText("Usuário desativado")).toBeInTheDocument(),
    );

    const off = within(table).getByText("Bia Antiga").closest("tr")!;
    await user.click(within(off).getByRole("button", { name: "Reativar" }));
    await waitFor(() =>
      expect(screen.getByText("Usuário reativado")).toBeInTheDocument(),
    );
    expect(
      calls
        .filter((c) => c.method === "POST")
        .map((c) => new URL(c.url).pathname),
    ).toEqual([
      "/api/v1/users/u-tech/deactivate",
      "/api/v1/users/u-off/reactivate",
    ]);
  });

  it("shows the error with a retry, and the empty state with the button to invite", async () => {
    let attempt = 0;
    mockApi({
      [USERS]: () => {
        attempt += 1;
        return attempt === 1 ? problem(500, "internal_error") : page([]);
      },
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);

    expect(
      await screen.findByText("Não foi possível carregar usuários."),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));

    expect(await screen.findByText("Nenhum outro usuário")).toBeInTheDocument();
    const empty = screen.getByText("Nenhum outro usuário").closest("div")!;
    expect(
      within(empty).getByRole("button", { name: "Convidar usuário" }),
    ).toBeInTheDocument();
  });

  it("the roles Dispatcher and Technician see the page of no permission and nothing is requested", () => {
    const calls = mockApi({});
    renderSession(
      <UsersPage />,
      makeMe({ role: "dispatcher", permissions: { "customers.view": "all" } }),
    );

    expect(
      screen.getByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});

describe("usuários e permissões (SCR-20): convidar", () => {
  it("offers all three roles to the Owner and two to the Administrator", async () => {
    mockApi({ [USERS]: page(MEMBERS) });
    const user = userEvent.setup();
    const { unmount } = renderSession(<UsersPage />, OWNER);
    await user.click(
      await screen.findByRole("button", { name: "Convidar usuário" }),
    );
    const owners = within(await screen.findByRole("dialog"))
      .getAllByRole("option")
      .map((o) => o.textContent);
    expect(owners).toEqual(["Administrador", "Despachante", "Técnico"]);
    unmount();

    mockApi({ [USERS]: page(MEMBERS) });
    renderSession(<UsersPage />, ADMIN);
    await user.click(
      await screen.findByRole("button", { name: "Convidar usuário" }),
    );
    const admins = within(await screen.findByRole("dialog"))
      .getAllByRole("option")
      .map((o) => o.textContent);
    expect(admins).toEqual(["Despachante", "Técnico"]);
  });

  it("validates the e-mail, sends e-mail and role, confirms with a toast and closes", async () => {
    const calls = mockApi({
      [USERS]: page(MEMBERS),
      "POST /api/v1/invitations": json(201, {
        data: invitation(
          "i-1",
          "ana@example.test",
          "technician",
          "pending",
          "queued",
        ),
      }),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);
    await user.click(
      await screen.findByRole("button", { name: "Convidar usuário" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Convidar usuário",
    });

    await user.click(
      within(dialog).getByRole("button", { name: "Enviar convite" }),
    );
    expect(within(dialog).getByLabelText("E-mail")).toHaveAccessibleDescription(
      "Informe o e-mail.",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);

    await user.type(
      within(dialog).getByLabelText("E-mail"),
      "ana@example.test",
    );
    await user.selectOptions(
      within(dialog).getByLabelText("Papel"),
      "technician",
    );
    await user.click(
      within(dialog).getByRole("button", { name: "Enviar convite" }),
    );

    await waitFor(() =>
      expect(screen.getByText("Convite enviado")).toBeInTheDocument(),
    );
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(await calls.find((c) => c.method === "POST")?.json()).toEqual({
      email: "ana@example.test",
      role_key: "technician",
    });
  });

  it("an e-mail that is already an active member shows under the field, and the dialog stays", async () => {
    mockApi({
      [USERS]: page(MEMBERS),
      "POST /api/v1/invitations": problem(409, "user_already_member"),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);
    await user.click(
      await screen.findByRole("button", { name: "Convidar usuário" }),
    );
    const dialog = await screen.findByRole("dialog");

    await user.type(
      within(dialog).getByLabelText("E-mail"),
      "jonas@example.test",
    );
    await user.click(
      within(dialog).getByRole("button", { name: "Enviar convite" }),
    );

    expect(
      await within(dialog).findByText(
        "Este e-mail já pertence a um usuário ativo da empresa.",
      ),
    ).toBeInTheDocument();
    expect(within(dialog).getByLabelText("E-mail")).toHaveAttribute(
      "aria-invalid",
      "true",
    );
    expect(within(dialog).getByLabelText("E-mail")).toHaveValue(
      "jonas@example.test",
    );
  });

  it("a rate limit of the company is a banner with the wait", async () => {
    mockApi({
      [USERS]: page(MEMBERS),
      "POST /api/v1/invitations": problem(
        429,
        "rate_limited",
        {},
        { "retry-after": "120" },
      ),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);
    await user.click(
      await screen.findByRole("button", { name: "Convidar usuário" }),
    );
    const dialog = await screen.findByRole("dialog");

    await user.type(
      within(dialog).getByLabelText("E-mail"),
      "ana@example.test",
    );
    await user.click(
      within(dialog).getByRole("button", { name: "Enviar convite" }),
    );

    expect(
      await within(dialog).findByText("Muitas tentativas"),
    ).toBeInTheDocument();
  });
});

describe("usuários e permissões (SCR-20): aba Convites", () => {
  beforeEach(() => {
    nav.search = new URLSearchParams("tab=invitations");
  });

  it("shows pending, failed, expired and accepted invitations with the state in words, and the actions that apply", async () => {
    mockApi({
      [INVITATIONS]: page([
        invitation("i-1", "ana@example.test", "technician", "pending", "sent"),
        invitation(
          "i-2",
          "bia@example.test",
          "dispatcher",
          "pending",
          "failed",
        ),
        invitation("i-3", "cris@example.test", "technician", "expired", "sent"),
        invitation("i-4", "dani@example.test", "technician", "accepted", null, {
          accepted_at: "2026-12-19T10:00:00Z",
        }),
        invitation(
          "i-5",
          "edu@example.test",
          "technician",
          "pending",
          "sent_mock",
        ),
      ]),
    });
    const { container } = renderSession(<UsersPage />, OWNER);

    const table = await screen.findByRole("table", { name: "Convites" });
    const row = (email: string) =>
      within(table).getByText(email).closest("tr")!;
    expect(
      within(row("ana@example.test")).getByText("Pendente"),
    ).toBeInTheDocument();
    expect(
      within(row("ana@example.test")).getByText(/expira em \d+ dias?/),
    ).toBeInTheDocument();
    expect(
      within(row("bia@example.test")).getByText("Falha no envio"),
    ).toBeInTheDocument();
    expect(
      within(row("cris@example.test")).getByText("Expirado"),
    ).toBeInTheDocument();
    expect(
      within(row("dani@example.test")).getByText("Aceito"),
    ).toBeInTheDocument();
    expect(
      within(row("edu@example.test")).getByText(/modo de demonstração/),
    ).toBeInTheDocument();
    // actions: resend and revoke, except for an accepted one
    expect(
      within(row("bia@example.test")).getByRole("button", { name: "Reenviar" }),
    ).toBeInTheDocument();
    expect(
      within(row("bia@example.test")).getByRole("button", { name: "Revogar" }),
    ).toBeInTheDocument();
    expect(within(row("dani@example.test")).queryByRole("button")).toBeNull();
    await expectNoA11yViolations(container);
  });

  it("resends an invitation and says so", async () => {
    const calls = mockApi({
      [INVITATIONS]: page([
        invitation(
          "i-2",
          "bia@example.test",
          "dispatcher",
          "pending",
          "failed",
        ),
      ]),
      "POST /api/v1/invitations/i-2/resend": json(200, {
        data: invitation(
          "i-2",
          "bia@example.test",
          "dispatcher",
          "pending",
          "queued",
        ),
      }),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);

    await user.click(
      within(await screen.findByRole("table")).getByRole("button", {
        name: "Reenviar",
      }),
    );

    await waitFor(() =>
      expect(screen.getByText("Convite reenviado")).toBeInTheDocument(),
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("revokes only after a confirmation that names the e-mail", async () => {
    const calls = mockApi({
      [INVITATIONS]: page([
        invitation("i-1", "ana@example.test", "technician", "pending", "sent"),
      ]),
      "POST /api/v1/invitations/i-1/revoke": new Response(null, {
        status: 204,
      }),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);

    await user.click(
      within(await screen.findByRole("table")).getByRole("button", {
        name: "Revogar",
      }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: "Revogar convite?",
    });
    expect(dialog).toHaveTextContent("ana@example.test");
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
    await user.click(
      within(dialog).getByRole("button", { name: "Revogar convite" }),
    );

    await waitFor(() =>
      expect(screen.getByText("Convite revogado")).toBeInTheDocument(),
    );
  });

  it("an Administrator cannot act on the invitation of an Administrator", async () => {
    mockApi({
      [INVITATIONS]: page([
        invitation(
          "i-1",
          "novo.admin@example.test",
          "administrator",
          "pending",
          "sent",
        ),
        invitation(
          "i-2",
          "novo.disp@example.test",
          "dispatcher",
          "pending",
          "sent",
        ),
      ]),
    });
    renderSession(<UsersPage />, ADMIN);
    const table = await screen.findByRole("table");

    expect(
      within(
        within(table).getByText("novo.admin@example.test").closest("tr")!,
      ).queryByRole("button"),
    ).toBeNull();
    expect(
      within(
        within(table).getByText("novo.disp@example.test").closest("tr")!,
      ).getByRole("button", { name: "Reenviar" }),
    ).toBeInTheDocument();
  });

  it("shows the empty state, and the filter by state is sent to the API", async () => {
    const calls = mockApi({ [INVITATIONS]: page([]) });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);

    expect(await screen.findByText("Nenhum convite")).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText("Situação"), "expired");
    expect(nav.replace).toHaveBeenCalledWith(
      "/settings/users?tab=invitations&status=expired",
      { scroll: false },
    );
    expect(
      calls.some(
        (c) => new URL(c.url).searchParams.get("sort") === "-created_at",
      ),
    ).toBe(true);
  });
});

describe("usuários e permissões (SCR-20): abas e matriz de papéis", () => {
  it("changing the tab goes to the URL and drops the filters of the other tab", async () => {
    nav.search = new URLSearchParams("search=ana&page=2");
    mockApi({ [USERS]: page(MEMBERS) });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);

    await user.click(await screen.findByRole("tab", { name: "Convites" }));

    expect(nav.replace).toHaveBeenCalledWith(
      "/settings/users?tab=invitations",
      { scroll: false },
    );
    expect(screen.getAllByRole("tab").map((tab) => tab.textContent)).toEqual([
      "Usuários",
      "Convites",
      "Papéis e permissões",
    ]);
  });

  it("the matrix is read only, in words, by module, with the permissions of a later phase marked", async () => {
    nav.search = new URLSearchParams("tab=roles");
    mockApi({
      "GET /api/v1/roles": page([
        {
          key: "owner",
          name: "Owner",
          is_system: true,
          permissions: [
            { code: "users.manage", scope: "all" },
            { code: "work_orders.view", scope: "all" },
          ],
        },
        {
          key: "administrator",
          name: "Administrator",
          is_system: true,
          permissions: [
            { code: "users.manage", scope: "all" },
            { code: "work_orders.view", scope: "all" },
          ],
        },
        {
          key: "dispatcher",
          name: "Dispatcher",
          is_system: true,
          permissions: [{ code: "work_orders.view", scope: "all" }],
        },
        {
          key: "technician",
          name: "Technician",
          is_system: true,
          permissions: [{ code: "work_orders.view", scope: "own" }],
        },
        { key: "customer", name: "Customer", is_system: true, permissions: [] },
      ]),
      "GET /api/v1/permissions": page([
        {
          code: "users.manage",
          module: "users",
          phase: "F4",
          description_key: "permissions.users.manage",
          effective: true,
        },
        {
          code: "work_orders.view",
          module: "work_orders",
          phase: "F4",
          description_key: "permissions.work_orders.view",
          effective: true,
        },
        {
          code: "quotes.manage",
          module: "quotes",
          phase: "F5",
          description_key: "permissions.quotes.manage",
          effective: false,
        },
      ]),
    });
    const { container } = renderSession(<UsersPage />, OWNER);

    const table = await screen.findByRole("table", {
      name: "Permissões de cada papel",
    });
    expect(
      within(table)
        .getAllByRole("columnheader")
        .map((h) => h.textContent),
    ).toEqual([
      "Permissão",
      "Proprietário",
      "Administrador",
      "Despachante",
      "Técnico",
    ]);
    const view = within(table).getByText("Ver ordens").closest("tr")!;
    expect(
      within(view)
        .getAllByRole("cell")
        .map((c) => c.textContent),
    ).toEqual(["Ver ordens", "Sim", "Sim", "Sim", "Só as próprias"]);
    const manage = within(table)
      .getByText("Convidar, mudar papel e desativar usuários")
      .closest("tr")!;
    expect(
      within(manage)
        .getAllByRole("cell")
        .map((c) => c.textContent),
    ).toEqual([
      "Convidar, mudar papel e desativar usuários",
      "Sim",
      "Sim",
      "Não",
      "Não",
    ]);
    expect(within(table).getByText("ainda sem efeito")).toBeInTheDocument();
    expect(within(table).getByText("Ordens de serviço")).toBeInTheDocument();
    // nothing to edit
    expect(within(table).queryByRole("checkbox")).toBeNull();
    expect(within(table).queryByRole("combobox")).toBeNull();
    expect(screen.getByText(/A tabela é só para consulta/)).toBeInTheDocument();
    await expectNoA11yViolations(container);
  });

  it("the matrix shows its own error with a retry", async () => {
    nav.search = new URLSearchParams("tab=roles");
    let attempt = 0;
    mockApi({
      "GET /api/v1/roles": () =>
        ++attempt === 1 ? problem(500, "internal_error") : page([]),
      "GET /api/v1/permissions": page([]),
    });
    const user = userEvent.setup();
    renderSession(<UsersPage />, OWNER);

    await user.click(
      await screen.findByRole("button", { name: "Tentar novamente" }),
    );

    expect(
      await screen.findByText(/A tabela é só para consulta/),
    ).toBeInTheDocument();
  });
});
