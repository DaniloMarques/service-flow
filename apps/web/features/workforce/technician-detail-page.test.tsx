import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { TechnicianDetailPage } from "./technician-detail-page";

const router = vi.hoisted(() => ({ push: vi.fn(), replace: vi.fn() }));
vi.mock("next/navigation", () => ({
  useRouter: () => router,
  usePathname: () => "/technicians/t1",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
  router.push.mockReset();
});

const OWNER = makeMe({
  role: "owner",
  permissions: { "technicians.view": "all", "technicians.manage": "all" },
});
const READER = makeMe({
  role: "dispatcher",
  permissions: { "technicians.view": "all" },
});

const TECH = {
  id: "t1",
  user_id: "u1",
  name: "Jonas Almeida",
  phone: "5511900000201",
  specialties: ["Climatização", "Elétrica"],
  is_active: true,
  active_orders_count: 4,
  archived_at: null,
  created_at: "2026-12-10T12:00:00Z",
  updated_at: "2026-12-10T12:00:00Z",
};
const GET = "GET /api/v1/technicians/t1";
const ORDERS = "GET /api/v1/technicians/t1/work-orders";

/** mockApi with the history of orders of the technician (SCR-19 reads it): empty unless the test says otherwise. */
function mockTechnicianApi(routes: Parameters<typeof mockApi>[0]) {
  return mockApi({
    [ORDERS]: json(200, {
      data: [],
      meta: {
        page: 1,
        per_page: 10,
        total: 0,
        last_page: 1,
        from: null,
        to: null,
      },
      links: { first: "", last: "", prev: null, next: null },
    }),
    ...routes,
  });
}

describe("perfil do técnico (SCR-19)", () => {
  it("shows the data, the specialties and the history of orders, and is accessible", async () => {
    const calls = mockTechnicianApi({ [GET]: json(200, { data: TECH }) });
    const { container } = renderSession(
      <TechnicianDetailPage id="t1" />,
      OWNER,
    );

    expect(
      await screen.findByRole("heading", { level: 1, name: "Jonas Almeida" }),
    ).toBeInTheDocument();
    expect(screen.getByText("Ativo")).toBeInTheDocument();
    const data = screen.getByRole("region", { name: "Dados" });
    expect(within(data).getByText("(11) 90000-0201")).toBeInTheDocument();
    expect(
      within(data).getByText("Climatização, Elétrica"),
    ).toBeInTheDocument();
    // the history comes from the API; without orders the card explains why it is empty
    expect(await screen.findByText("Nenhuma ordem")).toBeInTheDocument();
    expect(
      screen.getByText(/As ordens que este técnico atendeu aparecem aqui/),
    ).toBeInTheDocument();
    expect(
      calls.some((c) => c.url.includes("/technicians/t1/work-orders")),
    ).toBe(true);
    expect(
      screen.getByRole("link", { name: "Voltar para técnicos" }),
    ).toHaveAttribute("href", "/technicians");
    await expectNoA11yViolations(container);
  });

  it("without technicians.manage there is no action (the Technician and the Dispatcher only read)", async () => {
    mockTechnicianApi({ [GET]: json(200, { data: TECH }) });
    renderSession(<TechnicianDetailPage id="t1" />, READER);

    await screen.findByRole("heading", { level: 1, name: "Jonas Almeida" });
    expect(screen.queryByRole("button", { name: "Editar" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Mais ações" })).toBeNull();
  });

  it("another company's technician, or another technician's profile for the Technician, is the not-found state", async () => {
    mockTechnicianApi({ [GET]: problem(404, "not_found") });
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);

    expect(
      await screen.findByText("Técnico não encontrado"),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Tentar novamente" }),
    ).toBeNull();
  });

  it("a failure is an error with Tentar novamente", async () => {
    mockTechnicianApi({ [GET]: problem(500, "internal_error") });
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);

    expect(
      await screen.findByText("Não foi possível carregar o técnico."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Tentar novamente" }),
    ).toBeInTheDocument();
  });

  it("edits the phone and the specialties", async () => {
    const patches: unknown[] = [];
    mockTechnicianApi({
      [GET]: json(200, { data: TECH }),
      "PATCH /api/v1/technicians/t1": async (request) => {
        patches.push(await request.json());
        return json(200, { data: TECH });
      },
    });
    const user = userEvent.setup();
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    await user.click(screen.getByRole("button", { name: "Editar" }));
    const dialog = await screen.findByRole("dialog", {
      name: "Editar técnico",
    });
    expect(within(dialog).queryByLabelText("Usuário")).toBeNull();
    expect(within(dialog).getByLabelText(/Telefone/)).toHaveValue(
      "5511900000201",
    );
    await user.type(
      within(dialog).getByLabelText("Especialidades (opcional)"),
      "Chiller{Enter}",
    );
    await user.click(
      within(dialog).getByRole("button", { name: "Remover Elétrica" }),
    );
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    await waitFor(() => expect(patches).toHaveLength(1));
    expect(patches[0]).toEqual({
      phone: "5511900000201",
      specialties: ["Climatização", "Chiller"],
    });
    expect(await screen.findByText("Técnico salvo")).toBeInTheDocument();
  });

  it("deactivating asks first, warns about the login, and sends one POST", async () => {
    const calls = mockTechnicianApi({
      [GET]: json(200, { data: TECH }),
      "POST /api/v1/technicians/t1/deactivate": json(200, {
        data: { ...TECH, is_active: false },
      }),
    });
    const user = userEvent.setup();
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(
      await screen.findByRole("menuitem", { name: "Desativar" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: "Desativar Jonas Almeida?",
    });
    expect(dialog).toHaveTextContent("perde o login");
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
    await user.click(
      within(dialog).getByRole("button", { name: "Desativar técnico" }),
    );

    expect(await screen.findByText("Técnico desativado")).toBeInTheDocument();
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("a technician with active orders cannot be deactivated: the 409 lists the orders to reassign (BR-TEC-03)", async () => {
    mockTechnicianApi({
      [GET]: json(200, { data: TECH }),
      "POST /api/v1/technicians/t1/deactivate": problem(
        409,
        "technician_has_active_orders",
        {
          blocking_orders: [
            { id: "o1", number: "OS-2026-000123", status: "scheduled" },
          ],
          blocking_orders_total: 1,
        },
      ),
    });
    const user = userEvent.setup();
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(
      await screen.findByRole("menuitem", { name: "Desativar" }),
    );
    const dialog = await screen.findByRole("alertdialog");
    await user.click(
      within(dialog).getByRole("button", { name: "Desativar técnico" }),
    );

    expect(
      await within(dialog).findByRole("link", { name: "OS-2026-000123" }),
    ).toHaveAttribute("href", "/work-orders/o1");
    expect(within(dialog).getByText(/Agendada/)).toBeInTheDocument();
  });

  it("an inactive technician shows the notice and can be reactivated", async () => {
    const calls = mockTechnicianApi({
      [GET]: json(200, { data: { ...TECH, is_active: false } }),
      "POST /api/v1/technicians/t1/reactivate": json(200, { data: TECH }),
    });
    const user = userEvent.setup();
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    expect(screen.getAllByText("Inativo").length).toBeGreaterThan(0);
    expect(screen.getByText(/não recebe novas ordens/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(await screen.findByRole("menuitem", { name: "Reativar" }));
    const dialog = await screen.findByRole("alertdialog");
    await user.click(
      within(dialog).getByRole("button", { name: "Reativar técnico" }),
    );

    expect(await screen.findByText("Técnico reativado")).toBeInTheDocument();
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("a profile whose user is not a technician any more says so and why, and stays inactive", async () => {
    mockTechnicianApi({
      [GET]: json(200, { data: { ...TECH, is_active: false } }),
      "POST /api/v1/technicians/t1/reactivate": problem(
        409,
        "technician_role_mismatch",
      ),
    });
    const user = userEvent.setup();
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(await screen.findByRole("menuitem", { name: "Reativar" }));
    const dialog = await screen.findByRole("alertdialog");
    await user.click(
      within(dialog).getByRole("button", { name: "Reativar técnico" }),
    );

    expect(
      await within(dialog).findByText("Este usuário não é mais técnico"),
    ).toBeInTheDocument();
    expect(
      within(dialog).getByText(/Volte o papel para Técnico/),
    ).toBeInTheDocument();
    expect(screen.queryByText("Técnico reativado")).toBeNull();
  });

  it("archiving asks first, says it cannot be undone, and goes back to the list", async () => {
    mockTechnicianApi({
      [GET]: json(200, { data: TECH }),
      "POST /api/v1/technicians/t1/archive": new Response(null, {
        status: 204,
      }),
    });
    const user = userEvent.setup();
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(await screen.findByRole("menuitem", { name: "Arquivar" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: "Arquivar Jonas Almeida?",
    });
    expect(dialog).toHaveTextContent(
      "Isso não pode ser desfeito nesta versão.",
    );
    await user.click(
      within(dialog).getByRole("button", { name: "Arquivar técnico" }),
    );

    await waitFor(() =>
      expect(router.push).toHaveBeenCalledWith("/technicians"),
    );
    expect(await screen.findByText("Técnico arquivado")).toBeInTheDocument();
  });

  it("an archived technician is read only, with the notice", async () => {
    mockTechnicianApi({
      [GET]: json(200, {
        data: {
          ...TECH,
          is_active: false,
          archived_at: "2026-12-12T12:00:00Z",
        },
      }),
    });
    renderSession(<TechnicianDetailPage id="t1" />, OWNER);
    await screen.findByRole("heading", { level: 1 });

    expect(screen.getAllByText("Arquivado").length).toBeGreaterThan(0);
    expect(
      screen.getByText(/Técnico arquivado: os dados continuam visíveis/),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Editar" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Mais ações" })).toBeNull();
  });

  it("without technicians.view it is the no-permission screen", () => {
    const calls = mockTechnicianApi({});
    renderSession(
      <TechnicianDetailPage id="t1" />,
      makeMe({ role: "customer", permissions: {} }),
    );

    expect(screen.getByText("Sem permissão")).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});
