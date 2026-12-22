import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CompanyPage } from "./company-page";

vi.mock("next/navigation", () => ({
  usePathname: () => "/settings/company",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
});

const GET = "GET /api/v1/companies/current";
const PATCH = "PATCH /api/v1/companies/current";

function company(overrides: Record<string, unknown> = {}) {
  return {
    id: "0193a5c2-7b1e-7064-9a1b-000000000064",
    name: "Climatiza Sul",
    locale: "pt-BR",
    currency_code: "BRL",
    timezone: "America/Sao_Paulo",
    has_logo: false,
    phone: "+5511999990000",
    address: "Rua das Flores, 10",
    currency_locked: false,
    email_delivery_mode: "live",
    created_at: "2026-12-10T12:00:00Z",
    updated_at: "2026-12-18T14:30:00Z",
    ...overrides,
  };
}

const ADMIN_ME = makeMe({
  role: "administrator",
  permissions: { "company.settings": "all" },
});

describe("configurações da empresa (SCR-21)", () => {
  it("shows the data of the company in labelled fields, with the optional ones marked, and is accessible", async () => {
    mockApi({ [GET]: json(200, { data: company() }) });
    const { container } = renderSession(<CompanyPage />, ADMIN_ME);

    expect(
      screen.getByRole("heading", {
        level: 1,
        name: "Configurações da empresa",
      }),
    ).toBeInTheDocument();
    expect(await screen.findByLabelText("Nome da empresa")).toHaveValue(
      "Climatiza Sul",
    );
    expect(screen.getByLabelText(/Telefone/)).toHaveValue("+5511999990000");
    expect(screen.getByLabelText(/Endereço/)).toHaveValue("Rua das Flores, 10");
    expect(screen.getByLabelText("Idioma")).toHaveValue("pt-BR");
    expect(screen.getByLabelText("Moeda")).toHaveValue("BRL");
    expect(screen.getByLabelText("Fuso horário")).toHaveValue(
      "America/Sao_Paulo",
    );
    expect(screen.getByText("Telefone", { exact: false })).toBeInTheDocument();
    expect(screen.queryByText("E-mail em modo de demonstração")).toBeNull();
    await expectNoA11yViolations(container);
  });

  it("warns that e-mail is a demonstration when the server says so (US-NOT-02)", async () => {
    mockApi({
      [GET]: json(200, { data: company({ email_delivery_mode: "demo" }) }),
    });
    renderSession(<CompanyPage />, ADMIN_ME);

    expect(
      await screen.findByText("E-mail em modo de demonstração"),
    ).toBeInTheDocument();
  });

  it("shows the loading state, then the error with a way to try again", async () => {
    let attempt = 0;
    mockApi({
      [GET]: () => {
        attempt += 1;
        return attempt === 1
          ? problem(500, "internal_error")
          : json(200, { data: company() });
      },
    });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);

    expect(screen.getByRole("status")).toBeInTheDocument();
    expect(
      await screen.findByText("Não foi possível carregar a empresa."),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(await screen.findByLabelText("Nome da empresa")).toBeInTheDocument();
  });

  it("saves the changes: empty optional fields go as null, a toast confirms, and the time zone warning appears when it changes", async () => {
    const calls = mockApi({
      [GET]: json(200, { data: company() }),
      [PATCH]: json(200, {
        data: company({
          name: "Climatiza Norte",
          phone: null,
          timezone: "America/Manaus",
        }),
      }),
    });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);
    const name = await screen.findByLabelText("Nome da empresa");

    await user.clear(name);
    await user.type(name, "Climatiza Norte");
    await user.clear(screen.getByLabelText(/Telefone/));
    expect(screen.queryByText(/altera só a exibição/)).toBeNull();
    await user.selectOptions(
      screen.getByLabelText("Fuso horário"),
      "America/Manaus",
    );
    expect(screen.getByText(/altera só a exibição/)).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));

    await waitFor(() =>
      expect(screen.getByText("Alterações salvas")).toBeInTheDocument(),
    );
    expect(await calls.find((c) => c.method === "PATCH")?.json()).toEqual({
      name: "Climatiza Norte",
      phone: null,
      address: "Rua das Flores, 10",
      locale: "pt-BR",
      currency_code: "BRL",
      timezone: "America/Manaus",
    });
  });

  it("validates the name before sending", async () => {
    const calls = mockApi({ [GET]: json(200, { data: company() }) });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);
    const name = await screen.findByLabelText("Nome da empresa");

    await user.clear(name);
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));

    expect(name).toHaveAccessibleDescription("Informe o nome da empresa.");
    expect(calls.filter((c) => c.method === "PATCH")).toHaveLength(0);
  });

  it("maps a 422 of the API to the field, and a 409 currency_locked to its own sentence", async () => {
    let attempt = 0;
    mockApi({
      [GET]: json(200, { data: company() }),
      [PATCH]: () => {
        attempt += 1;
        return attempt === 1
          ? problem(422, "validation_failed", {
              errors: {
                timezone: [
                  {
                    code: "invalid_choice",
                    message: "Fuso horário desconhecido.",
                  },
                ],
              },
            })
          : problem(409, "currency_locked");
      },
    });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);
    await screen.findByLabelText("Nome da empresa");

    await user.selectOptions(screen.getByLabelText("Moeda"), "USD");
    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));
    expect(
      await screen.findByText("Fuso horário desconhecido."),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("Fuso horário")).toHaveAttribute(
      "aria-invalid",
      "true",
    );

    await user.click(screen.getByRole("button", { name: "Salvar alterações" }));
    expect(
      await screen.findByText(
        "Moeda bloqueada: já existem valores registrados.",
      ),
    ).toBeInTheDocument();
  });

  it("a locked currency is disabled with its reason", async () => {
    mockApi({ [GET]: json(200, { data: company({ currency_locked: true }) }) });
    renderSession(<CompanyPage />, ADMIN_ME);

    const currency = await screen.findByLabelText("Moeda");
    expect(currency).toBeDisabled();
    expect(currency).toHaveAccessibleDescription(
      "Moeda bloqueada: já existem valores registrados.",
    );
  });

  it("a role without company.settings sees the page of no permission, and nothing is requested", () => {
    const calls = mockApi({});
    renderSession(
      <CompanyPage />,
      makeMe({ role: "dispatcher", permissions: { "customers.view": "all" } }),
    );

    expect(
      screen.getByRole("heading", { name: "Sem permissão" }),
    ).toBeInTheDocument();
    expect(calls).toHaveLength(0);
  });
});

describe("logotipo (SCR-21)", () => {
  const png = () =>
    new File([new Uint8Array(2048)], "logo.png", { type: "image/png" });

  it("without a logo shows the empty state and the button to send one", async () => {
    mockApi({ [GET]: json(200, { data: company() }) });
    renderSession(<CompanyPage />, ADMIN_ME);

    expect(await screen.findByText("Sem logotipo")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Enviar logotipo" }),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Remover" })).toBeNull();
    expect(
      screen.getByText("JPEG, PNG ou WebP, até 10 MB."),
    ).toBeInTheDocument();
  });

  it("sends the file straight to the storage in three steps and shows the new logo", async () => {
    const calls = mockApi({
      [GET]: json(200, { data: company() }),
      "POST /api/v1/companies/current/logo/upload-url": json(201, {
        data: {
          upload_id: "x".repeat(40),
          method: "PUT",
          url: "http://localhost:8334/serviceflow-private/companies/c/branding/o?X-Amz-Signature=sig",
          headers: { "Content-Type": "image/png", "Content-Length": "2048" },
          expires_at: "2026-12-20T15:00:00Z",
          max_size_bytes: 10485760,
        },
      }),
      "PUT /serviceflow-private/companies/c/branding/o": new Response(null, {
        status: 200,
      }),
      "POST /api/v1/companies/current/logo/confirm": json(200, {
        data: company({ has_logo: true }),
      }),
    });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);
    await screen.findByText("Sem logotipo");

    await user.upload(
      screen.getByLabelText("Logotipo", { selector: "input" }),
      png(),
    );

    expect(
      await screen.findByRole("img", { name: "Logotipo de Climatiza Sul" }),
    ).toBeInTheDocument();
    expect(screen.getByText("Logotipo atualizado")).toBeInTheDocument();
    const methods = calls
      .filter((c) => !c.url.includes("csrf") && !c.url.endsWith("/auth/me"))
      .map((c) => `${c.method} ${new URL(c.url).pathname}`);
    expect(methods).toEqual([
      "GET /api/v1/companies/current",
      "POST /api/v1/companies/current/logo/upload-url",
      "PUT /serviceflow-private/companies/c/branding/o",
      "POST /api/v1/companies/current/logo/confirm",
    ]);
    const put = calls.find((c) => c.method === "PUT");
    // the storage gets the file and the signed type, never the cookie of the application
    expect(put?.headers.get("content-type")).toBe("image/png");
    expect(put?.headers.get("x-xsrf-token")).toBeNull();
    expect(
      await calls.find((c) => c.url.endsWith("/upload-url"))?.json(),
    ).toEqual({
      content_type: "image/png",
      size_bytes: 2048,
    });
    expect(screen.getByRole("img")).toHaveAttribute(
      "src",
      expect.stringContaining("/api/v1/companies/current/logo"),
    );
  });

  it("refuses an SVG and a file above 10 MB before asking the API for anything", async () => {
    const calls = mockApi({ [GET]: json(200, { data: company() }) });
    const user = userEvent.setup({ applyAccept: false });
    renderSession(<CompanyPage />, ADMIN_ME);
    await screen.findByText("Sem logotipo");
    const input = screen.getByLabelText("Logotipo", { selector: "input" });

    await user.upload(
      input,
      new File(["<svg/>"], "logo.svg", { type: "image/svg+xml" }),
    );
    expect(
      await screen.findByText("Use um arquivo JPEG, PNG ou WebP."),
    ).toBeInTheDocument();

    const big = new File([new Uint8Array(1)], "big.png", { type: "image/png" });
    Object.defineProperty(big, "size", { value: 10 * 1024 * 1024 + 1 });
    await user.upload(input, big);
    expect(
      await screen.findByText("O arquivo passa de 10 MB."),
    ).toBeInTheDocument();
    expect(calls.filter((c) => c.method !== "GET")).toHaveLength(0);
  });

  it("a storage that refuses the PUT leaves one sentence and no logo", async () => {
    mockApi({
      [GET]: json(200, { data: company() }),
      "POST /api/v1/companies/current/logo/upload-url": json(201, {
        data: {
          upload_id: "x".repeat(40),
          method: "PUT",
          url: "http://localhost:8334/serviceflow-private/companies/c/branding/o?X-Amz-Signature=sig",
          headers: { "Content-Type": "image/png", "Content-Length": "2048" },
          expires_at: "2026-12-20T15:00:00Z",
          max_size_bytes: 10485760,
        },
      }),
      "PUT /serviceflow-private/companies/c/branding/o": new Response(
        "denied",
        { status: 403 },
      ),
    });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);
    await screen.findByText("Sem logotipo");

    await user.upload(
      screen.getByLabelText("Logotipo", { selector: "input" }),
      png(),
    );

    expect(
      await screen.findByText(
        "Não foi possível enviar o logotipo. Tente de novo.",
      ),
    ).toBeInTheDocument();
    expect(screen.queryByRole("img")).toBeNull();
  });

  it("removes the logo after a confirmation", async () => {
    const calls = mockApi({
      [GET]: json(200, { data: company({ has_logo: true }) }),
      "DELETE /api/v1/companies/current/logo": new Response(null, {
        status: 204,
      }),
    });
    const user = userEvent.setup();
    renderSession(<CompanyPage />, ADMIN_ME);
    await screen.findByRole("img", { name: "Logotipo de Climatiza Sul" });

    await user.click(screen.getByRole("button", { name: "Remover" }));
    const dialog = await screen.findByRole("alertdialog", {
      name: "Remover o logotipo?",
    });
    expect(calls.filter((c) => c.method === "DELETE")).toHaveLength(0);
    await user.click(within(dialog).getByRole("button", { name: "Remover" }));

    await waitFor(() => expect(screen.queryByRole("img")).toBeNull());
    expect(screen.getByText("Logotipo removido")).toBeInTheDocument();
    expect(calls.filter((c) => c.method === "DELETE")).toHaveLength(1);
  });
});
