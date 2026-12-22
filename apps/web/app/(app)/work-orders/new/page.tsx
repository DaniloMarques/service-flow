import type { Metadata } from "next";

import { WorkOrderFormPage } from "@/features/work-orders";

export const metadata: Metadata = { title: "Nova ordem" };

export default function NewWorkOrder() {
  return <WorkOrderFormPage />;
}
