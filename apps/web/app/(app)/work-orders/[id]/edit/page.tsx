import type { Metadata } from "next";

import { WorkOrderFormPage } from "@/features/work-orders";

export const metadata: Metadata = { title: "Editar ordem" };

export default async function EditWorkOrder({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <WorkOrderFormPage id={id} />;
}
