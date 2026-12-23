import { describe, expect, it } from "vitest";

import { entry } from "./test-data";
import { buildTimeline } from "./timeline";
import type { HistoryEntry } from "./workflow-api";

const ZONE = "America/Sao_Paulo";
const as = (rows: unknown[]) => rows as HistoryEntry[];

describe("a linha do tempo da ordem (US-WO-33)", () => {
  it("says the name of the technician: who was assigned, and from whom to whom when it was changed", () => {
    const event = { kind: "event", transition_code: null, to_status: null };
    const lines = buildTimeline(
      as([
        entry("e2", {
          ...event,
          event_type: "reassigned",
          occurred_at: "2026-12-20T13:00:00Z",
          changes: {
            technician_id: {
              old: "t1",
              new: "t2",
              old_name: "Jonas Albuquerque",
              new_name: "Marta Souza",
            },
          },
        }),
        entry("h1", {
          transition_code: "T01",
          from_status: "open",
          to_status: "assigned",
        }),
        entry("e1", {
          ...event,
          event_type: "assigned",
          changes: {
            technician_id: {
              old: null,
              new: "t1",
              old_name: null,
              new_name: "Jonas Albuquerque",
            },
          },
        }),
      ]),
      ZONE,
    );

    expect(lines.map((line) => line.text)).toEqual([
      "Rafael Dias trocou o técnico da ordem",
      "Rafael Dias atribuiu a ordem a Jonas Albuquerque",
    ]);
    expect(lines[0].details).toContain(
      "Técnico: Jonas Albuquerque → Marta Souza",
    );
  });

  it("a transition is one line: who, what, from and to, the reason and the outcome", () => {
    const [line] = buildTimeline(
      as([
        entry("h1", {
          transition_code: "T12",
          from_status: "in_progress",
          to_status: "completed",
          outcome: "resolved",
        }),
      ]),
      ZONE,
    );

    expect(line.text).toBe("Rafael Dias concluiu o atendimento");
    expect(line.details).toEqual([
      "Em execução → Concluída",
      "Resultado: Resolvido",
    ]);
    expect(line.at).toBe("2026-12-20T12:05:00Z");
  });

  it("the companion events of a transition are folded into its line: the date of the visit goes into the sentence and the reason into the details", () => {
    const lines = buildTimeline(
      as([
        entry("h1", {
          transition_code: "T03",
          from_status: "assigned",
          to_status: "scheduled",
        }),
        entry("e1", {
          kind: "event",
          event_type: "scheduled",
          transition_code: null,
          from_status: null,
          to_status: null,
          changes: {
            scheduled_at: { old: null, new: "2026-12-23T17:00:00Z" },
          },
        }),
      ]),
      ZONE,
    );

    expect(lines).toHaveLength(1);
    expect(lines[0].text).toBe(
      "Rafael Dias agendou a visita para 23/12 às 14:00",
    );
  });

  it("T09 folds both events and keeps the reason", () => {
    const lines = buildTimeline(
      as([
        entry("h1", {
          transition_code: "T09",
          from_status: "scheduled",
          to_status: "open",
        }),
        entry("e1", {
          kind: "event",
          event_type: "unscheduled",
          transition_code: null,
          reason: "Mudança de equipe.",
        }),
        entry("e2", {
          kind: "event",
          event_type: "unassigned",
          transition_code: null,
          reason: "Mudança de equipe.",
        }),
      ]),
      ZONE,
    );

    expect(lines).toHaveLength(1);
    expect(lines[0].details).toContain("Motivo: Mudança de equipe.");
  });

  it("a pause shows the reason of the wait and the note; a cancellation shows its justification", () => {
    const [pause, cancel] = buildTimeline(
      as([
        entry("h1", {
          transition_code: "T11",
          from_status: "in_progress",
          to_status: "waiting",
          waiting_reason: "awaiting_parts",
          note: "Capacitor encomendado.",
        }),
        entry("h2", {
          transition_code: "T06",
          from_status: "assigned",
          to_status: "cancelled",
          reason: "Cliente desistiu do serviço.",
          occurred_at: "2026-12-19T12:00:00Z",
        }),
      ]),
      ZONE,
    );

    expect(pause.text).toBe("Rafael Dias pausou o atendimento");
    expect(pause.details).toEqual([
      "Em execução → Aguardando",
      "Motivo: Aguardando peça",
      "Observação: Capacitor encomendado.",
    ]);
    expect(cancel.text).toBe("Rafael Dias cancelou a ordem");
    expect(cancel.details).toEqual([
      "Atribuída → Cancelada",
      "Motivo: Cliente desistiu do serviço.",
    ]);
  });

  it("events that are not a transition are lines of their own, with the change when it fits in a line", () => {
    const lines = buildTimeline(
      as([
        entry("e1", {
          kind: "event",
          event_type: "priority_changed",
          transition_code: null,
          from_status: null,
          to_status: null,
          changes: { priority: { old: "normal", new: "urgent" } },
        }),
        entry("e2", {
          kind: "event",
          event_type: "reassigned",
          transition_code: null,
          reason: "Jonas está de atestado.",
          changes: { technician_id: { old: "t1", new: "t2" } },
          occurred_at: "2026-12-20T11:00:00Z",
        }),
        entry("e3", {
          kind: "event",
          event_type: "rescheduled",
          transition_code: null,
          changes: {
            scheduled_at: {
              old: "2026-12-23T17:00:00Z",
              new: "2026-12-24T13:00:00Z",
            },
          },
          occurred_at: "2026-12-20T10:00:00Z",
        }),
        entry("e4", {
          kind: "event",
          event_type: "created",
          transition_code: null,
          occurred_at: "2026-12-20T08:55:00Z",
          changes: { status: { old: null, new: "open" } },
        }),
      ]),
      ZONE,
    );

    expect(lines.map((line) => line.text)).toEqual([
      "Rafael Dias mudou a prioridade",
      "Rafael Dias trocou o técnico da ordem",
      "Rafael Dias reagendou a visita",
      "Rafael Dias criou a ordem",
    ]);
    expect(lines[0].details).toEqual(["Prioridade: Normal → Urgente"]);
    // the ids of the technicians are not drawn: only the reason
    expect(lines[1].details).toEqual(["Motivo: Jonas está de atestado."]);
    expect(lines[2].details).toEqual([
      "Visita: 23/12 às 14:00 → 24/12 às 10:00",
    ]);
  });

  it("an event whose transition is on another page stays as a line of its own, and an entry without an actor is the system", () => {
    const lines = buildTimeline(
      as([
        entry("e1", {
          kind: "event",
          event_type: "assigned",
          transition_code: null,
          actor: null,
        }),
      ]),
      ZONE,
    );

    expect(lines).toHaveLength(1);
    expect(lines[0].text).toBe("O sistema atribuiu a ordem a um técnico");
  });

  it("a financial change that the API left out leaves the event with no details", () => {
    const [line] = buildTimeline(
      as([
        entry("e1", {
          kind: "event",
          event_type: "material_updated",
          transition_code: null,
          from_status: null,
          to_status: null,
          changes: null,
        }),
      ]),
      ZONE,
    );

    expect(line.text).toBe("Rafael Dias alterou um material");
    expect(line.details).toEqual([]);
  });
});
