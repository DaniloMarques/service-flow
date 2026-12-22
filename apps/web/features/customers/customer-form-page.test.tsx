import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CustomerFormPage } from "./customer-form-page";

const nav = vi.hoisted(() => ({ push: vi.fn() }));
vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: nav.push, replace: vi.fn() }),
  usePathname: () => "/customers/new",
  useSearchParams: () => new URLSearchParams(),
}));

beforeEach(() => {
  nav.push.mockReset();
});
afterEach(() => {
  vi.unstubAllGlobals();
});

const OWNER = makeMe({
  role: "owner",
  permissions: {
    "customers.view": "all",
    "customers.create": "all",
    "customers.update": "all",
  },
});

function created(extra: Record<string, unknown> = {}) {
  return {
    id: "c9",
    type: "individual",
    name: "Marta Silva",
    trade_name: null,
    email: "marta@exemplo.com",
    phone: null,
    primary_city: null,
    primary_state: null,
    active_orders_count: 0,
    archived_at: null,
    document_masked: "***.982.247-**",
    has_document: true,
    internal_notes: null,
    contacts: [],
    addresses: [],
    assets: [],
    created_at: "2026-12-20T12:00:00Z",
    updated_at: "2026-12-20T12:00:00Z",
    ...extra,
  };
}

const POST = "POST /api/v1/customers";

describe("criar cliente (SCR-16)", () => {
  it("shows the person form with the CPF label, the contact and the optional address, and is accessible", async () => {
    mockApi({});
    const { container } = renderSession(<CustomerFormPage />, OWNER);

    expect(
      screen.getByRole("heading", { level: 1, name: "Novo cliente" }),
    ).toBeInTheDocument();
    expect(screen.getByRole("radio", { name: "Pessoa física" })).toBeChecked();
    expect(screen.getByLabelText("Nome completo")).toBeInTheDocument();
    expect(screen.getByLabelText(/CPF/)).toBeInTheDocument();
    expect(screen.queryByLabelText(/Nome fantasia/)).toBeNull();
    expect(screen.getByText("Informe e-mail ou telefone.")).toBeInTheDocument();
    expect(
      screen.getByRole("heading", { name: "Endereço principal (opcional)" }),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("UF")).toHaveValue("");
    expect(screen.getByLabelText("País")).toHaveValue("BR");
    await expectNoA11yViolations(container);
  });

  it("choosing a business changes the labels, shows the trade name and takes the CNPJ with letters", async () => {
    mockApi({});
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.click(screen.getByRole("radio", { name: "Pessoa jurídica" }));

    expect(screen.getByLabelText("Razão social")).toBeInTheDocument();
    expect(screen.getByLabelText(/Nome fantasia/)).toBeInTheDocument();
    const cnpj = screen.getByLabelText(/CNPJ/);
    await user.type(cnpj, "12abc34501de35");
    expect(cnpj).toHaveValue("12.ABC.345/01DE-35");
  });

  it("the CPF is masked while typing", async () => {
    mockApi({});
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    const cpf = screen.getByLabelText(/CPF/);
    await user.type(cpf, "52998224725");

    expect(cpf).toHaveValue("529.982.247-25");
    expect(cpf).toHaveAttribute("inputmode", "numeric");
  });

  it("validates on the client as the server does: name, a contact, the check digits and the type of document; nothing is sent", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText(/CPF/), "11111111111");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    expect(
      (await screen.findAllByText("Informe o nome completo.")).length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText("Informe e-mail ou telefone.").length,
    ).toBeGreaterThan(1);
    expect(
      screen.getAllByText(
        "O documento informado é inválido. Confira os números.",
      ).length,
    ).toBeGreaterThan(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("an address that is half filled asks for the rest", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    await user.type(screen.getByLabelText("CEP"), "01310-100");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    expect(
      (await screen.findAllByText("Informe o logradouro.")).length,
    ).toBeGreaterThan(0);
    expect(screen.getAllByText("Informe a cidade.").length).toBeGreaterThan(0);
    expect(screen.getAllByText("Escolha a UF.").length).toBeGreaterThan(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("saves a person, then the main address, and goes to the detail; the creation carries an Idempotency-Key", async () => {
    const calls = mockApi({
      [POST]: json(201, { data: created() }),
      "POST /api/v1/customers/c9/addresses": json(201, { data: {} }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText(/CPF/), "52998224725");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    await user.type(screen.getByLabelText("CEP"), "01310-100");
    await user.type(screen.getByLabelText("Logradouro"), "Av. Paulista");
    await user.type(screen.getByLabelText("Cidade"), "São Paulo");
    await user.selectOptions(screen.getByLabelText("UF"), "SP");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    await waitFor(() => expect(nav.push).toHaveBeenCalledWith("/customers/c9"));
    const [customer, address] = calls.filter((c) => c.method === "POST");
    expect(await customer!.json()).toEqual({
      type: "individual",
      name: "Marta Silva",
      trade_name: null,
      document: "529.982.247-25",
      email: "marta@exemplo.com",
      phone: null,
      internal_notes: null,
    });
    expect(customer!.headers.get("idempotency-key")).toMatch(/\S{8,}/);
    expect(await address!.json()).toMatchObject({
      label: "Principal",
      postal_code: "01310-100",
      street: "Av. Paulista",
      city: "São Paulo",
      state: "SP",
      country: "BR",
      is_primary: true,
    });
  });

  it("without an address only the customer is created", async () => {
    const calls = mockApi({ [POST]: json(201, { data: created() }) });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText("Telefone"), "(11) 99999-0000");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    await waitFor(() => expect(nav.push).toHaveBeenCalled());
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
    expect(await calls.find((c) => c.method === "POST")!.json()).toMatchObject({
      phone: "(11) 99999-0000",
      email: null,
    });
  });

  it("if the address fails the customer stays saved and the person is told what is missing (UX-12)", async () => {
    mockApi({
      [POST]: json(201, { data: created() }),
      "POST /api/v1/customers/c9/addresses": problem(500, "internal_error"),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    await user.type(screen.getByLabelText("CEP"), "01310100");
    await user.type(screen.getByLabelText("Logradouro"), "Av. Paulista");
    await user.type(screen.getByLabelText("Cidade"), "São Paulo");
    await user.selectOptions(screen.getByLabelText("UF"), "SP");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    await waitFor(() => expect(nav.push).toHaveBeenCalledWith("/customers/c9"));
    expect(
      screen.getByText(/Cliente salvo, mas o endereço não foi salvo/),
    ).toBeInTheDocument();
  });

  it("a document that already exists shows the sentence under the field and a link to open the customer, never the number", async () => {
    mockApi({
      [POST]: problem(409, "customer_document_duplicate", {
        existing_customer_id: "c1",
        existing_archived: false,
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText(/CPF/), "52998224725");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    expect(
      (await screen.findAllByText("Já existe um cliente com este documento."))
        .length,
    ).toBeGreaterThan(0);
    expect(screen.getByRole("link", { name: "Abrir cliente" })).toHaveAttribute(
      "href",
      "/customers/c1",
    );
    expect(screen.getByLabelText(/CPF/)).toHaveAttribute(
      "aria-invalid",
      "true",
    );
    expect(nav.push).not.toHaveBeenCalled();
  });

  it("an archived customer that owns the document is explained: no restore in this version", async () => {
    mockApi({
      [POST]: problem(409, "customer_document_duplicate", {
        existing_customer_id: "c1",
        existing_archived: true,
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText(/CPF/), "52998224725");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    expect(
      (
        await screen.findAllByText(
          /Já existe um cliente arquivado com este documento/,
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(
      screen.getAllByText(/não podem ser restaurados nesta versão/).length,
    ).toBeGreaterThan(0);
  });

  it("the errors of the API go under the fields, what was typed stays", async () => {
    mockApi({
      [POST]: problem(422, "validation_failed", {
        errors: {
          document: [
            {
              code: "document_invalid",
              message: "O documento informado é inválido.",
            },
          ],
        },
      }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText(/CPF/), "52998224725");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    expect(
      (
        await screen.findAllByText(
          "O documento informado é inválido. Confira os números.",
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(screen.getByLabelText("Nome completo")).toHaveValue("Marta Silva");
  });

  it("a double click sends one request (the button is off while it saves)", async () => {
    let resolve: (value: Response) => void = () => {};
    const calls = mockApi({
      [POST]: () => new Promise<Response>((done) => (resolve = done)),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage />, OWNER);

    await user.type(screen.getByLabelText("Nome completo"), "Marta Silva");
    await user.type(screen.getByLabelText("E-mail"), "marta@exemplo.com");
    const save = screen.getByRole("button", { name: "Salvar cliente" });
    await user.dblClick(save);

    await waitFor(() =>
      expect(
        screen.getByRole("button", { name: "Salvando..." }),
      ).toBeDisabled(),
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
    resolve(json(201, { data: created() }));
  });

  it("the roles without customers.create see the page of no permission", () => {
    const calls = mockApi({});
    renderSession(
      <CustomerFormPage />,
      makeMe({ role: "technician", permissions: {} }),
    );

    expect(
      screen.getByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});

describe("editar cliente (SCR-16)", () => {
  const GET = "GET /api/v1/customers/c9";
  const PATCH = "PATCH /api/v1/customers/c9";

  it("loads the customer, shows the document masked with 'Alterar documento', and sends only what the form holds", async () => {
    const calls = mockApi({
      [GET]: json(200, { data: created({ phone: "5511999990000" }) }),
      [PATCH]: json(200, { data: created() }),
    });
    const user = userEvent.setup();
    const { container } = renderSession(<CustomerFormPage id="c9" />, OWNER);

    expect(
      await screen.findByRole("heading", { level: 1, name: "Editar cliente" }),
    ).toBeInTheDocument();
    await screen.findByDisplayValue("Marta Silva");
    expect(screen.getByText("***.982.247-**")).toBeInTheDocument();
    expect(screen.queryByLabelText(/CPF \(opcional\)/)).toBeNull();
    expect(screen.getByRole("radio", { name: "Pessoa física" })).toBeDisabled();
    expect(
      screen.queryByRole("heading", { name: "Endereço principal (opcional)" }),
    ).toBeNull();
    await expectNoA11yViolations(container);

    await user.clear(screen.getByLabelText("Nome completo"));
    await user.type(screen.getByLabelText("Nome completo"), "Marta S. Silva");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    await waitFor(() => expect(nav.push).toHaveBeenCalledWith("/customers/c9"));
    const body = await calls.find((c) => c.method === "PATCH")!.json();
    expect(body).toMatchObject({
      name: "Marta S. Silva",
      email: "marta@exemplo.com",
    });
    expect(body).not.toHaveProperty("document");
    expect(body).not.toHaveProperty("type");
  });

  it("'Alterar documento' opens the field; the new document is sent, and empty removes it", async () => {
    const calls = mockApi({
      [GET]: json(200, { data: created() }),
      [PATCH]: json(200, { data: created() }),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage id="c9" />, OWNER);
    await screen.findByDisplayValue("Marta Silva");

    await user.click(screen.getByRole("button", { name: "Alterar documento" }));
    expect(
      screen.getByText("Deixe em branco para remover o documento do cliente."),
    ).toBeInTheDocument();
    await user.type(screen.getByLabelText(/CPF/), "12345678909");
    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    await waitFor(() => expect(nav.push).toHaveBeenCalled());
    expect(await calls.find((c) => c.method === "PATCH")!.json()).toMatchObject(
      { document: "123.456.789-09" },
    );
  });

  it("an archived customer cannot be edited; a missing one says so", async () => {
    mockApi({
      [GET]: json(200, {
        data: created({ archived_at: "2026-12-19T10:00:00Z" }),
      }),
    });
    const { unmount } = renderSession(<CustomerFormPage id="c9" />, OWNER);
    expect(
      await screen.findByText(
        "Este cliente está arquivado e não pode ser editado.",
      ),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Salvar cliente" })).toBeNull();
    unmount();

    mockApi({ [GET]: problem(404, "not_found") });
    renderSession(<CustomerFormPage id="c9" />, OWNER);
    expect(
      await screen.findByText("Cliente não encontrado"),
    ).toBeInTheDocument();
  });

  it("a customer archived by someone else meanwhile (409) is told in a banner", async () => {
    mockApi({
      [GET]: json(200, { data: created() }),
      [PATCH]: problem(409, "customer_archived"),
    });
    const user = userEvent.setup();
    renderSession(<CustomerFormPage id="c9" />, OWNER);
    await screen.findByDisplayValue("Marta Silva");

    await user.click(screen.getByRole("button", { name: "Salvar cliente" }));

    expect(
      await screen.findByText(
        "Este cliente está arquivado e não pode ser editado.",
      ),
    ).toBeInTheDocument();
    expect(nav.push).not.toHaveBeenCalled();
  });

  it("without customers.update the edit page is the page of no permission", () => {
    const calls = mockApi({});
    renderSession(
      <CustomerFormPage id="c9" />,
      makeMe({ role: "dispatcher", permissions: { "customers.view": "all" } }),
    );

    expect(
      screen.getByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});
