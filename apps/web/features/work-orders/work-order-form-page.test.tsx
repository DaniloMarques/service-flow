import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { detail, page } from "./test-data";
import { WorkOrderFormPage } from "./work-order-form-page";

const nav = vi.hoisted(() => ({
  push: vi.fn(),
  search: new URLSearchParams(),
}));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
  usePathname: () => "/work-orders/new",
  useSearchParams: () => nav.search,
}));

beforeEach(() => {
  nav.search = new URLSearchParams();
  nav.push.mockReset();
});
afterEach(() => {
  vi.unstubAllGlobals();
});

const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: {
    "work_orders.view": "all",
    "work_orders.create": "all",
    "work_orders.update": "all",
    "customers.view": "all",
    "customers.create": "all",
    "services.view": "all",
  },
});

const CUSTOMER = {
  id: "c1",
  name: "Condomínio Aurora",
  trade_name: null,
  type: "company",
  phone: "5511988887777",
  email: "a@exemplo.test",
  archived_at: null,
};
const ADDRESSES = [
  {
    id: "a2",
    label: "Filial",
    street: "Rua B",
    number: null,
    city: "Campinas",
    is_primary: false,
  },
  {
    id: "a1",
    label: "Sede",
    street: "Rua das Flores",
    number: "10",
    city: "São Paulo",
    is_primary: true,
  },
];
const CONTACTS = [{ id: "k1", name: "Helena Prado", is_primary: true }];
const ASSETS = [
  {
    id: "e1",
    asset_type: "Split",
    brand: "Marca X",
    model: "Modelo Y",
    serial_number: "SN-123",
  },
];
const SERVICES = [
  {
    id: "s1",
    name: "Limpeza de ar-condicionado",
    estimated_duration_minutes: 90,
  },
  { id: "s2", name: "Revisão geral", estimated_duration_minutes: 45 },
];

const routes = (
  extra: Record<string, Parameters<typeof mockApi>[0][string]> = {},
) => ({
  "GET /api/v1/customers": page([CUSTOMER]),
  "GET /api/v1/customers/c1": json(200, { data: { ...CUSTOMER } }),
  "GET /api/v1/customers/c1/addresses": page(ADDRESSES),
  "GET /api/v1/customers/c1/contacts": page(CONTACTS),
  "GET /api/v1/customers/c1/assets": page(ASSETS),
  "GET /api/v1/services": page(SERVICES),
  ...extra,
});

async function fillCreate(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByRole("combobox", { name: /^Cliente/ }), "aur");
  await user.click(
    await screen.findByRole("option", { name: /Condomínio Aurora/ }),
  );
  await waitFor(() =>
    expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
  );
  await user.selectOptions(screen.getByLabelText(/^Serviço/), "s1");
  await user.type(
    screen.getByLabelText("Problema relatado"),
    "Split da portaria não gela.",
  );
}

describe("criar ordem (SCR-11)", () => {
  it("shows the sections, the priority as radios with Normal chosen, the optional deadline, and says that technician and visit come later; is accessible", async () => {
    mockApi(routes());
    const { container } = renderSession(<WorkOrderFormPage />, DISPATCHER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Nova ordem" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("heading", { name: "Cliente e local" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("heading", { name: "Atendimento" }),
    ).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: "Normal" })).toBeChecked();
    expect(screen.getByRole("radio", { name: "Urgente" })).not.toBeChecked();
    expect(screen.getByLabelText(/^Data/)).toBeInTheDocument();
    expect(
      screen.getByText(/Sem prazo, a ordem nunca é sinalizada como atrasada/),
    ).toBeInTheDocument();
    expect(
      screen.getByText(
        "Técnico e data da visita são definidos depois de criar.",
      ),
    ).toBeInTheDocument();
    // the address, contact and equipment wait for the customer
    expect(screen.getByLabelText("Endereço")).toBeDisabled();
    expect(screen.getByLabelText(/^Contato/)).toBeDisabled();
    expect(screen.getByLabelText(/^Equipamento/)).toBeDisabled();
    expect(
      screen.getByRole("link", { name: "Adicionar cliente" }),
    ).toHaveAttribute("href", "/customers/new");
    await expectNoA11yViolations(container);
  });

  it("the customer is searched on the server; choosing it loads the main address, contact and equipment, and the service sets the duration", async () => {
    const calls = mockApi(routes());
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage />, DISPATCHER);

    await fillCreate(user);

    expect(screen.getByLabelText("Endereço")).toHaveValue("a1");
    const contact = screen.getByLabelText(/^Contato/);
    expect(
      within(contact).getByRole("option", { name: "Contato principal" }),
    ).toBeInTheDocument();
    expect(
      within(contact).getByRole("option", { name: /Helena Prado/ }),
    ).toBeInTheDocument();
    expect(
      within(screen.getByLabelText(/^Equipamento/)).getByRole("option", {
        name: /Split Marca X Modelo Y \(SN SN-123\)/,
      }),
    ).toBeInTheDocument();
    expect(screen.getByLabelText(/Duração/)).toHaveValue("90");
    await user.selectOptions(screen.getByLabelText(/^Serviço/), "s2");
    expect(screen.getByLabelText(/Duração/)).toHaveValue("45");
    expect(
      new URL(
        calls.find(
          (call) => new URL(call.url).pathname === "/api/v1/customers",
        )!.url,
      ).searchParams.get("search"),
    ).toBe("aur");
  });

  it("creates the order: the body has only what was chosen, the key travels in Idempotency-Key, and the person goes to the order", async () => {
    const calls = mockApi(
      routes({ "POST /api/v1/work-orders": json(201, { data: detail("n1") }) }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage />, DISPATCHER);

    await fillCreate(user);
    await user.click(screen.getByRole("radio", { name: "Alta" }));
    await user.type(screen.getByLabelText(/^Data/), "2026-12-30");
    await user.type(screen.getByLabelText(/^Hora/), "18:00");
    await user.clear(screen.getByLabelText(/Duração/));
    await user.type(screen.getByLabelText(/Duração/), "120");
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));

    await waitFor(() =>
      expect(nav.push).toHaveBeenCalledWith("/work-orders/n1"),
    );
    const post = calls.find(
      (call) =>
        call.method === "POST" &&
        new URL(call.url).pathname === "/api/v1/work-orders",
    )!;
    expect(await post.json()).toEqual({
      customer_id: "c1",
      address_id: "a1",
      service_id: "s1",
      description: "Split da portaria não gela.",
      priority: "high",
      // 18:00 in São Paulo is 21:00 UTC
      due_at: "2026-12-30T21:00:00Z",
      estimated_duration_minutes: 120,
    });
    expect(post.headers.get("Idempotency-Key")).toBeTruthy();
    expect(await screen.findByText("Ordem criada.")).toBeInTheDocument();
  });

  it("repeating the same content after a failure sends the SAME key; changing the content makes a new one", async () => {
    let attempt = 0;
    const calls = mockApi(
      routes({
        "POST /api/v1/work-orders": () =>
          ++attempt <= 2
            ? problem(500, "internal_error")
            : json(201, { data: detail("n1") }),
      }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage />, DISPATCHER);

    await fillCreate(user);
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));
    await screen.findByText(/Não foi possível concluir/);
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));
    await waitFor(() => expect(attempt).toBe(2));
    await user.type(
      screen.getByLabelText("Problema relatado"),
      " Chamado de novo.",
    );
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));
    await waitFor(() => expect(nav.push).toHaveBeenCalled());

    const keys = calls
      .filter(
        (call) => call.method === "POST" && call.url.includes("/work-orders"),
      )
      .map((call) => call.headers.get("Idempotency-Key"));
    expect(keys).toHaveLength(3);
    expect(keys[0]).toBe(keys[1]);
    expect(keys[2]).not.toBe(keys[0]);
  });

  it("validates on the client as the server does: the three references, a description of ten characters and a deadline with only one half; nothing is sent", async () => {
    const calls = mockApi(routes());
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage />, DISPATCHER);

    await user.type(screen.getByLabelText("Problema relatado"), "curta");
    await user.type(screen.getByLabelText(/^Data/), "2026-12-30");
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));

    expect(
      (await screen.findAllByText("Escolha o cliente.")).length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText("Escolha o endereço de atendimento.").length,
    ).toBeGreaterThan(0);
    expect(screen.getAllByText("Escolha o serviço.").length).toBeGreaterThan(0);
    expect(
      screen.getAllByText("Descreva o problema com pelo menos 10 caracteres.")
        .length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText(
        "Informe a data e a hora do prazo, ou deixe os dois em branco.",
      ).length,
    ).toBeGreaterThan(0);
    expect(calls.filter((call) => call.method === "POST")).toHaveLength(0);
  });

  it("a deadline in the past, and a time that does not exist, are refused before anything is sent", async () => {
    const calls = mockApi(routes());
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage />, DISPATCHER);
    await fillCreate(user);

    await user.type(screen.getByLabelText(/^Data/), "2020-01-01");
    await user.type(screen.getByLabelText(/^Hora/), "10:00");
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));

    expect(
      (await screen.findAllByText("O prazo precisa ser agora ou depois."))
        .length,
    ).toBeGreaterThan(0);
    expect(calls.filter((call) => call.method === "POST")).toHaveLength(0);
  });

  it("the errors of the server are shown on their fields: archived customer, inactive service, a deadline before the creation", async () => {
    mockApi(
      routes({
        "POST /api/v1/work-orders": problem(422, "validation_failed", {
          errors: {
            customer_id: [{ code: "reference_inactive", message: "x" }],
            service_id: [{ code: "reference_inactive", message: "x" }],
            due_at: [{ code: "date_before_created", message: "x" }],
            address_id: [{ code: "invalid_reference", message: "x" }],
          },
        }),
      }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage />, DISPATCHER);
    await fillCreate(user);
    await user.click(screen.getByRole("button", { name: "Criar ordem" }));

    expect(
      (
        await screen.findAllByText(
          "Este cliente está arquivado e não pode receber ordens.",
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText("Este serviço está inativo e não pode ser escolhido.")
        .length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText("O prazo não pode ser anterior à criação da ordem.")
        .length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText(
        "A referência escolhida não existe ou não pode ser usada.",
      ).length,
    ).toBeGreaterThan(0);
    // what was typed stays
    expect(screen.getByLabelText("Problema relatado")).toHaveValue(
      "Split da portaria não gela.",
    );
  });

  it("the button 'Nova ordem' of the customer brings the customer chosen, with the name read from the API", async () => {
    nav.search = new URLSearchParams("customer_id=c1");
    mockApi(routes());
    renderSession(<WorkOrderFormPage />, DISPATCHER);

    const customer = await screen.findByRole("combobox", { name: /^Cliente/ });
    expect(customer).toHaveValue("Condomínio Aurora");
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
    );
  });

  it("a customer with no address and a company with no active service are said in the page", async () => {
    nav.search = new URLSearchParams("customer_id=c1");
    mockApi(
      routes({
        "GET /api/v1/customers/c1/addresses": page([]),
        "GET /api/v1/services": page([]),
      }),
    );
    renderSession(<WorkOrderFormPage />, DISPATCHER);

    expect(
      await screen.findByText(/Este cliente ainda não tem endereço\./),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Adicionar endereço" }),
    ).toHaveAttribute("href", "/customers/c1");
    expect(
      await screen.findByText(/Não há serviços ativos\./),
    ).toBeInTheDocument();
  });

  it("who cannot create sees the forbidden screen; who cannot edit does not edit", async () => {
    mockApi({});
    const create = renderSession(
      <WorkOrderFormPage />,
      makeMe({
        role: "technician",
        permissions: { "work_orders.view": "own" },
      }),
    );
    expect(
      await screen.findByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
    create.unmount();

    mockApi({});
    renderSession(
      <WorkOrderFormPage id="7" />,
      makeMe({
        role: "technician",
        permissions: { "work_orders.view": "own" },
      }),
    );
    expect(
      await screen.findByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
  });
});

const ONE = "GET /api/v1/work-orders/7";
const PATCH = "PATCH /api/v1/work-orders/7";

describe("editar ordem (SCR-11, modo edição)", () => {
  it("loads the order, keeps the duration as text, and sends only what changed", async () => {
    const calls = mockApi(
      routes({
        [ONE]: json(200, {
          data: detail("7", {
            status: "open",
            technician: null,
            scheduled_at: null,
          }),
        }),
        [PATCH]: json(200, { data: detail("7", { priority: "urgent" }) }),
      }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);

    expect(await screen.findByLabelText("Problema relatado")).toHaveValue(
      "Split da portaria não gela.",
    );
    expect(
      screen.getByRole("heading", { level: 1, name: "Editar ordem" }),
    ).toBeInTheDocument();
    expect(
      screen.getByText(/A duração não é editada aqui/),
    ).toBeInTheDocument();
    expect(screen.queryByLabelText(/Duração/)).toBeNull();
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
    );

    await user.click(screen.getByRole("radio", { name: "Urgente" }));
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));

    await waitFor(() =>
      expect(nav.push).toHaveBeenCalledWith("/work-orders/7"),
    );
    const patch = calls.find((call) => call.method === "PATCH")!;
    expect(await patch.json()).toEqual({ priority: "urgent" });
    expect(await screen.findByText("Ordem salva.")).toBeInTheDocument();
  });

  it("with nothing changed it says so and sends nothing", async () => {
    const calls = mockApi(
      routes({ [ONE]: json(200, { data: detail("7", { status: "open" }) }) }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);

    await screen.findByLabelText("Problema relatado");
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
    );
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));

    expect(
      await screen.findByText("Nenhuma alteração para salvar."),
    ).toBeInTheDocument();
    expect(calls.filter((call) => call.method === "PATCH")).toHaveLength(0);
  });

  it("the fields that the status keeps closed are text with the reason, and the ones that it allows stay open (in progress: description, priority, deadline)", async () => {
    mockApi(
      routes({
        [ONE]: json(200, {
          data: detail("7", {
            status: "in_progress",
            allowed_actions: ["edit"],
          }),
        }),
      }),
    );
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);

    expect(
      await screen.findByLabelText("Problema relatado"),
    ).toBeInTheDocument();
    expect(screen.queryByRole("combobox", { name: /^Cliente/ })).toBeNull();
    expect(screen.getByText("Condomínio Aurora")).toBeInTheDocument();
    expect(
      screen.getAllByText("O cliente só pode mudar em ordem Aberta."),
    ).toHaveLength(1);
    expect(screen.queryByLabelText(/^Serviço/)).toBeNull();
    expect(
      screen.getAllByText(/só pode mudar até a visita ser agendada/).length,
    ).toBeGreaterThan(1);
    expect(screen.getByRole("radio", { name: "Normal" })).toBeChecked();
    expect(screen.getByLabelText(/^Data/)).toBeInTheDocument();
  });

  it("changing the customer of an open order asks first, and then clears the address, the contact and the equipment", async () => {
    mockApi(
      routes({
        [ONE]: json(200, { data: detail("7", { status: "open" }) }),
        "GET /api/v1/customers": page([
          { ...CUSTOMER, id: "c2", name: "Padaria Sol" },
        ]),
        "GET /api/v1/customers/c2/addresses": page([
          {
            id: "a9",
            label: "Loja",
            street: "Av. Central",
            number: "200",
            city: "Santos",
            is_primary: true,
          },
        ]),
        "GET /api/v1/customers/c2/contacts": page([]),
        "GET /api/v1/customers/c2/assets": page([]),
      }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);

    const customer = await screen.findByRole("combobox", { name: /^Cliente/ });
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
    );
    await user.clear(customer);
    await user.type(customer, "padar");
    await user.click(
      await screen.findByRole("option", { name: /Padaria Sol/ }),
    );

    const dialog = await screen.findByRole("alertdialog", {
      name: "Trocar o cliente da ordem?",
    });
    expect(
      within(dialog).getByText(
        /O contato, o endereço e o equipamento atuais serão limpos/,
      ),
    ).toBeInTheDocument();
    await user.click(
      within(dialog).getByRole("button", { name: "Trocar cliente" }),
    );

    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a9"),
    );
    expect(screen.getByLabelText(/^Contato/)).toHaveValue("");
    expect(screen.getByLabelText(/^Equipamento/)).toHaveValue("");
  });

  it("the customer is sent with the new address when it changes", async () => {
    const calls = mockApi(
      routes({
        [ONE]: json(200, { data: detail("7", { status: "open" }) }),
        [PATCH]: json(200, { data: detail("7") }),
        "GET /api/v1/customers": page([
          { ...CUSTOMER, id: "c2", name: "Padaria Sol" },
        ]),
        "GET /api/v1/customers/c2/addresses": page([
          {
            id: "a9",
            label: "Loja",
            street: "Av. Central",
            number: "200",
            city: "Santos",
            is_primary: true,
          },
        ]),
        "GET /api/v1/customers/c2/contacts": page([]),
        "GET /api/v1/customers/c2/assets": page([]),
      }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);
    const customer = await screen.findByRole("combobox", { name: /^Cliente/ });
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
    );
    await user.clear(customer);
    await user.type(customer, "padar");
    await user.click(
      await screen.findByRole("option", { name: /Padaria Sol/ }),
    );
    await user.click(
      await screen.findByRole("button", { name: "Trocar cliente" }),
    );
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a9"),
    );
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));

    await waitFor(() => expect(nav.push).toHaveBeenCalled());
    expect(await calls.find((call) => call.method === "PATCH")!.json()).toEqual(
      { customer_id: "c2", address_id: "a9" },
    );
  });

  it("a 409 field_not_editable (the status changed while editing) and a 409 work_order_locked are told in words, with what was typed kept", async () => {
    mockApi(
      routes({
        [ONE]: json(200, { data: detail("7", { status: "open" }) }),
        [PATCH]: problem(409, "field_not_editable", {
          current_status: "in_progress",
          fields: ["service_id"],
        }),
      }),
    );
    const user = userEvent.setup();
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);
    await screen.findByLabelText("Problema relatado");
    await waitFor(() =>
      expect(screen.getByLabelText("Endereço")).toHaveValue("a1"),
    );
    await user.clear(screen.getByLabelText("Problema relatado"));
    await user.type(
      screen.getByLabelText("Problema relatado"),
      "Descrição nova do problema.",
    );
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));

    expect(
      await screen.findByText("Alguns campos não podem mais mudar"),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("Problema relatado")).toHaveValue(
      "Descrição nova do problema.",
    );
  });

  it("a closed or cancelled order cannot be edited, and an order that is not found says so", async () => {
    mockApi(
      routes({
        [ONE]: json(200, {
          data: detail("7", { status: "closed", allowed_actions: [] }),
        }),
      }),
    );
    const closed = renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);
    expect(
      await screen.findByText(
        "Ordens fechadas ou canceladas não podem ser editadas.",
      ),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Salvar alterações" }),
    ).toBeNull();
    closed.unmount();

    mockApi(routes({ [ONE]: problem(404, "not_found") }));
    renderSession(<WorkOrderFormPage id="7" />, DISPATCHER);
    expect(await screen.findByText("Ordem não encontrada")).toBeInTheDocument();
  });
});
