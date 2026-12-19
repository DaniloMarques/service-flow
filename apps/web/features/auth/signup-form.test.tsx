import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderScreen } from "@/test/render";

import { SignupForm } from "./signup-form";

const hardNavigate = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
});

async function fillAll(user: ReturnType<typeof userEvent.setup>) {
  await user.type(
    screen.getByLabelText("Nome da empresa"),
    "Empresa Demo Refrigeração",
  );
  await user.type(screen.getByLabelText("Seu nome"), "Marta Oliveira");
  await user.type(screen.getByLabelText("E-mail"), "marta@example.test");
  await user.type(
    screen.getByLabelText("Senha", { exact: true }),
    "uma frase longa 2026",
  );
}

describe("signup (SCR-02)", () => {
  it("says up front that all fields are required, and shows the password rule linked to the field", () => {
    renderScreen(<SignupForm />);

    expect(
      screen.getByText(
        "Todos os campos são obrigatórios, exceto os marcados como opcionais.",
      ),
    ).toBeInTheDocument();
    expect(
      screen.getByLabelText("Senha", { exact: true }),
    ).toHaveAccessibleDescription("Mínimo de 12 caracteres.");
  });

  it("creates the company and goes to the onboarding", async () => {
    const calls = mockApi({
      "POST /api/v1/auth/register-company": json(201, { data: makeMe() }),
    });
    const user = userEvent.setup();
    renderScreen(<SignupForm />);

    await fillAll(user);
    await user.click(
      screen.getByRole("button", { name: "Criar minha empresa" }),
    );

    await waitFor(() =>
      expect(hardNavigate).toHaveBeenCalledWith("/onboarding"),
    );
    const sent = await calls
      .find((c) => c.url.endsWith("/auth/register-company"))
      ?.json();
    expect(sent).toEqual({
      company_name: "Empresa Demo Refrigeração",
      name: "Marta Oliveira",
      email: "marta@example.test",
      password: "uma frase longa 2026",
    });
  });

  it("a short password is caught before sending, with the message of BR-USR-07", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderScreen(<SignupForm />);

    await user.type(screen.getByLabelText("Nome da empresa"), "Empresa Demo");
    await user.type(screen.getByLabelText("Seu nome"), "Marta");
    await user.type(screen.getByLabelText("E-mail"), "marta@example.test");
    await user.type(screen.getByLabelText("Senha", { exact: true }), "curta");
    await user.click(
      screen.getByRole("button", { name: "Criar minha empresa" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "A senha precisa ter pelo menos 12 caracteres.",
    );
    expect(calls).toHaveLength(0);
  });

  it("maps the 422 of the server to each field by its stable code (e-mail taken, common password)", async () => {
    mockApi({
      "POST /api/v1/auth/register-company": problem(422, "validation_failed", {
        errors: {
          email: [{ code: "email_taken", message: "texto do servidor" }],
          password: [
            { code: "password_too_common", message: "texto do servidor" },
          ],
        },
      }),
    });
    const user = userEvent.setup();
    renderScreen(<SignupForm />);

    await fillAll(user);
    await user.click(
      screen.getByRole("button", { name: "Criar minha empresa" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Revise 2 campos",
    );
    expect(screen.getByLabelText("E-mail")).toHaveAccessibleDescription(
      "Este e-mail já está em uso.",
    );
    expect(
      screen.getByLabelText("Senha", { exact: true }),
    ).toHaveAccessibleDescription(
      expect.stringContaining("Esta senha é comum demais. Escolha outra."),
    );
    // what the user typed stays
    expect(screen.getByLabelText("Nome da empresa")).toHaveValue(
      "Empresa Demo Refrigeração",
    );
    expect(hardNavigate).not.toHaveBeenCalled();
  });

  it("429 on signup waits with the time of Retry-After and keeps the form", async () => {
    mockApi({
      "POST /api/v1/auth/register-company": problem(
        429,
        "rate_limited",
        {},
        { "retry-after": "1800" },
      ),
    });
    const user = userEvent.setup();
    renderScreen(<SignupForm />);

    await fillAll(user);
    await user.click(
      screen.getByRole("button", { name: "Criar minha empresa" }),
    );

    const alert = await screen.findByRole("alert");
    expect(alert).toHaveTextContent("30 minutos");
    expect(
      screen.getByRole("button", { name: "Criar minha empresa" }),
    ).toBeDisabled();
  });

  it("a server failure is a general error with the code to quote to support", async () => {
    mockApi({
      "POST /api/v1/auth/register-company": problem(500, "internal_error"),
    });
    const user = userEvent.setup();
    renderScreen(<SignupForm />);

    await fillAll(user);
    await user.click(
      screen.getByRole("button", { name: "Criar minha empresa" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Código: req-test-1",
    );
  });

  it("has no automatic accessibility violations", async () => {
    const { container } = renderScreen(<SignupForm />);
    await expectNoA11yViolations(container);
  });
});
