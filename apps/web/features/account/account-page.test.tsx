import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { AccountPage } from "./account-page";

const hardNavigate = vi.hoisted(() => vi.fn());
vi.mock("@/shared/lib/navigate", () => ({ hardNavigate }));
vi.mock("next/navigation", () => ({
  usePathname: () => "/account",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
  hardNavigate.mockReset();
});

describe("Meu perfil (SCR-22)", () => {
  it("shows the name as a field and the e-mail and the role as read-only text (UX-22)", () => {
    renderSession(
      <AccountPage />,
      makeMe({ role: "dispatcher", name: "Rafael Souza" }),
    );

    expect(
      screen.getByRole("heading", { level: 1, name: "Meu perfil" }),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("Nome")).toHaveValue("Rafael Souza");
    expect(screen.getByText("marta@example.test")).toBeInTheDocument();
    expect(screen.getByText("Despachante")).toBeInTheDocument();
    expect(screen.queryByLabelText("E-mail")).toBeNull();
  });

  it("saves the name with PATCH /auth/me and confirms with a short toast", async () => {
    const calls = mockApi({
      "PATCH /api/v1/auth/me": json(200, {
        data: makeMe({ name: "Marta Souza" }),
      }),
    });
    const user = userEvent.setup();
    renderSession(<AccountPage />);

    const name = screen.getByLabelText("Nome");
    await user.clear(name);
    await user.type(name, "Marta Souza");
    await user.click(screen.getByRole("button", { name: "Salvar" }));

    await waitFor(() =>
      expect(screen.getByText("Dados salvos")).toBeInTheDocument(),
    );
    expect(await calls.find((c) => c.method === "PATCH")?.json()).toEqual({
      name: "Marta Souza",
    });
  });

  it("a name that is too short is a field error and nothing is sent", async () => {
    const calls = mockApi({});
    const user = userEvent.setup();
    renderSession(<AccountPage />);

    await user.clear(screen.getByLabelText("Nome"));
    await user.type(screen.getByLabelText("Nome"), "M");
    await user.click(screen.getByRole("button", { name: "Salvar" }));

    expect(screen.getByLabelText("Nome")).toHaveAccessibleDescription(
      "O nome precisa ter pelo menos 2 caracteres.",
    );
    expect(calls).toHaveLength(0);
  });

  it("changes the password with PUT /auth/me/password, clears the fields and says the other sessions end", async () => {
    const calls = mockApi({
      "PUT /api/v1/auth/me/password": new Response(null, { status: 204 }),
    });
    const user = userEvent.setup();
    renderSession(<AccountPage />);

    expect(
      screen.getByText("As outras sessões serão encerradas."),
    ).toBeInTheDocument();
    await user.type(screen.getByLabelText("Senha atual"), "senha antiga 2026");
    await user.type(screen.getByLabelText("Nova senha"), "uma senha nova 2027");
    await user.click(screen.getByRole("button", { name: "Alterar senha" }));

    await waitFor(() =>
      expect(screen.getByText("Senha alterada")).toBeInTheDocument(),
    );
    expect(screen.getByLabelText("Senha atual")).toHaveValue("");
    const put = calls.find((c) => c.method === "PUT");
    expect(await put?.json()).toEqual({
      current_password: "senha antiga 2026",
      password: "uma senha nova 2027",
    });
    expect(put?.headers.get("x-xsrf-token")).toBe("test-token");
  });

  it("a wrong current password comes back on its own field, in Portuguese, with the new password kept", async () => {
    mockApi({
      "PUT /api/v1/auth/me/password": problem(422, "validation_failed", {
        errors: {
          current_password: [
            { code: "current_password_invalid", message: "x" },
          ],
        },
      }),
    });
    const user = userEvent.setup();
    renderSession(<AccountPage />);

    await user.type(screen.getByLabelText("Senha atual"), "errada errada 1");
    await user.type(screen.getByLabelText("Nova senha"), "uma senha nova 2027");
    await user.click(screen.getByRole("button", { name: "Alterar senha" }));

    await screen.findByText("A senha atual está incorreta.");
    expect(screen.getByLabelText("Senha atual")).toHaveAccessibleDescription(
      "A senha atual está incorreta.",
    );
    expect(screen.getByLabelText("Nova senha")).toHaveValue(
      "uma senha nova 2027",
    );
  });

  it("Sair ends the session on the server and goes to the login", async () => {
    const calls = mockApi({
      "POST /api/v1/auth/logout": new Response(null, { status: 204 }),
    });
    const user = userEvent.setup();
    renderSession(<AccountPage />);

    await user.click(screen.getByRole("button", { name: "Sair" }));

    await waitFor(() => expect(hardNavigate).toHaveBeenCalledWith("/login"));
    expect(
      calls.some((c) => c.url.endsWith("/auth/logout") && c.method === "POST"),
    ).toBe(true);
  });

  it("Sair on a session that is already gone also goes to the login", async () => {
    mockApi({ "POST /api/v1/auth/logout": problem(401, "session_expired") });
    const user = userEvent.setup();
    renderSession(<AccountPage />);

    await user.click(screen.getByRole("button", { name: "Sair" }));

    await waitFor(() => expect(hardNavigate).toHaveBeenCalledWith("/login"));
  });

  it("has no automatic accessibility violations", async () => {
    const { container } = renderSession(<AccountPage />);
    await expectNoA11yViolations(container);
  });
});
