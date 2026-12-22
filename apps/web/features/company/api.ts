import { api, ApiError } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

export type Company = Schemas["Company"];
export type LogoType = Schemas["LogoUploadRequest"]["content_type"];

export async function getCompany(): Promise<Company> {
  const { data } = await api.get("/companies/current");
  return data.data;
}

export async function updateCompany(
  body: Schemas["UpdateCompanyRequest"],
): Promise<Company> {
  const { data } = await api.patch("/companies/current", { body });
  return data.data;
}

/**
 * The logo in three steps (US-TEN-04, ADR-0006): the API signs a PUT to the storage, the browser sends the file straight
 * there (it never passes through the API), the API checks the stored object and makes it the logo. A failure of the PUT
 * is a plain Error: the person sees one sentence and the file is not used.
 */
export async function uploadLogo(file: File): Promise<Company> {
  const { data: signed } = await api.post(
    "/companies/current/logo/upload-url",
    {
      body: { content_type: file.type as LogoType, size_bytes: file.size },
    },
  );
  const upload = signed.data;

  let response: Response;
  try {
    // The browser sets Content-Length itself (it is a forbidden header name); the signed type is the only one to send
    response = await fetch(upload.url, {
      method: "PUT",
      headers: { "Content-Type": upload.headers["Content-Type"] ?? file.type },
      body: file,
    });
  } catch (error) {
    throw ApiError.network(error);
  }
  if (!response.ok) throw new Error(`Storage answered ${response.status}`);

  const { data } = await api.post("/companies/current/logo/confirm", {
    body: { upload_id: upload.upload_id },
  });
  return data.data;
}

export async function removeLogo(): Promise<void> {
  await api.delete("/companies/current/logo");
}
