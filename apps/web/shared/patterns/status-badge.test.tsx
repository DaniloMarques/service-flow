import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";

import {
  PriorityLabel,
  StatusBadge,
  type WorkOrderPriority,
  type WorkOrderStatus,
} from "./status-badge";

// the eight statuses, their labels, tones and markers
const STATUSES: [WorkOrderStatus, string, string][] = [
  ["open", "Aberta", "ring"],
  ["assigned", "Atribuída", "ring"],
  ["scheduled", "Agendada", "ring"],
  ["in_progress", "Em execução", "half"],
  ["waiting", "Aguardando", "half"],
  ["completed", "Concluída", "full"],
  ["closed", "Fechada", "full"],
  ["cancelled", "Cancelada", "ban"],
];

describe("StatusBadge", () => {
  it.each(STATUSES)(
    "%s is written as %s with the %s marker",
    (status, label, marker) => {
      const { container } = render(<StatusBadge status={status} />);

      expect(screen.getByText(label)).toBeInTheDocument();
      expect(container.querySelector("[data-status]")).toHaveAttribute(
        "data-status",
        status,
      );
      if (marker === "ban") {
        expect(container.querySelector("[data-marker]")).toBeNull();
        expect(container.querySelector("svg")).toHaveAttribute(
          "aria-hidden",
          "true",
        );
      } else {
        expect(container.querySelector("[data-marker]")).toHaveAttribute(
          "data-marker",
          marker,
        );
      }
    },
  );

  it("uses the color tokens of its own status", () => {
    const { container } = render(
      <>
        {STATUSES.map(([status]) => (
          <StatusBadge key={status} status={status} />
        ))}
      </>,
    );
    const classes = (status: string) =>
      container.querySelector(`[data-status="${status}"]`)?.className ?? "";

    expect(classes("open")).toContain("bg-status-open-bg");
    expect(classes("in_progress")).toContain("text-status-in-progress-fg");
    expect(classes("waiting")).toContain("bg-status-waiting-bg");
    expect(classes("completed")).toContain("bg-status-completed-bg");
    expect(classes("cancelled")).toContain("bg-status-cancelled-bg");
  });

  it("the word carries the information: the marker is hidden from assistive technology", async () => {
    const { container } = render(
      <>
        {STATUSES.map(([status]) => (
          <StatusBadge key={status} status={status} />
        ))}
      </>,
    );
    for (const svg of container.querySelectorAll("svg"))
      expect(svg).toHaveAttribute("aria-hidden", "true");
    await expectNoA11yViolations(container);
  });
});

describe("PriorityLabel", () => {
  const cases: [WorkOrderPriority, string][] = [
    ["low", "Baixa"],
    ["normal", "Normal"],
    ["high", "Alta"],
    ["urgent", "Urgente"],
  ];

  it.each(cases)("%s is written as %s", (priority, label) => {
    render(<PriorityLabel priority={priority} />);
    expect(screen.getByText(label)).toHaveAttribute("data-priority", priority);
  });

  it("only urgent is a colored label; high is bold text; low is secondary text", () => {
    const { container } = render(
      <>
        {cases.map(([priority]) => (
          <PriorityLabel key={priority} priority={priority} />
        ))}
      </>,
    );
    const el = (p: string) =>
      container.querySelector(`[data-priority="${p}"]`)!;

    expect(el("urgent").className).toContain("bg-priority-urgent-bg");
    expect(el("high").className).toContain("font-semibold");
    expect(el("high").className).not.toContain("bg-");
    expect(el("normal").className).not.toContain("bg-");
    expect(el("low").className).toContain("text-text-secondary");
  });

  it("outside a Prioridade column it says the noun", () => {
    render(<PriorityLabel priority="high" withNoun />);
    expect(screen.getByText("Prioridade alta")).toBeInTheDocument();
  });
});
