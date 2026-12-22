import type { Metadata } from "next";

import { TechnicianDetailPage } from "@/features/workforce";

export const metadata: Metadata = { title: "Técnico" };

export default async function Technician({
  params,
}: PageProps<"/technicians/[id]">) {
  const { id } = await params;
  return <TechnicianDetailPage id={id} />;
}
