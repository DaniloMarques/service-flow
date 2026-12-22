import { screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { OnboardingPage } from "./onboarding-page";

afterEach(() => {
  vi.unstubAllGlobals();
});

const OWNER = makeMe({
  role: "owner",
  permissions: { "company.settings": "all" },
});
const ONBOARDING = "GET /api/v1/companies/current/onboarding";

function progress(done: boolean[]) {
  const keys = ["company_profile", "team", "services", "first_customer"];
  return json(200, {
    data: {
      completed: done.every(Boolean),
      steps: keys.map((key, index) => ({ key, done: done[index] })),
    },
  });
}

describe("configuração inicial (SCR-06)", () => {
  it("lists the four steps of the MVP in order, the first one that is not done as the current one, each with the screen that owns it", async () => {
    mockApi({ [ONBOARDING]: progress([true, false, false, false]) });
    const { container } = renderSession(<OnboardingPage />, OWNER);

    expect(
      screen.getByRole("heading", {
        level: 1,
        name: "Configurar Empresa Demo Refrigeração",
      }),
    ).toBeInTheDocument();
    const list = await screen.findByRole("list", {
      name: "Passos da configuração",
    });
    const items = within(list).getAllByRole("listitem");
    expect(items).toHaveLength(4);
    expect(
      items.map((item) => within(item).getByRole("heading").textContent),
    ).toEqual(["Dados da empresa", "Equipe", "Serviços", "Primeiro cliente"]);
    expect(items.map((item) => item.getAttribute("aria-current"))).toEqual([
      null,
      "step",
      null,
      null,
    ]);
    expect(within(items[0]!).getByText("Concluído")).toBeInTheDocument();
    expect(within(items[1]!).getByText("A fazer")).toBeInTheDocument();
    expect(
      items.map((item) => within(item).getByRole("link").getAttribute("href")),
    ).toEqual([
      "/settings/company",
      "/settings/users",
      "/services",
      "/customers",
    ]);
    expect(screen.queryByText("Configuração concluída")).toBeNull();
    await expectNoA11yViolations(container);
  });

  it('"Fazer depois" goes to the dashboard and stores nothing', async () => {
    const calls = mockApi({
      [ONBOARDING]: progress([false, false, false, false]),
    });
    renderSession(<OnboardingPage />, OWNER);
    await screen.findByRole("list");

    expect(screen.getByRole("link", { name: "Fazer depois" })).toHaveAttribute(
      "href",
      "/dashboard",
    );
    expect(calls.filter((c) => c.method !== "GET")).toHaveLength(0);
  });

  it("when everything is done it says so and offers the dashboard", async () => {
    mockApi({ [ONBOARDING]: progress([true, true, true, true]) });
    renderSession(<OnboardingPage />, OWNER);

    expect(
      await screen.findByText("Configuração concluída"),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Ir para o painel" }),
    ).toHaveAttribute("href", "/dashboard");
    expect(screen.getAllByText("Concluído")).toHaveLength(4);
  });

  it("shows the loading state and an error with a retry", async () => {
    let attempt = 0;
    mockApi({
      [ONBOARDING]: () =>
        ++attempt === 1
          ? problem(500, "internal_error")
          : progress([false, false, false, false]),
    });
    const user = userEvent.setup();
    renderSession(<OnboardingPage />, OWNER);

    expect(screen.getByRole("status")).toBeInTheDocument();
    expect(
      await screen.findByText("Não foi possível carregar a configuração."),
    ).toBeInTheDocument();
    await user.click(screen.getByRole("button", { name: "Tentar novamente" }));
    expect(await screen.findByRole("list")).toBeInTheDocument();
  });

  it("a role without company.settings sees the page of no permission", () => {
    const calls = mockApi({});
    renderSession(
      <OnboardingPage />,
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
});
