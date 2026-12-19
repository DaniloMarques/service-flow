import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { expectNoA11yViolations } from "@/test/axe";
import { renderScreen } from "@/test/render";

import { LoginForm } from "./login-form";

const hardNavigate = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
});

async function fill(
  user: ReturnType<typeof userEvent.setup>,
  email = "marta@example.test",
  password = "uma frase longa 2026",
) {
  await user.type(screen.getByLabelText("E-mail"), email);
  await user.type(screen.getByLabelText("Senha", { exact: true }), password);
}

describe("login (SCR-01)", () => {
  it("has labelled fields, the remember me option and the links of the design, and starts at the e-mail", async () => {
    renderScreen(<LoginForm next={null} />);

    expect(
      screen.getByRole("heading", { level: 1, name: "Entrar na sua conta" }),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("E-mail")).toHaveAttribute(
      "autocomplete",
      "username",
    );
    expect(screen.getByLabelText("Senha", { exact: true })).toHaveAttribute(
      "autocomplete",
      "current-password",
    );
    expect(
      screen.getByRole("checkbox", { name: "Lembrar-me por 30 dias" }),
    ).not.toBeChecked();
    expect(
      screen.getByRole("link", { name: "Esqueci minha senha" }),
    ).toHaveAttribute("href", "/forgot-password");
    expect(
      screen.getByRole("link", { name: "Cadastrar empresa" }),
    ).toHaveAttribute("href", "/signup");
    await waitFor(() => expect(screen.getByLabelText("E-mail")).toHaveFocus());
  });

  it("shows field errors linked by aria-describedby, a summary with a link to the field, and sends nothing", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderScreen(<LoginForm next={null} />);

    await user.click(screen.getByRole("button", { name: "Entrar" }));

    const email = screen.getByLabelText("E-mail");
    expect(email).toHaveAttribute("aria-invalid", "true");
    expect(email).toHaveAccessibleDescription("Informe o e-mail.");
    const summary = await screen.findByRole("alert");
    expect(summary).toHaveTextContent("Revise 2 campos");
    await waitFor(() => expect(summary).toHaveFocus());
    await user.click(screen.getByRole("button", { name: "E-mail" }));
    expect(email).toHaveFocus();
    expect(calls).toHaveLength(0);
  });

  it("signs in with remember me, and goes to the way back that came in ?next", async () => {
    const calls = mockApi({
      "POST /api/v1/auth/login": json(200, { data: makeMe({ role: "owner" }) }),
    });
    const user = userEvent.setup();
    renderScreen(<LoginForm next="/account" />);

    await fill(user);
    await user.click(
      screen.getByRole("checkbox", { name: "Lembrar-me por 30 dias" }),
    );
    await user.click(screen.getByRole("button", { name: "Entrar" }));

    await waitFor(() => expect(hardNavigate).toHaveBeenCalledWith("/account"));
    const login = calls.find((c) => c.url.endsWith("/auth/login"));
    expect(await login?.json()).toEqual({
      email: "marta@example.test",
      password: "uma frase longa 2026",
      remember: true,
    });
    expect(login?.headers.get("x-xsrf-token")).toBe("test-token");
    // the CSRF cookie is renewed after the login (conventions.md 8.2)
    expect(
      calls.filter((c) => c.url.endsWith("/sanctum/csrf-cookie")).length,
    ).toBeGreaterThanOrEqual(1);
  });

  it.each([
    ["owner", "/dashboard"],
    ["technician", "/my-work"],
  ] as const)(
    "a %s with no way back goes to %s (FLW-02)",
    async (role, destination) => {
      mockApi({
        "POST /api/v1/auth/login": json(200, { data: makeMe({ role }) }),
      });
      const user = userEvent.setup();
      renderScreen(<LoginForm next={null} />);

      await fill(user);
      await user.click(screen.getByRole("button", { name: "Entrar" }));

      await waitFor(() =>
        expect(hardNavigate).toHaveBeenCalledWith(destination),
      );
    },
  );

  it("wrong credentials: one generic message in an alert region, the typed e-mail stays", async () => {
    mockApi({ "POST /api/v1/auth/login": problem(422, "invalid_credentials") });
    const user = userEvent.setup();
    renderScreen(<LoginForm next={null} />);

    await fill(user);
    await user.click(screen.getByRole("button", { name: "Entrar" }));

    const alert = await screen.findByRole("alert");
    expect(alert).toHaveTextContent("E-mail ou senha inválidos");
    expect(screen.getByLabelText("E-mail")).toHaveValue("marta@example.test");
    expect(hardNavigate).not.toHaveBeenCalled();
  });

  it("429: says how long to wait, keeps the form and blocks the button until the time passes", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      mockApi({
        "POST /api/v1/auth/login": problem(
          429,
          "rate_limited",
          {},
          { "retry-after": "3" },
        ),
      });
      const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime });
      renderScreen(<LoginForm next={null} />);

      await fill(user);
      await user.click(screen.getByRole("button", { name: "Entrar" }));

      const alert = await screen.findByRole("alert");
      expect(alert).toHaveTextContent("Muitas tentativas");
      expect(alert).toHaveTextContent("Tente de novo em 3 segundos");
      expect(screen.getByRole("button", { name: "Entrar" })).toBeDisabled();
      expect(screen.getByLabelText("E-mail")).toHaveValue("marta@example.test");

      await vi.advanceTimersByTimeAsync(3500);
      await waitFor(() =>
        expect(screen.getByRole("button", { name: "Entrar" })).toBeEnabled(),
      );
      expect(screen.getByRole("alert")).toHaveTextContent(
        "Você já pode tentar novamente",
      );
    } finally {
      vi.useRealTimers();
    }
  });

  it("429 with a long wait is the progressive block, told in minutes", async () => {
    mockApi({
      "POST /api/v1/auth/login": problem(
        429,
        "rate_limited",
        {},
        { "retry-after": "900" },
      ),
    });
    const user = userEvent.setup();
    renderScreen(<LoginForm next={null} />);

    await fill(user);
    await user.click(screen.getByRole("button", { name: "Entrar" }));

    const alert = await screen.findByRole("alert");
    expect(alert).toHaveTextContent("Por segurança, o acesso ficou bloqueado");
    expect(alert).toHaveTextContent("15 minutos");
  });

  it("a network failure shows a general error and keeps what was typed", async () => {
    vi.stubGlobal(
      "fetch",
      vi.fn(async (input: RequestInfo | URL) => {
        if (String(input).includes("csrf-cookie")) {
          document.cookie = "XSRF-TOKEN=t; path=/";
          return new Response(null, { status: 204 });
        }
        throw new TypeError("Failed to fetch");
      }),
    );
    const user = userEvent.setup();
    renderScreen(<LoginForm next={null} />);

    await fill(user);
    await user.click(screen.getByRole("button", { name: "Entrar" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Não foi possível conectar",
    );
    expect(screen.getByLabelText("E-mail")).toHaveValue("marta@example.test");
  });

  it("while it sends, the button is disabled and says Entrando...", async () => {
    let release: (value: Response) => void = () => {};
    mockApi({
      "POST /api/v1/auth/login": () =>
        new Promise<Response>((resolve) => (release = resolve)),
    });
    const user = userEvent.setup();
    renderScreen(<LoginForm next={null} />);

    await fill(user);
    await user.click(screen.getByRole("button", { name: "Entrar" }));

    const busy = await screen.findByRole("button", { name: "Entrando..." });
    expect(busy).toBeDisabled();
    expect(busy).toHaveAttribute("aria-busy", "true");
    release(json(200, { data: makeMe() }));
    await waitFor(() => expect(hardNavigate).toHaveBeenCalled());
  });

  it("the password can be shown and hidden with a labelled toggle", async () => {
    const user = userEvent.setup();
    renderScreen(<LoginForm next={null} />);
    const field = screen.getByLabelText("Senha", { exact: true });

    expect(field).toHaveAttribute("type", "password");
    await user.click(screen.getByRole("button", { name: "Mostrar senha" }));
    expect(field).toHaveAttribute("type", "text");
    await user.click(screen.getByRole("button", { name: "Ocultar senha" }));
    expect(field).toHaveAttribute("type", "password");
  });

  it("the expired and revoked variants show their own notice (FLW-14) and still the whole form", () => {
    const { unmount } = renderScreen(
      <LoginForm
        next="/account"
        notice={{
          tone: "info",
          title: "Sua sessão terminou",
          body: "Entre novamente para voltar à página em que você estava.",
        }}
      />,
    );
    expect(screen.getByRole("status")).toHaveTextContent("Sua sessão terminou");
    unmount();

    renderScreen(
      <LoginForm
        next="/account"
        notice={{
          tone: "warning",
          title: "Sua sessão foi encerrada",
          body: "Sua senha ou o seu acesso mudou em outro lugar. Entre novamente para continuar.",
        }}
      />,
    );
    expect(screen.getByRole("status")).toHaveTextContent(
      "Sua sessão foi encerrada",
    );
    expect(screen.getByRole("button", { name: "Entrar" })).toBeInTheDocument();
  });

  it("has no automatic accessibility violations, in the initial and in the error state", async () => {
    const user = userEvent.setup();
    const { container } = renderScreen(<LoginForm next={null} />);
    await expectNoA11yViolations(container);

    await user.click(screen.getByRole("button", { name: "Entrar" }));
    await screen.findByRole("alert");
    await expectNoA11yViolations(container);
  });
});
