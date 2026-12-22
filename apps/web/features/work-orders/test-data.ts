import { json } from "@/test/fixtures";

// Fictitious answers of the work order operations, as the API writes them (openapi.yaml: WorkOrderSummary, WorkOrder, BoardColumn).

export function summary(id: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    number: `OS-2026-${id.replace(/\D/g, "").padStart(6, "0")}`,
    status: "scheduled",
    priority: "normal",
    customer: { id: "c1", name: "Condomínio Aurora", type: "company" },
    service: { id: "s1", name: "Limpeza de ar-condicionado" },
    technician: { id: "t1", name: "Jonas Albuquerque" },
    address: {
      street: "Rua das Flores",
      number: "10",
      district: "Centro",
      city: "São Paulo",
      state: "SP",
    },
    scheduled_at: "2026-12-23T17:00:00Z",
    estimated_duration_minutes: 60,
    due_at: "2026-12-30T21:00:00Z",
    is_overdue: false,
    completed_late: null,
    waiting_reason: null,
    status_changed_at: "2026-12-20T09:05:00Z",
    created_at: "2026-12-20T08:55:00Z",
    allowed_actions: ["edit"],
    ...extra,
  };
}

export function detail(id: string, extra: Record<string, unknown> = {}) {
  return {
    ...summary(id),
    customer: {
      id: "c1",
      name: "Condomínio Aurora",
      type: "company",
      phone: "5511988887777",
    },
    service: {
      id: "s1",
      name: "Limpeza de ar-condicionado",
      description: "Higienização completa do split.",
      instructions: "Levar bomba de lavagem e aspirador.",
    },
    address: {
      street: "Rua das Flores",
      number: "10",
      district: "Centro",
      city: "São Paulo",
      state: "SP",
      id: "a1",
      label: "Sede",
      complement: null,
      postal_code: "01001000",
      country: "BR",
      access_notes: "Acesso pela portaria B.",
    },
    description: "Split da portaria não gela.",
    source: "staff",
    contact: {
      id: "k1",
      name: "Helena Prado",
      role_title: "Síndica",
      phone: "5511977776666",
      email: "helena@aurora.example.test",
    },
    asset: {
      id: "e1",
      asset_type: "Split",
      brand: "Marca X",
      model: "Modelo Y",
      serial_number: "SN-123",
    },
    waiting_note: null,
    result_summary: null,
    outcome: null,
    first_started_at: null,
    completed_at: null,
    closed_at: null,
    cancelled_at: null,
    cancellation_reason: null,
    created_by: { id: "u1", name: "Rafael Dias" },
    closed_by: null,
    cancelled_by: null,
    reopen_count: 0,
    reschedule_count: 0,
    counts: { comments: 0, attachments: 0, materials: 0 },
    ...extra,
  };
}

export function page(items: unknown[], total = items.length) {
  return json(200, {
    data: items,
    meta: {
      page: 1,
      per_page: 25,
      total,
      last_page: Math.max(1, Math.ceil(total / 25)),
      from: items.length ? 1 : null,
      to: items.length || null,
    },
    links: { first: "", last: "", prev: null, next: null },
  });
}

/** A row of the timeline of an order, as `GET /work-orders/{id}/history` writes it (HistoryEntry). */
export function entry(id: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    kind: "status_change",
    event_type: "status_changed",
    occurred_at: "2026-12-20T12:05:00Z",
    actor: { id: "u1", name: "Rafael Dias", type: "user" },
    transition_code: "T05",
    from_status: "assigned",
    to_status: "in_progress",
    reason: null,
    note: null,
    waiting_reason: null,
    outcome: null,
    changes: null,
    request_id: "req-1",
    ...extra,
  };
}

/** A page of the cursor list of the timeline. */
export function history(items: unknown[], next: string | null = null) {
  return json(200, {
    data: items,
    meta: {
      limit: 25,
      has_more: next !== null,
      next_cursor: next,
      prev_cursor: null,
    },
  });
}

/** A comment as `GET /work-orders/{id}/comments` writes it (WorkOrderComment). */
export function comment(id: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    body: "Portaria avisada.",
    visibility: "internal",
    author: { id: "u2", name: "Rafael Dias", role_key: "dispatcher" },
    created_at: "2026-12-20T12:10:00Z",
    ...extra,
  };
}

/** A page of the cursor list of comments. */
export function comments(items: unknown[], next: string | null = null) {
  return json(200, {
    data: items,
    meta: {
      limit: 25,
      has_more: next !== null,
      next_cursor: next,
      prev_cursor: null,
    },
  });
}

/** An attachment as the list writes it (Attachment). */
export function attachment(id: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    original_filename: "foto1.jpg",
    content_type: "image/jpeg",
    size_bytes: 2048000,
    status: "available",
    stage: "available",
    rejection_reason: null,
    visibility: "internal",
    uploaded_by: { id: "u2", name: "Rafael Dias" },
    created_at: "2026-12-20T12:10:00Z",
    ...extra,
  };
}

/** The bounded list of the attachments of an order (no cursor, no pages: 30 at most). */
export function attachments(items: unknown[]) {
  return json(200, {
    data: items,
    meta: {
      page: 1,
      per_page: 100,
      total: items.length,
      last_page: 1,
      from: items.length ? 1 : null,
      to: items.length || null,
    },
    links: { first: "", last: "", prev: null, next: null },
  });
}

/** A material as the list writes it (Material); the cost fields only when given. */
export function material(id: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    description: "Gás R410A",
    quantity: "0.500",
    unit: "kg",
    created_by: { id: "u2", name: "Rafael Dias" },
    created_at: "2026-12-20T12:10:00Z",
    updated_at: "2026-12-20T12:10:00Z",
    ...extra,
  };
}
