import type { Metadata } from "next";

import { WorkOrderDetailPage } from "@/features/work-orders";

export const metadata: Metadata = { title: "Ordem" };

export default async function WorkOrder({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <WorkOrderDetailPage id={id} />;
}
