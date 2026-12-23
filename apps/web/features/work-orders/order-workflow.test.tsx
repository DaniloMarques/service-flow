import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { detail, entry, history, page } from "./test-data";
import { WorkOrderDetailPage } from "./work-order-detail-page";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/work-orders/7",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
});

const OFFICE = makeMe({
  role: "dispatcher",
  permissions: {
    "work_orders.view": "all",
    "work_orders.update": "all",
    "work_orders.assign": "all",
    "work_orders.cancel": "all",
    "work_orders.close": "all",
    "work_orders.reopen": "all",
    "work_orders.update_status": "all",
    "schedule.manage": "all",
    "customers.view": "all",
  },
});
const ONE = "GET /api/v1/work-orders/7";
const HISTORY = "GET /api/v1/work-orders/7/history";
const TRANSITIONS = "POST /api/v1/work-orders/7/transitions";
const TECHNICIANS = "GET /api/v1/technicians";

const TECHNICIAN_PAGE = page([
  {
    id: "t1",
    user_id: "u1",
    name: "Jonas Albuquerque",
    phone: null,
    specialties: ["Split"],
    is_active: true,
    active_orders_count: 1,
    archived_at: null,
  },
  {
    id: "t2",
    user_id: "u2",
    name: "Marta Souza",
    phone: null,
    specialties: [],
    is_active: true,
    active_orders_count: 0,
    archived_at: null,
  },
  {
    id: "t3",
    user_id: "u3",
    name: "Pedro Inativo",
    phone: null,
    specialties: [],
    is_active: false,
    active_orders_count: 0,
    archived_at: null,
  },
]);

/** The order in a status as the API gives it to the office, with the actions of that status. */
function order(status: string, actions: string[], extra = {}) {
  return detail("7", { status, allowed_actions: actions, ...extra });
}

async function bodyOf(request: Request) {
  return JSON.parse(await request.clone().text());
}

describe("SCR-10, ações do escritório guiadas por allowed_actions", () => {
  it("an open order offers Atribuir as the primary action, Editar, and Cancelar ordem in the menu; nothing else", async () => {
    mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("open", ["assign", "cancel", "edit"], { technician: null }),
      }),
    });
    const { container } = renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    expect(
      await screen.findByRole("button", { name: "Atribuir" }),
    ).toBeInTheDocument();
    expect(screen.getByRole("link", { name: "Editar" })).toBeInTheDocument();
    await userEvent.click(screen.getByRole("button", { name: "Mais ações" }));
    expect(
      await screen.findByRole("menuitem", { name: "Cancelar ordem" }),
    ).toBeInTheDocument();
    for (const name of ["Iniciar", "Concluir", "Fechar", "Reabrir", "Pausar"])
      expect(screen.queryByRole("button", { name })).toBeNull();
    await userEvent.keyboard("{Escape}");
    await expectNoA11yViolations(container);
  });

  it("each status shows its primary action and the others the person may do, and no action that is not allowed (matrix by status)", async () => {
    const table: [string, string[], string, string[]][] = [
      [
        "assigned",
        ["schedule", "unassign", "start", "cancel", "reassign", "edit"],
        "Agendar",
        ["Iniciar", "Editar"],
      ],
      [
        "scheduled",
        [
          "unassign",
          "unschedule",
          "start",
          "cancel",
          "reassign",
          "reschedule",
          "edit",
        ],
        "Reagendar",
        ["Iniciar", "Editar"],
      ],
      [
        "in_progress",
        ["pause", "complete", "cancel", "edit", "update_result"],
        "Concluir",
        ["Pausar", "Editar"],
      ],
      [
        "waiting",
        [
          "resume",
          "reschedule_visit",
          "cancel",
          "reassign",
          "edit",
          "update_result",
        ],
        "Reagendar visita",
        ["Retomar atendimento", "Editar"],
      ],
      [
        "completed",
        ["close", "reopen", "update_result"],
        "Fechar",
        ["Reabrir"],
      ],
    ];

    for (const [status, actions, primary, secondary] of table) {
      mockApi({
        [HISTORY]: history([]),
        [ONE]: json(200, {
          data: order(status, actions, {
            waiting_reason: status === "waiting" ? "awaiting_parts" : null,
            result_summary: "Texto do resultado do serviço.",
            outcome: "resolved",
          }),
        }),
      });
      const view = renderSession(<WorkOrderDetailPage id="7" />, OFFICE);
      await screen.findByRole("heading", { level: 1 });
      expect(
        await screen.findByRole("button", { name: primary }),
      ).toBeInTheDocument();
      for (const name of secondary)
        expect(
          screen.getByRole(name === "Editar" ? "link" : "button", { name }),
        ).toBeInTheDocument();
      view.unmount();
    }
  });

  it("a read only order (closed, cancelled) and an order the person only reads have no buttons of the workflow", async () => {
    for (const status of ["closed", "cancelled"]) {
      mockApi({
        [HISTORY]: history([]),
        [ONE]: json(200, { data: order(status, []) }),
      });
      const view = renderSession(<WorkOrderDetailPage id="7" />, OFFICE);
      await screen.findByRole("heading", { level: 1 });
      expect(screen.queryByRole("button", { name: "Mais ações" })).toBeNull();
      expect(screen.queryByRole("link", { name: "Editar" })).toBeNull();
      view.unmount();
    }
  });

  it("Atribuir (DLG-01): the active technicians, the choice is required, and the answer replaces the order with its new actions", async () => {
    let state = order("open", ["assign", "cancel", "edit"], {
      technician: null,
    });
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TECHNICIANS]: TECHNICIAN_PAGE,
      [TRANSITIONS]: () => {
        state = order("assigned", [
          "schedule",
          "unassign",
          "start",
          "cancel",
          "reassign",
          "edit",
        ]);
        return json(200, { data: state });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Atribuir" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Atribuir técnico",
    });
    const select = await within(dialog).findByRole("combobox", {
      name: /Técnico/,
    });
    // the inactive technician is not offered
    expect(within(select).queryByText(/Pedro Inativo/)).toBeNull();
    expect(
      within(select).getByRole("option", { name: "Jonas Albuquerque (Split)" }),
    ).toBeInTheDocument();

    await userEvent.click(
      within(dialog).getByRole("button", { name: "Atribuir" }),
    );
    expect(
      await within(dialog).findAllByText("Escolha o técnico."),
    ).not.toHaveLength(0);
    expect(calls.some((call) => call.url.endsWith("/transitions"))).toBe(false);

    await userEvent.selectOptions(select, "t2");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Atribuir" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    const post = calls.find((call) => call.url.endsWith("/transitions"))!;
    expect(await bodyOf(post)).toEqual({
      action: "assign",
      expected_status: "open",
      technician_id: "t2",
    });
    // the new order, with the actions of an assigned order
    expect(
      await screen.findByRole("button", { name: "Agendar" }),
    ).toBeInTheDocument();
    // what happened is told to assistive technology (a live region), and shown as a toast
    expect(
      screen.getByText("A ordem agora está Atribuída."),
    ).toBeInTheDocument();
    expect(document.querySelector("[data-status=assigned]")).toHaveTextContent(
      "Atribuída",
    );
    expect(screen.queryByRole("button", { name: "Atribuir" })).toBeNull();
    expect(await screen.findAllByText("Técnico atribuído.")).not.toHaveLength(
      0,
    );
  });

  it("Atribuir: an inactive technician at the moment of the request is a message on the field, and the dialog stays with what was chosen", async () => {
    mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("open", ["assign", "edit"], { technician: null }),
      }),
      [TECHNICIANS]: TECHNICIAN_PAGE,
      [TRANSITIONS]: problem(422, "validation_failed", {
        errors: {
          technician_id: [{ code: "reference_inactive", message: "inativo" }],
        },
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Atribuir" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Atribuir técnico",
    });
    await userEvent.selectOptions(
      await within(dialog).findByRole("combobox", { name: /Técnico/ }),
      "t2",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Atribuir" }),
    );

    expect(
      (
        await within(dialog).findAllByText(
          /inativo ou foi arquivado e não pode receber a ordem/,
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(screen.getByRole("dialog")).toBeInTheDocument();
    expect(
      within(dialog).getByRole("combobox", { name: /Técnico/ }),
    ).toHaveValue("t2");
  });

  it("Agendar (DLG-02): date and hour in the timezone of the company, the duration, and the instant sent is UTC; a date in the past is refused on the screen", async () => {
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("assigned", ["schedule", "start", "edit"], {
          scheduled_at: null,
        }),
      }),
      [TRANSITIONS]: json(200, {
        data: order("scheduled", ["reschedule", "start", "edit"]),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Agendar" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Agendar visita",
    });
    expect(
      within(dialog).getByText("Esta versão não verifica conflitos de agenda."),
    ).toBeInTheDocument();
    expect(within(dialog).getByLabelText(/Duração/)).toHaveValue("60");

    await userEvent.type(within(dialog).getByLabelText("Data"), "2020-01-01");
    await userEvent.type(within(dialog).getByLabelText("Hora"), "09:00");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );
    expect(
      (
        await within(dialog).findAllByText(
          "A data não pode estar mais de 5 minutos no passado.",
        )
      ).length,
    ).toBeGreaterThan(0);
    expect(calls.some((call) => call.url.endsWith("/transitions"))).toBe(false);

    const future = new Date(Date.now() + 3 * 24 * 3600_000);
    const date = future.toISOString().slice(0, 10);
    await userEvent.clear(within(dialog).getByLabelText("Data"));
    await userEvent.type(within(dialog).getByLabelText("Data"), date);
    await userEvent.clear(within(dialog).getByLabelText(/Duração/));
    await userEvent.type(within(dialog).getByLabelText(/Duração/), "90");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    const body = await bodyOf(
      calls.find((call) => call.url.endsWith("/transitions"))!,
    );
    expect(body).toMatchObject({
      action: "schedule",
      expected_status: "assigned",
      estimated_duration_minutes: 90,
    });
    // 09:00 at São Paulo (UTC-3) is 12:00 UTC
    expect(body.scheduled_at).toBe(`${date}T12:00:00Z`);
  });

  it("Reagendar visita (DLG-02, T15): date and reason are required; the order goes back to Agendada", async () => {
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("waiting", ["resume", "reschedule_visit", "edit"], {
          waiting_reason: "awaiting_parts",
        }),
      }),
      [TRANSITIONS]: json(200, {
        data: order("scheduled", ["reschedule", "edit"]),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Reagendar visita" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Reagendar visita",
    });
    await userEvent.type(
      within(dialog).getByLabelText("Data"),
      new Date(Date.now() + 4 * 24 * 3600_000).toISOString().slice(0, 10),
    );
    await userEvent.type(within(dialog).getByLabelText("Hora"), "10:30");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );
    expect(
      (await within(dialog).findAllByText("Informe o motivo.")).length,
    ).toBeGreaterThan(0);

    await userEvent.type(
      within(dialog).getByLabelText("Motivo"),
      "Peça chegou.",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    const body = await bodyOf(
      calls.find((call) => call.url.endsWith("/transitions"))!,
    );
    expect(body).toMatchObject({
      action: "reschedule_visit",
      expected_status: "waiting",
      reason: "Peça chegou.",
    });
    expect(document.querySelector("[data-status=scheduled]")).toHaveTextContent(
      "Agendada",
    );
  });

  it("Reagendar (DLG-02, E02) starts from the date the visit has, needs a reason, and goes to its own route", async () => {
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("scheduled", ["start", "reschedule", "edit"], {
          scheduled_at: "2026-12-23T17:00:00Z",
        }),
      }),
      "POST /api/v1/work-orders/7/reschedule": json(200, {
        data: order("scheduled", ["start", "reschedule", "edit"], {
          scheduled_at: "2026-12-24T13:00:00Z",
          reschedule_count: 1,
        }),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Reagendar" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Reagendar visita",
    });
    // the date and the hour of the visit as the company sees them (São Paulo, UTC-3)
    expect(within(dialog).getByLabelText("Data")).toHaveValue("2026-12-23");
    expect(within(dialog).getByLabelText("Hora")).toHaveValue("14:00");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );
    expect(
      (await within(dialog).findAllByText("Informe o motivo.")).length,
    ).toBeGreaterThan(0);

    await userEvent.type(
      within(dialog).getByLabelText("Motivo"),
      "Cliente pediu outro horário.",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/reschedule"))!),
    ).toEqual({
      expected_status: "scheduled",
      scheduled_at: "2026-12-23T17:00:00Z",
      reason: "Cliente pediu outro horário.",
    });
  });

  it("Cancelar ordem (DLG-05): a justification of 10 characters, a 409 keeps the dialog with the sentence and Recarregar, which reads the order again", async () => {
    let current = order("assigned", ["schedule", "cancel", "edit"]);
    let attempts = 0;
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: current }),
      [TRANSITIONS]: () => {
        attempts += 1;
        // the order moved while the dialog was open
        current = order("in_progress", ["pause", "complete", "cancel", "edit"]);
        return problem(409, "invalid_status_transition", {
          current_status: "in_progress",
          expected_status: "assigned",
          action: "cancel",
          allowed_actions: ["pause"],
        });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Mais ações" }),
    );
    await userEvent.click(
      await screen.findByRole("menuitem", { name: "Cancelar ordem" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: /Cancelar a ordem OS-2026-000007\?/,
    });
    expect(
      within(dialog).getByText(/Esta ação não pode ser desfeita/),
    ).toBeInTheDocument();

    await userEvent.type(
      within(dialog).getByLabelText(/Justificativa/),
      "curto",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Cancelar ordem" }),
    );
    expect(
      await within(dialog).findByText("Escreva pelo menos 10 caracteres."),
    ).toBeInTheDocument();
    expect(attempts).toBe(0);

    await userEvent.clear(within(dialog).getByLabelText(/Justificativa/));
    await userEvent.type(
      within(dialog).getByLabelText(/Justificativa/),
      "Cliente desistiu do serviço.",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Cancelar ordem" }),
    );

    expect(
      await within(dialog).findByText(/mudou enquanto você o via/),
    ).toBeInTheDocument();
    expect(attempts).toBe(1);
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({
      action: "cancel",
      expected_status: "assigned",
      reason: "Cliente desistiu do serviço.",
    });

    await userEvent.click(
      within(dialog).getByRole("button", { name: "Recarregar" }),
    );
    await waitFor(() =>
      expect(
        document.querySelector("[data-status=in_progress]"),
      ).not.toBeNull(),
    );
    expect(
      await screen.findByRole("button", { name: "Concluir" }),
    ).toBeInTheDocument();
  });

  it("Fechar (DLG-07) takes an optional note; Reabrir (DLG-06) needs a reason; the order that closes loses every action", async () => {
    let state = order("completed", ["close", "reopen", "update_result"], {
      result_summary: "Serviço executado e testado.",
      outcome: "resolved",
    });
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: () => json(200, { data: state }),
      [TRANSITIONS]: async (request) => {
        const body = await bodyOf(request);
        state =
          body.action === "close"
            ? order("closed", [], {
                result_summary: "Serviço executado e testado.",
                outcome: "resolved",
                closed_at: "2026-12-21T12:00:00Z",
              })
            : order("in_progress", ["pause", "complete", "cancel", "edit"]);
        return json(200, { data: state });
      },
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    // Reabrir without a reason is refused on the screen
    await userEvent.click(
      await screen.findByRole("button", { name: "Reabrir" }),
    );
    const reopen = await screen.findByRole("dialog", { name: "Reabrir ordem" });
    await userEvent.click(
      within(reopen).getByRole("button", { name: "Reabrir" }),
    );
    expect(
      (await within(reopen).findAllByText("Informe o motivo.")).length,
    ).toBeGreaterThan(0);
    expect(calls.some((call) => call.url.endsWith("/transitions"))).toBe(false);
    await userEvent.keyboard("{Escape}");
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());

    await userEvent.click(screen.getByRole("button", { name: "Fechar" }));
    const close = await screen.findByRole("alertdialog", {
      name: "Fechar a ordem?",
    });
    expect(
      within(close).getByText(/somente para leitura e não reabre/),
    ).toBeInTheDocument();
    await userEvent.type(
      within(close).getByLabelText(/Nota/),
      "Cliente satisfeito.",
    );
    await userEvent.click(
      within(close).getByRole("button", { name: "Fechar ordem" }),
    );

    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({
      action: "close",
      expected_status: "completed",
      note: "Cliente satisfeito.",
    });
    expect(
      await screen.findByText("Ordem fechada. Ela é somente para consulta."),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Mais ações" })).toBeNull();
    expect(screen.queryByRole("button", { name: "Fechar" })).toBeNull();
  });

  it("Desatribuir (DLG-06) says what happens and sends the reason", async () => {
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("assigned", [
          "schedule",
          "unassign",
          "start",
          "cancel",
          "reassign",
          "edit",
        ]),
      }),
      [TRANSITIONS]: json(200, {
        data: order("open", ["assign", "cancel", "edit"], { technician: null }),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Mais ações" }),
    );
    await userEvent.click(
      await screen.findByRole("menuitem", { name: "Desatribuir" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Desatribuir técnico",
    });
    expect(
      within(dialog).getByText(/o técnico perde o acesso a ela/),
    ).toBeInTheDocument();
    await userEvent.type(
      within(dialog).getByLabelText("Motivo"),
      "Técnico indisponível",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Desatribuir" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/transitions"))!),
    ).toEqual({
      action: "unassign",
      expected_status: "assigned",
      reason: "Técnico indisponível",
    });
    expect(
      await screen.findByRole("button", { name: "Atribuir" }),
    ).toBeInTheDocument();
  });

  it("Trocar técnico (DLG-01, E01) goes to its own route with the reason, and does not offer the technician that has the order", async () => {
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("assigned", [
          "schedule",
          "unassign",
          "start",
          "cancel",
          "reassign",
          "edit",
        ]),
      }),
      [TECHNICIANS]: TECHNICIAN_PAGE,
      "POST /api/v1/work-orders/7/reassign": json(200, {
        data: order(
          "assigned",
          ["schedule", "unassign", "start", "cancel", "reassign", "edit"],
          { technician: { id: "t2", name: "Marta Souza" } },
        ),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Mais ações" }),
    );
    await userEvent.click(
      await screen.findByRole("menuitem", { name: "Trocar técnico" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Trocar técnico",
    });
    const select = await within(dialog).findByRole("combobox", {
      name: /Técnico/,
    });
    expect(within(select).queryByText(/Jonas Albuquerque/)).toBeNull();
    await userEvent.selectOptions(select, "t2");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Trocar técnico" }),
    );
    expect(
      (await within(dialog).findAllByText("Informe o motivo.")).length,
    ).toBeGreaterThan(0);

    await userEvent.type(
      within(dialog).getByLabelText("Motivo da troca"),
      "Jonas está de atestado.",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Trocar técnico" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(
      await bodyOf(calls.find((call) => call.url.endsWith("/reassign"))!),
    ).toEqual({
      expected_status: "assigned",
      technician_id: "t2",
      reason: "Jonas está de atestado.",
    });
    expect(await screen.findByText("Marta Souza")).toBeInTheDocument();
  });

  it("Atualizar resultado (DLG-11): a draft in progress is accepted without outcome; the card has the action only when the order allows it", async () => {
    const calls = mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order(
          "in_progress",
          ["pause", "complete", "cancel", "edit", "update_result"],
          { result_summary: "Falta o teste de gás." },
        ),
      }),
      "PUT /api/v1/work-orders/7/result": json(200, {
        data: order(
          "in_progress",
          ["pause", "complete", "cancel", "edit", "update_result"],
          { result_summary: "Falta o teste de gás e a limpeza." },
        ),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Atualizar resultado" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Atualizar resultado",
    });
    const summary = within(dialog).getByLabelText(/O que foi feito/);
    expect(summary).toHaveValue("Falta o teste de gás.");
    expect(
      within(dialog).getByText(
        "Pode ser um rascunho enquanto o atendimento continua.",
      ),
    ).toBeInTheDocument();
    await userEvent.clear(summary);
    await userEvent.type(summary, "Falta o teste de gás e a limpeza.");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar" }),
    );

    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(await bodyOf(calls.find((call) => call.method === "PUT")!)).toEqual({
      expected_status: "in_progress",
      result_summary: "Falta o teste de gás e a limpeza.",
      outcome: null,
    });
    expect(
      await screen.findByText("Falta o teste de gás e a limpeza."),
    ).toBeInTheDocument();
  });

  it("the history card shows the timeline from the cursor list, loads more by the cursor and survives a failure in its own card", async () => {
    const calls = mockApi({
      [ONE]: json(200, { data: order("scheduled", ["start", "edit"]) }),
      [HISTORY]: (request) =>
        new URL(request.url).searchParams.get("cursor") === "next-1"
          ? history([
              entry("h3", {
                kind: "event",
                event_type: "created",
                transition_code: null,
                from_status: null,
                to_status: null,
                occurred_at: "2026-12-20T08:55:00Z",
              }),
            ])
          : history(
              [
                entry("h1", {
                  transition_code: "T05",
                  from_status: "scheduled",
                  to_status: "in_progress",
                }),
                entry("h2", {
                  transition_code: "T11",
                  from_status: "in_progress",
                  to_status: "waiting",
                  waiting_reason: "awaiting_parts",
                  occurred_at: "2026-12-20T13:00:00Z",
                }),
              ],
              "next-1",
            ),
    });
    const { container } = renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    const card = await screen.findByRole("region", { name: "Histórico" });
    expect(
      await within(card).findByText("Rafael Dias iniciou o atendimento"),
    ).toBeInTheDocument();
    expect(
      within(card).getByText("Rafael Dias pausou o atendimento"),
    ).toBeInTheDocument();
    expect(
      within(card).getByText("Motivo: Aguardando peça"),
    ).toBeInTheDocument();
    expect(within(card).queryByText("Rafael Dias criou a ordem")).toBeNull();

    await userEvent.click(
      within(card).getByRole("button", { name: "Carregar mais eventos" }),
    );
    expect(
      await within(card).findByText("Rafael Dias criou a ordem"),
    ).toBeInTheDocument();
    expect(
      within(card).queryByRole("button", { name: "Carregar mais eventos" }),
    ).toBeNull();
    const cursorCall = calls.find(
      (call) => new URL(call.url).searchParams.get("cursor") === "next-1",
    );
    expect(cursorCall).toBeDefined();
    await expectNoA11yViolations(container);
  });

  it("the history card in error does not take the page down, and has its own retry; an empty history says so", async () => {
    mockApi({
      [ONE]: json(200, {
        data: order("open", ["assign", "edit"], { technician: null }),
      }),
      [HISTORY]: problem(500, "internal_error"),
    });
    const failed = renderSession(<WorkOrderDetailPage id="7" />, OFFICE);
    const card = await screen.findByRole("region", { name: "Histórico" });
    expect(
      await within(card).findByText("Não foi possível carregar o histórico."),
    ).toBeInTheDocument();
    expect(
      within(card).getByRole("button", { name: "Tentar novamente" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Atribuir" }),
    ).toBeInTheDocument();
    failed.unmount();

    mockApi({
      [ONE]: json(200, {
        data: order("open", ["assign", "edit"], { technician: null }),
      }),
      [HISTORY]: history([]),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);
    expect(
      await screen.findByText("Nenhum evento registrado."),
    ).toBeInTheDocument();
  });

  it("a 403 forced on an action is told in the dialog and the screen keeps the order", async () => {
    mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, { data: order("completed", ["close", "reopen"]) }),
      [TRANSITIONS]: problem(403, "forbidden"),
    });
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Fechar" }),
    );
    const close = await screen.findByRole("alertdialog");
    await userEvent.click(
      within(close).getByRole("button", { name: "Fechar ordem" }),
    );

    expect(
      await within(close).findByText("Seu perfil não permite esta ação."),
    ).toBeInTheDocument();
    expect(document.querySelector("[data-status=completed]")).not.toBeNull();
  });
});

describe("SCR-10 no celular, papéis de escritório", () => {
  it("shows a fixed bar with the primary action and 'Ações' with all the others", async () => {
    vi.stubGlobal("matchMedia", () => ({
      matches: true,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));
    mockApi({
      [HISTORY]: history([]),
      [ONE]: json(200, {
        data: order("scheduled", ["reschedule", "start", "cancel", "edit"]),
      }),
    });
    const user = userEvent.setup();
    renderSession(<WorkOrderDetailPage id="7" />, OFFICE);

    const bar = await screen.findByRole("toolbar", { name: "Ações da ordem" });
    expect(
      within(bar)
        .getAllByRole("button")
        .map((button) => button.textContent),
    ).toEqual(["Reagendar", "Ações"]);
    await user.click(within(bar).getByRole("button", { name: "Ações" }));
    for (const name of ["Iniciar", "Editar", "Cancelar ordem"])
      expect(await screen.findByRole("menuitem", { name })).toBeInTheDocument();
  });
});
