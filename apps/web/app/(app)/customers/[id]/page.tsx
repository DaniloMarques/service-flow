import type { Metadata } from "next";

import { CustomerDetailPage } from "@/features/customers";

export const metadata: Metadata = { title: "Cliente" };

export default async function Customer({
  params,
}: PageProps<"/customers/[id]">) {
  const { id } = await params;
  return <CustomerDetailPage id={id} />;
}
