import type { Metadata } from "next";

import { MyWorkPage } from "@/features/work-orders";

export const metadata: Metadata = { title: "Minhas ordens" };

export default function MyWork() {
  return <MyWorkPage />;
}
