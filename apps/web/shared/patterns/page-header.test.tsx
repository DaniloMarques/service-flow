import { render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";

import { Button } from "@/shared/ui/button";

import { StatusBadge } from "./status-badge";
import { ActionsMenu, PageHeader } from "./page-header";

describe("PageHeader (design-system 7.2)", () => {
  it("title is the h1, the way back is a link with its own name, badges follow the title, the primary action is last", () => {
    const { container } = render(
      <PageHeader
        title="OS-2026-000123"
        back={{ href: "/work-orders", label: "Voltar para ordens" }}
        badges={<StatusBadge status="scheduled" />}
      >
        <Button>Editar</Button>
        <Button variant="primary">Iniciar</Button>
      </PageHeader>,
    );

    expect(
      screen.getByRole("heading", { level: 1, name: "OS-2026-000123" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Voltar para ordens" }),
    ).toHaveAttribute("href", "/work-orders");
    expect(screen.getByText("Agendada")).toBeInTheDocument();
    const buttons = within(container)
      .getAllByRole("button")
      .map((b) => b.textContent);
    expect(buttons).toEqual(["Editar", "Iniciar"]);
  });

  it("has no way back without a parent page, and works without actions", async () => {
    const { container } = render(<PageHeader title="Ordens" />);

    expect(screen.queryByRole("link")).toBeNull();
    expect(screen.getByRole("heading", { name: "Ordens" })).toHaveAttribute(
      "tabindex",
      "-1",
    );
    await expectNoA11yViolations(container);
  });
});

describe("ActionsMenu (Mais ações)", () => {
  it("lists the actions, puts the destructive one last after a divider in the critical color, and calls the choice", async () => {
    const reopen = vi.fn();
    const cancel = vi.fn();
    render(
      <ActionsMenu
        actions={[
          {
            key: "cancel",
            label: "Cancelar ordem",
            destructive: true,
            onSelect: cancel,
          },
          { key: "reopen", label: "Reabrir ordem", onSelect: reopen },
        ]}
      />,
    );

    await userEvent.click(screen.getByRole("button", { name: "Mais ações" }));
    const items = screen.getAllByRole("menuitem");
    expect(items.map((item) => item.textContent)).toEqual([
      "Reabrir ordem",
      "Cancelar ordem",
    ]);
    expect(items[1]!.className).toContain("text-text-critical");
    expect(screen.getByRole("separator")).toBeInTheDocument();

    await userEvent.click(items[0]!);
    expect(reopen).toHaveBeenCalledOnce();
    expect(cancel).not.toHaveBeenCalled();
  });

  it("renders nothing when there is no action (a role without permission sees no empty menu)", () => {
    const { container } = render(<ActionsMenu actions={[]} />);
    expect(container).toBeEmptyDOMElement();
  });
});
