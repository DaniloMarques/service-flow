import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderScreen } from "@/test/render";

import { InvitePage } from "./invite-page";

const hardNavigate = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
});

const TOKEN = "T".repeat(43);
const PREVIEW = "GET /api/v1/invitations/" + TOKEN;
const ACCEPT = "POST /api/v1/invitations/" + TOKEN + "/accept";

function preview(accountExists: boolean) {
  return json(200, {
    data: {
      company_name: "Climatiza Sul",
      role_key: "technician",
      email_masked: "j***@exemplo.com",
      account_exists: accountExists,
      expires_at: "2026-12-30T12:00:00Z",
    },
  });
}

describe("aceite de convite (SCR-05)", () => {
  it("checks the link first, with a status the screen reader announces", async () => {
    mockApi({ [PREVIEW]: preview(false) });
    renderScreen(<InvitePage token={TOKEN} />);

    expect(
      screen.getByRole("heading", { level: 1, name: "Verificando convite" }),
    ).toBeInTheDocument();
    expect(screen.getByRole("status")).toBeInTheDocument();
    expect(
      await screen.findByRole("heading", {
        level: 1,
        name: "Você foi convidado para Climatiza Sul",
      }),
    ).toBeInTheDocument();
  });

  it("new account: company and role are text, only name and password are fields, and it is accessible", async () => {
    mockApi({ [PREVIEW]: preview(false) });
    const { container } = renderScreen(<InvitePage token={TOKEN} />);

    await screen.findByLabelText("Seu nome");
    expect(screen.getByText("Empresa: Climatiza Sul")).toBeInTheDocument();
    expect(screen.getByText("Papel: Técnico")).toBeInTheDocument();
    expect(screen.getByLabelText("Senha")).toHaveAttribute(
      "autocomplete",
      "new-password",
    );
    expect(screen.getByText("Mínimo de 12 caracteres.")).toBeInTheDocument();
    expect(screen.queryByLabelText(/papel/i)).toBeNull();
    expect(screen.queryByLabelText(/empresa/i)).toBeNull();
    expect(
      screen.getByRole("button", { name: "Aceitar e entrar" }),
    ).toBeInTheDocument();
    await waitFor(() =>
      expect(screen.getByLabelText("Seu nome")).toHaveFocus(),
    );
    await expectNoA11yViolations(container);
  });

  it("existing account: the masked e-mail and only the current password", async () => {
    mockApi({ [PREVIEW]: preview(true) });
    const { container } = renderScreen(<InvitePage token={TOKEN} />);

    await screen.findByRole("heading", {
      level: 1,
      name: "Entre para aceitar o convite",
    });
    expect(screen.getByText("E-mail: j***@exemplo.com")).toBeInTheDocument();
    expect(screen.queryByLabelText("Seu nome")).toBeNull();
    expect(screen.getByLabelText("Senha atual")).toHaveAttribute(
      "autocomplete",
      "current-password",
    );
    expect(
      screen.getByRole("button", { name: "Entrar e aceitar" }),
    ).toBeInTheDocument();
    await expectNoA11yViolations(container);
  });

  it("validates before sending: name and a password of 12 characters", async () => {
    const calls = mockApi({ [PREVIEW]: preview(false) });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);
    await screen.findByLabelText("Seu nome");

    await user.type(screen.getByLabelText("Senha"), "curta");
    await user.click(screen.getByRole("button", { name: "Aceitar e entrar" }));

    expect(screen.getByLabelText("Seu nome")).toHaveAccessibleDescription(
      "Informe o nome.",
    );
    expect(screen.getByLabelText("Senha")).toHaveAccessibleDescription(
      expect.stringContaining("A senha precisa ter pelo menos 12 caracteres."),
    );
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Revise 2 campos",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("accepts a new account: sends name and password only, renews the CSRF cookie and goes to the home of the role", async () => {
    const calls = mockApi({
      [PREVIEW]: preview(false),
      [ACCEPT]: json(200, { data: makeMe({ role: "technician" }) }),
    });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);
    await screen.findByLabelText("Seu nome");

    await user.type(screen.getByLabelText("Seu nome"), "Ana Souza");
    await user.type(
      screen.getByLabelText("Senha"),
      "uma frase longa e unica para a Ana 2026",
    );
    await user.click(screen.getByRole("button", { name: "Aceitar e entrar" }));

    await waitFor(() => expect(hardNavigate).toHaveBeenCalledWith("/my-work"));
    const accept = calls.find((c) => c.method === "POST");
    expect(await accept?.json()).toEqual({
      name: "Ana Souza",
      password: "uma frase longa e unica para a Ana 2026",
    });
    expect(accept?.headers.get("x-xsrf-token")).toBe("test-token");
    // the CSRF cookie is asked for again after the session started
    expect(
      calls.filter((c) => c.url.endsWith("/sanctum/csrf-cookie")).length,
    ).toBeGreaterThanOrEqual(2);
  });

  it("existing account: sends the password alone, and a wrong one is said under the field, keeping the form", async () => {
    const calls = mockApi({
      [PREVIEW]: preview(true),
      [ACCEPT]: problem(422, "invalid_credentials", {
        errors: {
          password: [
            {
              code: "current_password_invalid",
              message: "A senha atual está incorreta.",
            },
          ],
        },
      }),
    });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);
    await screen.findByLabelText("Senha atual");

    await user.type(
      screen.getByLabelText("Senha atual"),
      "senha errada qualquer",
    );
    await user.click(screen.getByRole("button", { name: "Entrar e aceitar" }));

    expect(
      await screen.findByText("A senha atual está incorreta."),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("Senha atual")).toHaveValue(
      "senha errada qualquer",
    );
    expect(await calls.find((c) => c.method === "POST")?.json()).toEqual({
      password: "senha errada qualquer",
    });
    expect(hardNavigate).not.toHaveBeenCalled();
  });

  it("a password the policy refuses is said under the field", async () => {
    mockApi({
      [PREVIEW]: preview(false),
      [ACCEPT]: problem(422, "validation_failed", {
        errors: {
          password: [{ code: "password_too_common", message: "x" }],
        },
      }),
    });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);
    await screen.findByLabelText("Seu nome");

    await user.type(screen.getByLabelText("Seu nome"), "Ana Souza");
    await user.type(screen.getByLabelText("Senha"), "password12345");
    await user.click(screen.getByRole("button", { name: "Aceitar e entrar" }));

    expect(
      await screen.findByText("Esta senha é comum demais. Escolha outra."),
    ).toBeInTheDocument();
  });

  it("an invalid link (410 on look) is one card for every reason, with the way to the login", async () => {
    mockApi({ [PREVIEW]: problem(410, "invitation_invalid") });
    const { container } = renderScreen(<InvitePage token={TOKEN} />);

    expect(
      await screen.findByRole("heading", {
        level: 1,
        name: "Este convite não é mais válido",
      }),
    ).toBeInTheDocument();
    expect(
      screen.getByText("Peça um novo convite a quem o enviou."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Ir para o login" }),
    ).toHaveAttribute("href", "/login");
    await expectNoA11yViolations(container);
  });

  it("a link that stops being valid while the person types (410 on accept) becomes the same card", async () => {
    mockApi({
      [PREVIEW]: preview(false),
      [ACCEPT]: problem(410, "invitation_invalid"),
    });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);
    await screen.findByLabelText("Seu nome");

    await user.type(screen.getByLabelText("Seu nome"), "Ana Souza");
    await user.type(
      screen.getByLabelText("Senha"),
      "uma frase longa e unica 2026",
    );
    await user.click(screen.getByRole("button", { name: "Aceitar e entrar" }));

    expect(
      await screen.findByRole("heading", {
        name: "Este convite não é mais válido",
      }),
    ).toBeInTheDocument();
  });

  it("the conflict of companies has its own card, shown only after the password was right", async () => {
    mockApi({
      [PREVIEW]: preview(true),
      [ACCEPT]: problem(409, "invitation_account_conflict"),
    });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);
    await screen.findByLabelText("Senha atual");

    await user.type(
      screen.getByLabelText("Senha atual"),
      "minha senha de sempre",
    );
    await user.click(screen.getByRole("button", { name: "Entrar e aceitar" }));

    expect(
      await screen.findByRole("heading", {
        level: 1,
        name: "Não foi possível aceitar",
      }),
    ).toBeInTheDocument();
    expect(
      screen.getByText(
        "Sua conta já está vinculada a outra empresa e esta versão permite uma.",
      ),
    ).toBeInTheDocument();
  });

  it("a rate limit or a network failure on the look is an error with a way to try again", async () => {
    let attempt = 0;
    mockApi({
      [PREVIEW]: () => {
        attempt += 1;
        return attempt === 1
          ? problem(429, "rate_limited", {}, { "retry-after": "30" })
          : preview(false);
      },
    });
    const user = userEvent.setup();
    renderScreen(<InvitePage token={TOKEN} />);

    expect(
      await screen.findByRole("heading", {
        name: "Não foi possível verificar o convite",
      }),
    ).toBeInTheDocument();
    expect(screen.getByRole("alert")).toHaveTextContent("30 segundos");

    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));

    expect(await screen.findByLabelText("Seu nome")).toBeInTheDocument();
  });
});
