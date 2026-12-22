import { api, fetchCursorPage } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

import type { WorkOrder } from "./api";

export type TransitionBody = Schemas["TransitionRequest"];
export type TransitionAction = TransitionBody["action"];
export type ActionName = Schemas["WorkOrderActionName"];
export type HistoryEntry = Schemas["HistoryEntry"];
export type WaitingReason = Schemas["WaitingReason"];
export type Outcome = Schemas["WorkOrderOutcome"];

/** `POST /work-orders/{id}/transitions` (T01 to T18): the action and the status the person saw, so a change under their feet is a 409 (BR-WO-32). */
export async function transitionOrder(
  id: string,
  body: TransitionBody,
): Promise<WorkOrder> {
  const { data } = await api.post("/work-orders/{work_order_id}/transitions", {
    path: { work_order_id: id },
    body,
  });
  return data.data;
}

/** E01: another technician, the status and the visit stay. */
export async function reassignOrder(
  id: string,
  body: Schemas["ReassignRequest"],
): Promise<WorkOrder> {
  const { data } = await api.post("/work-orders/{work_order_id}/reassign", {
    path: { work_order_id: id },
    body,
  });
  return data.data;
}

/** E02: a new date for a visit that is already scheduled. */
export async function rescheduleOrder(
  id: string,
  body: Schemas["RescheduleRequest"],
): Promise<WorkOrder> {
  const { data } = await api.post("/work-orders/{work_order_id}/reschedule", {
    path: { work_order_id: id },
    body,
  });
  return data.data;
}

/** E04: the result of the visit (a draft while the work goes on, whole when it is completed). */
export async function saveResult(
  id: string,
  body: Schemas["UpdateResultRequest"],
): Promise<WorkOrder> {
  const { data } = await api.put("/work-orders/{work_order_id}/result", {
    path: { work_order_id: id },
    body,
  });
  return data.data;
}

export const HISTORY_PAGE = 25;

/** The timeline of the order, newest first, by cursor (US-WO-33). */
export async function listHistory(
  id: string,
  cursor: string | null,
): Promise<{ items: HistoryEntry[]; nextCursor: string | null }> {
  const { items, meta } = await fetchCursorPage(
    "/work-orders/{work_order_id}/history",
    {
      path: { work_order_id: id },
      query: { limit: HISTORY_PAGE, ...(cursor ? { cursor } : {}) },
    },
  );
  return { items, nextCursor: meta.next_cursor ?? null };
}
