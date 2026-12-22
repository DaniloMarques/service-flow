import type { Metadata } from "next";

import { WorkOrdersPage } from "@/features/work-orders";

export const metadata: Metadata = { title: "Ordens" };

export default function WorkOrders() {
  return <WorkOrdersPage />;
}
