import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CustomerDetailPage } from "./customer-detail-page";

const nav = vi.hoisted(() => ({ push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
  usePathname: () => "/customers/c1",
  useSearchParams: () => new URLSearchParams(),
}));

beforeEach(() => {
  nav.push.mockReset();
});
afterEach(() => {
  vi.unstubAllGlobals();
});

const ALL: Record<string, "all"> = {
  "customers.view": "all",
  "customers.create": "all",
  "customers.update": "all",
  "customers.delete": "all",
  "customers.assets": "all",
  "customers.view_sensitive": "all",
  "work_orders.create": "all",
};
const OWNER = makeMe({ role: "owner", permissions: ALL });
const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: {
    "customers.view": "all",
    "customers.update": "all",
    "customers.assets": "all",
    "work_orders.create": "all",
  },
});

function detail(extra: Record<string, unknown> = {}) {
  return {
    id: "c1",
    type: "company",
    name: "Condomínio Residencial Aurora",
    trade_name: "Aurora",
    email: "sindico@exemplo.com",
    phone: "5511900000125",
    primary_city: "São Paulo",
    primary_state: "SP",
    active_orders_count: 0,
    archived_at: null,
    document_masked: "**.***.678/0001-**",
    has_document: true,
    internal_notes: "Avisar a portaria com um dia de antecedência.",
    contacts: [
      {
        id: "k1",
        customer_id: "c1",
        name: "Helena Nogueira",
        role_title: "Síndica",
        email: "helena@exemplo.com",
        phone: "5511900000125",
        is_primary: true,
        created_at: "2026-12-10T12:00:00Z",
        updated_at: "2026-12-10T12:00:00Z",
      },
      {
        id: "k2",
        customer_id: "c1",
        name: "Sérgio Prates",
        role_title: "Zelador",
        email: null,
        phone: "5511900000126",
        is_primary: false,
        created_at: "2026-12-10T12:00:00Z",
        updated_at: "2026-12-10T12:00:00Z",
      },
    ],
    addresses: [
      {
        id: "a1",
        customer_id: "c1",
        label: "Portaria",
        street: "Rua das Flores",
        number: "10",
        complement: null,
        district: null,
        city: "Cidade Exemplo",
        state: "SP",
        postal_code: "00000000",
        country: "BR",
        access_notes: "A portaria libera a entrada mediante documento.",
        is_primary: true,
        created_at: "2026-12-10T12:00:00Z",
        updated_at: "2026-12-10T12:00:00Z",
      },
    ],
    assets: [
      {
        id: "e1",
        customer_id: "c1",
        asset_type: "Split 12.000 BTU",
        brand: "Marca fictícia",
        model: "SX-12",
        serial_number: "EX-00123",
        notes: null,
        installed_on: "2025-03-14",
        installation_address_id: "a1",
        created_at: "2026-12-10T12:00:00Z",
        updated_at: "2026-12-10T12:00:00Z",
      },
    ],
    created_at: "2026-12-10T12:00:00Z",
    updated_at: "2026-12-18T14:30:00Z",
    ...extra,
  };
}

const GET = "GET /api/v1/customers/c1";
const ORDERS = "GET /api/v1/customers/c1/work-orders";

/** mockApi with the history of orders of the customer (SCR-15 reads it): empty unless the test says otherwise. */
function mockCustomerApi(routes: Parameters<typeof mockApi>[0]) {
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

describe("detalhe do cliente (SCR-15)", () => {
  it("shows the data, the masked document, contacts, addresses, equipment and the history of orders, and is accessible", async () => {
    mockCustomerApi({ [GET]: json(200, { data: detail() }) });
    const { container } = renderSession(<CustomerDetailPage id="c1" />, OWNER);

    expect(
      await screen.findByRole("heading", {
        level: 1,
        name: "Condomínio Residencial Aurora",
      }),
    ).toBeInTheDocument();
    expect(screen.getByText("PJ")).toBeInTheDocument();
    expect(screen.getByTestId("document-value")).toHaveTextContent(
      "**.***.678/0001-**",
    );
    expect(screen.getByText("sindico@exemplo.com")).toBeInTheDocument();
    expect(
      screen.getByText("Avisar a portaria com um dia de antecedência."),
    ).toBeInTheDocument();

    const contacts = screen
      .getByRole("heading", { name: "Contatos" })
      .closest("div")!.parentElement!;
    expect(
      within(contacts).getByText("Síndica · Principal"),
    ).toBeInTheDocument();
    expect(within(contacts).getByText("(11) 90000-0126")).toBeInTheDocument();
    expect(
      screen.getByText(/Rua das Flores, 10, Cidade Exemplo - SP, 00000-000/),
    ).toBeInTheDocument();
    expect(screen.getByText(/Acesso: A portaria libera/)).toBeInTheDocument();
    expect(screen.getByText("Split 12.000 BTU")).toBeInTheDocument();
    expect(
      screen.getByText("Marca fictícia · modelo SX-12 · série EX-00123"),
    ).toBeInTheDocument();
    expect(screen.getByText("Instalado em 14/03/2025")).toBeInTheDocument();
    // the history of orders is its own card: without orders it says so, in words, and asks for nothing
    expect(
      await screen.findByRole("heading", { name: "Nenhuma ordem" }),
    ).toBeInTheDocument();
    expect(
      screen.getByText("As ordens deste cliente aparecem aqui."),
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Editar" })).toHaveAttribute(
      "href",
      "/customers/c1/edit",
    );
    expect(screen.getByRole("link", { name: "Nova ordem" })).toHaveAttribute(
      "href",
      "/work-orders/new?customer_id=c1",
    );
    await expectNoA11yViolations(container);
  });

  it("reveals the document only for customers.view_sensitive, announces it, and hides it again", async () => {
    const calls = mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/document/reveal": json(200, {
        data: {
          document: "12345678000195",
          document_formatted: "12.345.678/0001-95",
        },
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(screen.getByRole("button", { name: "Revelar CNPJ" }));

    await waitFor(() =>
      expect(screen.getByTestId("document-value")).toHaveTextContent(
        "12.345.678/0001-95",
      ),
    );
    expect(
      screen
        .getAllByRole("status")
        .some((node) => node.textContent === "CNPJ revelado na tela"),
    ).toBe(true);
    expect(
      calls.filter((c) => c.url.includes("/document/reveal")),
    ).toHaveLength(1);

    await user.click(screen.getByRole("button", { name: "Ocultar CNPJ" }));
    expect(screen.getByTestId("document-value")).toHaveTextContent(
      "**.***.678/0001-**",
    );
    expect(
      screen
        .getAllByRole("status")
        .some((node) => node.textContent === "CNPJ oculto"),
    ).toBe(true);
  });

  it("the Dispatcher has no 'Revelar' and no 'Arquivar cliente' (BR-PER-12, BR-PER-09)", async () => {
    mockCustomerApi({ [GET]: json(200, { data: detail() }) });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, DISPATCHER);
    await screen.findByTestId("document-value");

    expect(screen.queryByRole("button", { name: /Revelar/ })).toBeNull();
    expect(screen.queryByRole("button", { name: "Mais ações" })).toBeNull();
    expect(screen.getByRole("link", { name: "Editar" })).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Adicionar contato" }),
    ).toBeInTheDocument();
    void user;
  });

  it("a failed reveal says so and keeps the mask", async () => {
    mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/document/reveal": problem(403, "forbidden"),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(screen.getByRole("button", { name: "Revelar CNPJ" }));

    expect(
      await screen.findByText(
        "Não foi possível revelar o documento. Tente de novo.",
      ),
    ).toBeInTheDocument();
    expect(screen.getByTestId("document-value")).toHaveTextContent(
      "**.***.678/0001-**",
    );
  });

  it("a customer without document says 'Não informado' and offers nothing to reveal", async () => {
    mockCustomerApi({
      [GET]: json(200, {
        data: detail({ has_document: false, document_masked: null }),
      }),
    });
    renderSession(<CustomerDetailPage id="c1" />, OWNER);

    expect(await screen.findByText("Não informado")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Revelar/ })).toBeNull();
  });

  it("adds a contact: the dialog asks for e-mail or phone and the API receives the contact", async () => {
    const calls = mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/contacts": json(201, {
        data: detail().contacts[0],
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(screen.getByRole("button", { name: "Adicionar contato" }));
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar contato",
    });
    await user.type(within(dialog).getByLabelText("Nome"), "Beto Lima");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    expect(
      await within(dialog).findAllByText("Informe e-mail ou telefone."),
    ).not.toHaveLength(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);

    await user.type(
      within(dialog).getByLabelText(/Telefone/),
      "(11) 95555-4444",
    );
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    await waitFor(() =>
      expect(screen.getByText("Contato salvo")).toBeInTheDocument(),
    );
    const post = calls.find((c) => c.method === "POST")!;
    expect(await post.json()).toEqual({
      name: "Beto Lima",
      role_title: null,
      email: null,
      phone: "(11) 95555-4444",
    });
  });

  it("deleting the primary contact asks who becomes the primary one, and sends it", async () => {
    const calls = mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "DELETE /api/v1/customers/c1/contacts/k1": new Response(null, {
        status: 204,
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(
      screen.getByRole("button", { name: "Excluir Helena Nogueira" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: 'Excluir o contato "Helena Nogueira"?',
    });
    expect(dialog).toHaveTextContent("É o contato principal");
    expect(
      within(dialog).getByRole("combobox", { name: "Novo contato principal" }),
    ).toHaveValue("k2");
    await user.click(
      within(dialog).getByRole("button", { name: "Excluir contato" }),
    );

    await waitFor(() =>
      expect(screen.getByText("Contato excluído")).toBeInTheDocument(),
    );
    const call = calls.find((c) => c.method === "DELETE")!;
    expect(new URL(call.url).searchParams.get("new_primary_contact_id")).toBe(
      "k2",
    );
  });

  it("deleting a contact that is not the primary one needs no replacement", async () => {
    const calls = mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "DELETE /api/v1/customers/c1/contacts/k2": new Response(null, {
        status: 204,
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(
      screen.getByRole("button", { name: "Excluir Sérgio Prates" }),
    );
    const dialog = await screen.findByRole("alertdialog");
    expect(within(dialog).queryByRole("combobox")).toBeNull();
    await user.click(
      within(dialog).getByRole("button", { name: "Excluir contato" }),
    );

    await waitFor(() =>
      expect(screen.getByText("Contato excluído")).toBeInTheDocument(),
    );
    expect(new URL(calls.find((c) => c.method === "DELETE")!.url).search).toBe(
      "",
    );
  });

  it("adds an address (CEP with eight numbers, UF chosen) and archives another with a confirmation", async () => {
    const calls = mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/addresses": json(201, {
        data: detail().addresses[0],
      }),
      "POST /api/v1/customers/c1/addresses/a1/archive": new Response(null, {
        status: 204,
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(
      screen.getByRole("button", { name: "Adicionar endereço" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar endereço",
    });
    await user.type(within(dialog).getByLabelText("Rótulo"), "Filial");
    await user.type(within(dialog).getByLabelText("CEP"), "1310");
    await user.type(
      within(dialog).getByLabelText("Logradouro"),
      "Av. Paulista",
    );
    await user.type(within(dialog).getByLabelText("Cidade"), "São Paulo");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));
    expect(
      await within(dialog).findAllByText("Informe o CEP com 8 números."),
    ).not.toHaveLength(0);
    expect(within(dialog).getAllByText("Escolha a UF.").length).toBeGreaterThan(
      0,
    );

    await user.clear(within(dialog).getByLabelText("CEP"));
    await user.type(within(dialog).getByLabelText("CEP"), "01310-100");
    await user.selectOptions(within(dialog).getByLabelText("UF"), "SP");
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));
    await waitFor(() =>
      expect(screen.getByText("Endereço salvo")).toBeInTheDocument(),
    );
    expect(await calls.find((c) => c.method === "POST")!.json()).toMatchObject({
      label: "Filial",
      postal_code: "01310-100",
      state: "SP",
      country: "BR",
      is_primary: false,
    });

    await user.click(screen.getByRole("button", { name: "Arquivar Portaria" }));
    const confirm = await screen.findByRole("alertdialog", {
      name: 'Arquivar o endereço "Portaria"?',
    });
    await user.click(
      within(confirm).getByRole("button", { name: "Arquivar endereço" }),
    );
    await waitFor(() =>
      expect(screen.getByText("Endereço arquivado")).toBeInTheDocument(),
    );
  });

  it("with no address the card says it is needed to open orders", async () => {
    mockCustomerApi({ [GET]: json(200, { data: detail({ addresses: [] }) }) });
    renderSession(<CustomerDetailPage id="c1" />, OWNER);

    expect(
      await screen.findByText(
        /Nenhum endereço cadastrado\. Necessário para abrir ordens\./,
      ),
    ).toBeInTheDocument();
  });

  it("adds equipment; a repeated serial number shows under the field (409)", async () => {
    mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/assets": problem(
        409,
        "asset_serial_duplicate",
      ),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(
      screen.getByRole("button", { name: "Adicionar equipamento" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar equipamento",
    });
    await user.type(within(dialog).getByLabelText("Tipo"), "Split 18000 BTU");
    await user.type(
      within(dialog).getByLabelText(/Número de série/),
      "EX-00123",
    );
    await user.click(within(dialog).getByRole("button", { name: "Salvar" }));

    expect(
      await within(dialog).findAllByText(
        "Já existe um equipamento deste cliente com este número de série.",
      ),
    ).not.toHaveLength(0);
    expect(dialog).toBeInTheDocument();
    // the installation address is chosen among the addresses of this customer
    const options = within(
      within(dialog).getByLabelText(/Endereço de instalação/),
    )
      .getAllByRole("option")
      .map((o) => o.textContent);
    expect(options).toEqual(["Nenhum", "Portaria"]);
  });

  it("archiving asks first, says it cannot be undone, goes to the list and shows the toast", async () => {
    const calls = mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/archive": new Response(null, { status: 204 }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(
      await screen.findByRole("menuitem", { name: "Arquivar cliente" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: "Arquivar cliente?",
    });
    expect(dialog).toHaveTextContent(
      "Isso não pode ser desfeito nesta versão.",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
    await user.click(
      within(dialog).getByRole("button", { name: "Arquivar cliente" }),
    );

    await waitFor(() => expect(nav.push).toHaveBeenCalledWith("/customers"));
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("a customer with orders in progress: the 409 lists the orders with their status and links, and the dialog stays", async () => {
    mockCustomerApi({
      [GET]: json(200, { data: detail() }),
      "POST /api/v1/customers/c1/archive": problem(
        409,
        "customer_has_open_orders",
        {
          blocking_orders: [
            { id: "o1", number: "OS-2026-000108", status: "scheduled" },
            { id: "o2", number: "OS-2026-000072", status: "completed" },
          ],
          blocking_orders_total: 3,
        },
      ),
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    await screen.findByTestId("document-value");

    await user.click(screen.getByRole("button", { name: "Mais ações" }));
    await user.click(
      await screen.findByRole("menuitem", { name: "Arquivar cliente" }),
    );
    const dialog = await screen.findByRole("alertdialog");
    await user.click(
      within(dialog).getByRole("button", { name: "Arquivar cliente" }),
    );

    expect(
      await within(dialog).findByText("Não é possível arquivar o cliente"),
    ).toBeInTheDocument();
    expect(
      within(dialog).getByRole("link", { name: "OS-2026-000108" }),
    ).toHaveAttribute("href", "/work-orders/o1");
    expect(within(dialog).getByText(/Agendada/)).toBeInTheDocument();
    expect(within(dialog).getByText(/Concluída/)).toBeInTheDocument();
    expect(within(dialog).getByText("e mais 1 ordem")).toBeInTheDocument();
    expect(nav.push).not.toHaveBeenCalled();
  });

  it("an archived customer is readable and offers no change", async () => {
    mockCustomerApi({
      [GET]: json(200, {
        data: detail({ archived_at: "2026-12-19T10:00:00Z" }),
      }),
    });
    renderSession(<CustomerDetailPage id="c1" />, OWNER);

    expect(
      await screen.findByText(/Cliente arquivado: os dados continuam visíveis/),
    ).toBeInTheDocument();
    expect(screen.getByText("Arquivado")).toBeInTheDocument();
    for (const name of [
      "Editar",
      "Adicionar contato",
      "Adicionar endereço",
      "Adicionar equipamento",
      "Mais ações",
      "Nova ordem",
    ]) {
      expect(screen.queryByRole("button", { name }), name).toBeNull();
      expect(screen.queryByRole("link", { name }), name).toBeNull();
    }
    expect(
      screen.queryByRole("button", { name: "Excluir Helena Nogueira" }),
    ).toBeNull();
  });

  it("404 shows that the customer is not available; an error shows a retry", async () => {
    mockCustomerApi({ [GET]: problem(404, "not_found") });
    const { unmount } = renderSession(<CustomerDetailPage id="c1" />, OWNER);
    expect(
      await screen.findByText("Cliente não encontrado"),
    ).toBeInTheDocument();
    unmount();

    let attempt = 0;
    mockCustomerApi({
      [GET]: () => {
        attempt += 1;
        return attempt === 1
          ? problem(500, "internal_error")
          : json(200, { data: detail() });
      },
    });
    const user = userEvent.setup();
    renderSession(<CustomerDetailPage id="c1" />, OWNER);
    expect(
      await screen.findByText("Não foi possível carregar o cliente."),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(await screen.findByTestId("document-value")).toBeInTheDocument();
  });

  it("the Technician sees the page of no permission and nothing is requested", () => {
    const calls = mockCustomerApi({});
    renderSession(
      <CustomerDetailPage id="c1" />,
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

  it("text typed by users is shown as text (US-SEC-12)", async () => {
    mockCustomerApi({
      [GET]: json(200, {
        data: detail({ internal_notes: "<script>alert(1)</script>" }),
      }),
    });
    renderSession(<CustomerDetailPage id="c1" />, OWNER);

    expect(
      await screen.findByText("<script>alert(1)</script>"),
    ).toBeInTheDocument();
    expect(document.querySelector("script")).toBeNull();
  });
});
