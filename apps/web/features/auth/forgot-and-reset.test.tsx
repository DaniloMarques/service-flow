import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, mockApi, problem } from "@/test/fixtures";
import { renderScreen } from "@/test/render";

import { ForgotPasswordForm } from "./forgot-password-form";
import { ResetPasswordForm } from "./reset-password-form";

const hardNavigate = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
});

describe("forgot password (SCR-03)", () => {
  it("sends the e-mail and shows the same confirmation whatever the account is", async () => {
    const calls = mockApi({
      "POST /api/v1/auth/forgot-password": json(202, {
        data: { status: "accepted" },
      }),
    });
    const user = userEvent.setup();
    renderScreen(<ForgotPasswordForm />);

    expect(
      screen.getByText("Enviaremos um link válido por 1 hora."),
    ).toBeInTheDocument();
    await user.type(screen.getByLabelText("E-mail"), "alguem@example.test");
    await user.click(screen.getByRole("button", { name: "Enviar link" }));

    expect(
      await screen.findByRole("heading", {
        level: 1,
        name: "Verifique seu e-mail",
      }),
    ).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent(
      "Se houver uma conta com esse e-mail, o link chegará em instantes.",
    );
    expect(
      screen.getByRole("link", { name: "Voltar para o login" }),
    ).toHaveAttribute("href", "/login");
    expect(
      await calls.find((c) => c.url.endsWith("/forgot-password"))?.json(),
    ).toEqual({ email: "alguem@example.test" });
  });

  it("an invalid e-mail is a field error and nothing is sent", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderScreen(<ForgotPasswordForm />);

    await user.type(screen.getByLabelText("E-mail"), "alguem");
    await user.click(screen.getByRole("button", { name: "Enviar link" }));

    expect(screen.getByLabelText("E-mail")).toHaveAccessibleDescription(
      "Informe um e-mail válido.",
    );
    expect(calls).toHaveLength(0);
  });

  it("429 keeps the form and tells the wait", async () => {
    mockApi({
      "POST /api/v1/auth/forgot-password": problem(
        429,
        "rate_limited",
        {},
        { "retry-after": "120" },
      ),
    });
    const user = userEvent.setup();
    renderScreen(<ForgotPasswordForm />);

    await user.type(screen.getByLabelText("E-mail"), "alguem@example.test");
    await user.click(screen.getByRole("button", { name: "Enviar link" }));

    expect(await screen.findByRole("alert")).toHaveTextContent("2 minutos");
    expect(screen.getByLabelText("E-mail")).toHaveValue("alguem@example.test");
  });

  it("has no automatic accessibility violations", async () => {
    const { container } = renderScreen(<ForgotPasswordForm />);
    await expectNoA11yViolations(container);
  });
});

describe("reset password (SCR-04)", () => {
  const token = "a".repeat(64);

  async function fillPasswords(
    user: ReturnType<typeof userEvent.setup>,
    confirm = "uma frase longa 2026",
  ) {
    await user.type(
      screen.getByLabelText("Nova senha"),
      "uma frase longa 2026",
    );
    await user.type(screen.getByLabelText("Repetir senha"), confirm);
  }

  it("sends token, e-mail and the new password, then goes to the login with the notice", async () => {
    const calls = mockApi({
      "POST /api/v1/auth/reset-password": json(200, { data: { status: "ok" } }),
    });
    const user = userEvent.setup();
    renderScreen(
      <ResetPasswordForm token={token} email="marta@example.test" />,
    );

    await fillPasswords(user);
    await user.click(screen.getByRole("button", { name: "Salvar nova senha" }));

    await waitFor(() =>
      expect(hardNavigate).toHaveBeenCalledWith("/login?reset=done"),
    );
    expect(
      await calls.find((c) => c.url.endsWith("/reset-password"))?.json(),
    ).toEqual({
      token,
      email: "marta@example.test",
      password: "uma frase longa 2026",
    });
  });

  it("the two passwords must match", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderScreen(
      <ResetPasswordForm token={token} email="marta@example.test" />,
    );

    await fillPasswords(user, "outra senha diferente");
    await user.click(screen.getByRole("button", { name: "Salvar nova senha" }));

    expect(screen.getByLabelText("Repetir senha")).toHaveAccessibleDescription(
      "As senhas não coincidem.",
    );
    expect(calls).toHaveLength(0);
  });

  it("an expired or used token (reset_token_invalid) explains and offers a new link", async () => {
    mockApi({
      "POST /api/v1/auth/reset-password": problem(422, "reset_token_invalid"),
    });
    const user = userEvent.setup();
    renderScreen(
      <ResetPasswordForm token={token} email="marta@example.test" />,
    );

    await fillPasswords(user);
    await user.click(screen.getByRole("button", { name: "Salvar nova senha" }));

    expect(
      await screen.findByRole("heading", {
        level: 1,
        name: "Este link não vale mais",
      }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Pedir novo link" }),
    ).toHaveAttribute("href", "/forgot-password");
  });

  it("a weak password comes back from the server as a field error and keeps the form", async () => {
    mockApi({
      "POST /api/v1/auth/reset-password": problem(422, "validation_failed", {
        errors: { password: [{ code: "password_compromised", message: "x" }] },
      }),
    });
    const user = userEvent.setup();
    renderScreen(
      <ResetPasswordForm token={token} email="marta@example.test" />,
    );

    await fillPasswords(user);
    await user.click(screen.getByRole("button", { name: "Salvar nova senha" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Revise 1 campo",
    );
    expect(screen.getByLabelText("Nova senha")).toHaveAccessibleDescription(
      expect.stringContaining("vazamentos conhecidos"),
    );
  });

  it("a link without the e-mail of the account is reported, not sent", () => {
    renderScreen(<ResetPasswordForm token={token} email={null} />);

    expect(
      screen.getByRole("heading", { level: 1, name: "Link incompleto" }),
    ).toBeInTheDocument();
  });

  it("has no automatic accessibility violations", async () => {
    const { container } = renderScreen(
      <ResetPasswordForm token={token} email="marta@example.test" />,
    );
    await expectNoA11yViolations(container);
  });
});
