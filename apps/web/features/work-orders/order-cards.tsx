"use client";

import type { WorkOrder } from "./api";
import { AttachmentsCard } from "./attachments-card";
import { CommentsCard } from "./comments-card";
import { MaterialsCard } from "./materials-card";

/** The three cards of SCR-10 (and SCR-13): comments, attachments and materials. Each one reads its own list, so a failure in one does not take the others down. */
export function OrderCards({
  order,
  field,
}: {
  order: WorkOrder;
  field: boolean;
}) {
  return (
    <>
      <CommentsCard order={order} large={field} />
      <AttachmentsCard order={order} large={field} />
      <MaterialsCard order={order} large={field} />
    </>
  );
}
