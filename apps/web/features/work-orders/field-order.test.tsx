import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { MyWorkPage } from "./my-work-page";
import { detail, history, page, summary } from "./test-data";
import { WorkOrderDetailPage } from "./work-order-detail-page";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/work-orders/7",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
});

const TECHNICIAN = makeMe({
  role: "technician",
  permissions: {
    "work_orders.view": "own",
    "work_orders.update_status": "own",
  },
});
const ONE = "GET /api/v1/work-orders/7";
const HISTORY = "GET /api/v1/work-orders/7/history";
const TRANSITIONS = "POST /api/v1/work-orders/7/transitions";

function field(status: string, actions: string[], extra = {}) {
  return detail("7", {
    status,
    allowed_actions: actions,
    contact: {
      id: "k1",
      name: "Helena Prado",
      role_title: "Síndica",
      phone: "5511977776666",
    },
    ...extra,
  });
}

async function bodyOf(request: Request) {
  return JSON.parse(await request.clone().text());
}

/** The bar of the field: what a Technician presses on a phone. */
const bar = () =>
  screen.getByRole("toolbar", { name: "Ações da ordem em campo" });

describe("SCR-13, a ordem em campo do técnico", () => {
  it("before the start: one primary action in the bar, no edition, no office action, and the screen is accessible", async () => {
    mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, { data: field("scheduled", ["start"]) }),
    });
    const { container } = renderSession(
      <WorkOrderDetailPage id="7" />,
      TECHNICIAN,
    );

    await screen.findByRole("heading", { level: 1, name: "OS-2026-000007" });
    expect(
      within(bar()).getByRole("button", { name: "Iniciar atendimento" }),
    ).toBeInTheDocument();
    for (const name of [
      "Atribuir",
      "Agendar",
      "Cancelar ordem",
      "Fechar",
      "Reabrir",
      "Mais ações",
    ])
      expect(screen.queryByRole("button", { name })).toBeNull();
    expect(screen.queryByRole("link", { name: "Editar" })).toBeNull();
    // the history is behind a button, not loaded until it is asked for (wireframes SCR-13)
    expect(
      screen.getByRole("button", { name: "Ver histórico" }),
    ).toBeInTheDocument();
    expect(screen.queryByRole("region", { name: "Histórico" })).toBeNull();
    await expectNoA11yViolations(container);
  });

  it("Iniciar atendimento is done with one press: the order in progress comes back, the bar changes to Pausar and Concluir, and the status is announced", async () => {
    let state = field("scheduled", ["start"]);
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TRANSITIONS]: () => {
        state = field("in_progress", ["pause", "complete", "update_result"]);
        return json(200, { data: state });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    await userEvent.click(
      await within(await screen.findByRole("toolbar")).findByRole("button", {
        name: "Iniciar atendimento",
      }),
    );

    expect(
      await within(bar()).findByRole("button", { name: "Concluir" }),
    ).toBeInTheDocument();
    expect(
      within(bar()).getByRole("button", { name: "Pausar" }),
    ).toBeInTheDocument();
    expect(
      within(bar()).queryByRole("button", { name: "Iniciar atendimento" }),
    ).toBeNull();
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({
      action: "start",
      expected_status: "scheduled",
    });
    expect(
      screen.getByText("A ordem agora está Em execução."),
    ).toBeInTheDocument();
    // the card of the result opens with the order in progress
    expect(
      await screen.findByRole("region", { name: "Resultado" }),
    ).toBeInTheDocument();
  });

  it("a start that finds the order changed (cancelled by the office) is a warning with Recarregar, and reloading shows the order as it is", async () => {
    let state = field("assigned", ["start"]);
    let first = true;
    mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TRANSITIONS]: () => {
        if (first) {
          first = false;
          state = field("cancelled", [], {
            cancellation_reason: "Cliente desistiu do serviço.",
            cancelled_at: "2026-12-21T12:00:00Z",
          });
          return problem(409, "work_order_locked", {
            current_status: "cancelled",
          });
        }
        return json(200, { data: state });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    await userEvent.click(
      await within(await screen.findByRole("toolbar")).findByRole("button", {
        name: "Iniciar atendimento",
      }),
    );

    expect(
      await screen.findByText(/mudou enquanto você o via/),
    ).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Recarregar" }));
    expect(await screen.findByText("Ordem cancelada")).toBeInTheDocument();
    expect(screen.queryByRole("toolbar")).toBeNull();
    expect(
      screen.getByText("Motivo: Cliente desistiu do serviço."),
    ).toBeInTheDocument();
  });

  it("Pausar (DLG-03): the reason of the wait is required, Outro asks for the note, and what is sent is the reason and the note", async () => {
    let state = field("in_progress", ["pause", "complete", "update_result"]);
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TRANSITIONS]: () => {
        state = field("waiting", ["resume", "update_result"], {
          waiting_reason: "other",
          waiting_note: "Chuva forte",
        });
        return json(200, { data: state });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    await userEvent.click(
      await within(await screen.findByRole("toolbar")).findByRole("button", {
        name: "Pausar",
      }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Pausar atendimento",
    });
    expect(within(dialog).getAllByRole("radio")).toHaveLength(5);

    await userEvent.click(
      within(dialog).getByRole("button", { name: "Pausar" }),
    );
    expect(
      (await within(dialog).findAllByText("Escolha o motivo da espera."))
        .length,
    ).toBeGreaterThan(0);

    await userEvent.click(within(dialog).getByRole("radio", { name: "Outro" }));
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Pausar" }),
    );
    expect(
      (await within(dialog).findAllByText("Descreva o motivo em Observação."))
        .length,
    ).toBeGreaterThan(0);
    expect(calls.some((call) => call.url.endsWith("/transitions"))).toBe(false);

    await userEvent.type(
      within(dialog).getByLabelText(/Observação/),
      "Chuva forte",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Pausar" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({
      action: "pause",
      expected_status: "in_progress",
      waiting_reason: "other",
      note: "Chuva forte",
    });
    expect(
      await screen.findByText(/Aguardando outro motivo desde/),
    ).toBeInTheDocument();
    expect(
      within(bar()).getByRole("button", { name: "Retomar atendimento" }),
    ).toBeInTheDocument();
  });

  it("Concluir (DLG-04): the summary has 10 characters and the outcome is chosen; the conclusion sends both and the order is completed with no bar", async () => {
    let state = field("in_progress", ["pause", "complete", "update_result"]);
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TRANSITIONS]: () => {
        state = field("completed", ["update_result"], {
          result_summary: "Troca do capacitor e teste de operação",
          outcome: "resolved",
        });
        return json(200, { data: state });
      },
    });
    const { container } = renderSession(
      <WorkOrderDetailPage id="7" />,
      TECHNICIAN,
    );

    await userEvent.click(
      await within(await screen.findByRole("toolbar")).findByRole("button", {
        name: "Concluir",
      }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Concluir atendimento",
    });
    await userEvent.type(
      within(dialog).getByLabelText(/O que foi feito/),
      "curto",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Concluir" }),
    );
    expect(
      (
        await within(dialog).findAllByText(
          "Descreva o que foi feito com pelo menos 10 caracteres.",
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(
      (await within(dialog).findAllByText("Escolha o resultado.")).length,
    ).toBeGreaterThan(0);
    expect(calls.some((call) => call.url.endsWith("/transitions"))).toBe(false);
    await expectNoA11yViolations(container);

    await userEvent.clear(within(dialog).getByLabelText(/O que foi feito/));
    await userEvent.type(
      within(dialog).getByLabelText(/O que foi feito/),
      "Troca do capacitor e teste de operação",
    );
    await userEvent.click(
      within(dialog).getByRole("radio", { name: "Resolvido" }),
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Concluir" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({
      action: "complete",
      expected_status: "in_progress",
      result_summary: "Troca do capacitor e teste de operação",
      outcome: "resolved",
    });
    expect(document.querySelector("[data-status=completed]")).toHaveTextContent(
      "Concluída",
    );
    expect(screen.queryByRole("toolbar")).toBeNull();
    // a completed order still lets the Technician adjust the result
    expect(
      screen.getByRole("button", { name: "Atualizar resultado" }),
    ).toBeInTheDocument();
  });

  it("a waiting order shows the banner with the reason and the bar has Retomar atendimento, done with one press", async () => {
    let state = field("waiting", ["resume", "update_result"], {
      waiting_reason: "awaiting_parts",
      waiting_note: "Capacitor encomendado.",
    });
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TRANSITIONS]: () => {
        state = field("in_progress", ["pause", "complete", "update_result"]);
        return json(200, { data: state });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    expect(
      await screen.findByText(/Aguardando peça desde/),
    ).toBeInTheDocument();
    await userEvent.click(
      within(bar()).getByRole("button", { name: "Retomar atendimento" }),
    );

    expect(
      await within(bar()).findByRole("button", { name: "Concluir" }),
    ).toBeInTheDocument();
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({ action: "resume", expected_status: "waiting" });
  });

  it("an order that was reassigned to another technician is a 404 with the way back to his list", async () => {
    mockApi({
      [HISTORY]: problem(404, "not_found"),
      [ONE]: problem(404, "not_found"),
    });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    expect(await screen.findByText("Ordem não encontrada")).toBeInTheDocument();
    expect(
      screen.getByRole("link", { name: "Voltar para minhas ordens" }),
    ).toHaveAttribute("href", "/my-work");
    expect(screen.queryByRole("toolbar")).toBeNull();
  });

  it("the history of the field is loaded when it is asked for", async () => {
    mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, { data: field("assigned", ["start"]) }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    await userEvent.click(
      await screen.findByRole("button", { name: "Ver histórico" }),
    );

    expect(
      await screen.findByRole("region", { name: "Histórico" }),
    ).toBeInTheDocument();
    expect(
      await screen.findByText("Nenhum evento registrado."),
    ).toBeInTheDocument();
  });
});

describe("SCR-12 ligada às ações (US-WO-05, US-WO-14)", () => {
  it("after the Technician starts an order the list of his orders is read again and shows it in the group Em execução", async () => {
    let status = "scheduled";
    let lists = 0;
    mockApi({
      [HISTORY]: history([]),
      [ONE]: () =>
        json(200, {
          data: field(
            status,
            status === "scheduled"
              ? ["start"]
              : ["pause", "complete", "update_result"],
          ),
        }),
      "GET /api/v1/work-orders": () => {
        lists += 1;
        return page([
          summary("7", { status, scheduled_at: null, allowed_actions: [] }),
        ]);
      },
      [TRANSITIONS]: () => {
        status = "in_progress";
        return json(200, {
          data: field("in_progress", ["pause", "complete", "update_result"]),
        });
      },
    });
    renderSession(
      <>
        <MyWorkPage />
        <WorkOrderDetailPage id="7" />
      </>,
      TECHNICIAN,
    );
    expect(
      await screen.findByRole("heading", { level: 2, name: "Sem data" }),
    ).toBeInTheDocument();
    const before = lists;

    await userEvent.click(
      await within(await screen.findByRole("toolbar")).findByRole("button", {
        name: "Iniciar atendimento",
      }),
    );

    expect(
      await screen.findByRole("heading", { level: 2, name: "Em execução" }),
    ).toBeInTheDocument();
    expect(lists).toBeGreaterThan(before);
  });
});
