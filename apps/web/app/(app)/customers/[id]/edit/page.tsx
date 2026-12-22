import type { Metadata } from "next";

import { CustomerFormPage } from "@/features/customers";

export const metadata: Metadata = { title: "Editar cliente" };

export default async function EditCustomer({
  params,
}: PageProps<"/customers/[id]/edit">) {
  const { id } = await params;
  return <CustomerFormPage id={id} />;
}
