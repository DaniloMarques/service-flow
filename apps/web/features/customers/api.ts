import { api, fetchPage } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type CustomerSummary = Schemas["CustomerSummary"];
export type CustomerDetail = Schemas["CustomerDetail"];
export type CustomerContact = Schemas["CustomerContact"];
export type CustomerAddress = Schemas["CustomerAddress"];
export type CustomerAsset = Schemas["CustomerAsset"];

export const listCustomers = (query: Record<string, string | number>) =>
  fetchPage("/customers", { query });

/** The exact search by CPF or CNPJ: the document goes in the body, never in the URL (BR-CUS-04). */
export async function searchByDocument(
  document: string,
): Promise<CustomerSummary[]> {
  const { data } = await api.post("/customers/search", { body: { document } });
  return data.data;
}

export async function getCustomer(id: string): Promise<CustomerDetail> {
  const { data } = await api.get("/customers/{customer_id}", {
    path: { customer_id: id },
  });
  return data.data;
}

export async function createCustomer(
  body: Schemas["CreateCustomerRequest"],
  idempotencyKey: string,
): Promise<CustomerDetail> {
  const { data } = await api.post("/customers", { body, idempotencyKey });
  return data.data;
}

export async function updateCustomer(
  id: string,
  body: Schemas["UpdateCustomerRequest"],
): Promise<CustomerDetail> {
  const { data } = await api.patch("/customers/{customer_id}", {
    path: { customer_id: id },
    body,
  });
  return data.data;
}

export async function archiveCustomer(id: string): Promise<void> {
  await api.post("/customers/{customer_id}/archive", {
    path: { customer_id: id },
  });
}

export async function revealDocument(
  id: string,
): Promise<{ document: string; document_formatted: string }> {
  const { data } = await api.post("/customers/{customer_id}/document/reveal", {
    path: { customer_id: id },
  });
  return data.data;
}

export async function saveContact(
  customerId: string,
  contactId: string | null,
  body: Schemas["CreateContactRequest"],
): Promise<CustomerContact> {
  if (contactId === null) {
    const { data } = await api.post("/customers/{customer_id}/contacts", {
      path: { customer_id: customerId },
      body,
    });
    return data.data;
  }
  const { data } = await api.patch(
    "/customers/{customer_id}/contacts/{contact_id}",
    { path: { customer_id: customerId, contact_id: contactId }, body },
  );
  return data.data;
}

export async function deleteContact(
  customerId: string,
  contactId: string,
  newPrimaryContactId: string | null,
): Promise<void> {
  await api.delete("/customers/{customer_id}/contacts/{contact_id}", {
    path: { customer_id: customerId, contact_id: contactId },
    query:
      newPrimaryContactId === null
        ? undefined
        : { new_primary_contact_id: newPrimaryContactId },
  });
}

export async function saveAddress(
  customerId: string,
  addressId: string | null,
  body: Schemas["CreateAddressRequest"],
): Promise<CustomerAddress> {
  if (addressId === null) {
    const { data } = await api.post("/customers/{customer_id}/addresses", {
      path: { customer_id: customerId },
      body,
    });
    return data.data;
  }
  const { data } = await api.patch(
    "/customers/{customer_id}/addresses/{address_id}",
    { path: { customer_id: customerId, address_id: addressId }, body },
  );
  return data.data;
}

export async function archiveAddress(
  customerId: string,
  addressId: string,
): Promise<void> {
  await api.post("/customers/{customer_id}/addresses/{address_id}/archive", {
    path: { customer_id: customerId, address_id: addressId },
  });
}

export async function saveAsset(
  customerId: string,
  assetId: string | null,
  body: Schemas["CreateAssetRequest"],
): Promise<CustomerAsset> {
  if (assetId === null) {
    const { data } = await api.post("/customers/{customer_id}/assets", {
      path: { customer_id: customerId },
      body,
    });
    return data.data;
  }
  const { data } = await api.patch(
    "/customers/{customer_id}/assets/{asset_id}",
    { path: { customer_id: customerId, asset_id: assetId }, body },
  );
  return data.data;
}

export async function archiveAsset(
  customerId: string,
  assetId: string,
): Promise<void> {
  await api.post("/customers/{customer_id}/assets/{asset_id}/archive", {
    path: { customer_id: customerId, asset_id: assetId },
  });
}
