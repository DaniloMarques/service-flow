import { api, fetchCursorPage, fetchPage } from "@/shared/api-client";
import type { Schemas } from "@/shared/api-client";

// The comments, the attachments and the materials of an order: the operations of the contract and the one request that does not go to the API,
// the PUT of the file straight to the storage with the URL that the API signed.

export type OrderComment = Schemas["WorkOrderComment"];
export type Attachment = Schemas["Attachment"];
export type Material = Schemas["Material"];
export type PresignedUpload = Schemas["PresignedUpload"];

export const COMMENTS_PAGE = 25;

export async function listComments(
  orderId: string,
  cursor: string | null,
): Promise<{ items: OrderComment[]; nextCursor: string | null }> {
  const { items, meta } = await fetchCursorPage(
    "/work-orders/{work_order_id}/comments",
    {
      path: { work_order_id: orderId },
      query: { limit: COMMENTS_PAGE, ...(cursor ? { cursor } : {}) },
    },
  );
  return { items, nextCursor: meta.next_cursor ?? null };
}

export async function createComment(
  orderId: string,
  body: string,
): Promise<OrderComment> {
  const { data } = await api.post("/work-orders/{work_order_id}/comments", {
    path: { work_order_id: orderId },
    // always internal: the portal is a future version and the Technician may not choose
    body: { body, visibility: "internal" },
  });
  return data.data;
}

export async function listAttachments(orderId: string): Promise<Attachment[]> {
  const { items } = await fetchPage(
    "/work-orders/{work_order_id}/attachments",
    {
      path: { work_order_id: orderId },
    },
  );
  return items;
}

/** Step 1 of the upload. The same `Idempotency-Key` asked again gives the same attachment with a new URL (a retry after a failed PUT). */
export async function requestUpload(
  orderId: string,
  body: Schemas["CreateAttachmentRequest"],
  idempotencyKey: string,
) {
  const { data } = await api.post("/work-orders/{work_order_id}/attachments", {
    path: { work_order_id: orderId },
    body,
    idempotencyKey,
  });
  return data.data;
}

/** Step 3: the browser sent the file; the verification runs in the background. */
export async function confirmUpload(
  orderId: string,
  attachmentId: string,
): Promise<Attachment> {
  const { data } = await api.post(
    "/work-orders/{work_order_id}/attachments/{attachment_id}/confirm",
    { path: { work_order_id: orderId, attachment_id: attachmentId } },
  );
  return data.data;
}

export async function removeAttachment(
  orderId: string,
  attachmentId: string,
): Promise<void> {
  await api.delete("/work-orders/{work_order_id}/attachments/{attachment_id}", {
    path: { work_order_id: orderId, attachment_id: attachmentId },
  });
}

/** The authorized read of the file: the API decides on every request and the proxy sends the bytes. Used by `<img src>` and by the link of a PDF. */
export function attachmentContentUrl(
  orderId: string,
  attachmentId: string,
): string {
  return `/api/v1/work-orders/${encodeURIComponent(orderId)}/attachments/${encodeURIComponent(attachmentId)}/content`;
}

export async function listMaterials(orderId: string): Promise<Material[]> {
  const { items } = await fetchPage("/work-orders/{work_order_id}/materials", {
    path: { work_order_id: orderId },
    query: { per_page: 100, sort: "created_at" },
  });
  return items;
}

export async function createMaterial(
  orderId: string,
  body: Schemas["CreateMaterialRequest"],
): Promise<Material> {
  const { data } = await api.post("/work-orders/{work_order_id}/materials", {
    path: { work_order_id: orderId },
    body,
  });
  return data.data;
}

export async function updateMaterial(
  orderId: string,
  materialId: string,
  body: Schemas["UpdateMaterialRequest"],
): Promise<Material> {
  const { data } = await api.patch(
    "/work-orders/{work_order_id}/materials/{material_id}",
    {
      path: { work_order_id: orderId, material_id: materialId },
      body,
    },
  );
  return data.data;
}

export async function removeMaterial(
  orderId: string,
  materialId: string,
): Promise<void> {
  await api.delete("/work-orders/{work_order_id}/materials/{material_id}", {
    path: { work_order_id: orderId, material_id: materialId },
  });
}

/** A failure of the PUT to the storage: the status the storage answered (0 when the browser could not even reach it, for instance by CORS), or an abort. */
export class StorageUploadError extends Error {
  constructor(
    readonly status: number,
    readonly aborted = false,
  ) {
    super(aborted ? "aborted" : `storage answered ${status}`);
    this.name = "StorageUploadError";
  }
}

/**
 * Step 2: the PUT straight to the storage, with the headers the API signed. It is an XMLHttpRequest because `fetch` has no upload progress;
 * `Content-Length` is the browser's own (the signature promises the size of the file) and the cookies of the app are not sent to another origin.
 */
export function putFile(
  upload: PresignedUpload,
  file: Blob,
  options: {
    onProgress?: (percent: number) => void;
    signal?: AbortSignal;
  } = {},
): Promise<void> {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open("PUT", upload.url);
    for (const [name, value] of Object.entries(upload.headers)) {
      // the browser computes it and refuses to be told
      if (name.toLowerCase() !== "content-length")
        xhr.setRequestHeader(name, value);
    }
    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable && event.total > 0) {
        options.onProgress?.(Math.round((event.loaded / event.total) * 100));
      }
    };
    xhr.onload = () =>
      xhr.status >= 200 && xhr.status < 300
        ? resolve()
        : reject(new StorageUploadError(xhr.status));
    xhr.onerror = () => reject(new StorageUploadError(0));
    xhr.ontimeout = () => reject(new StorageUploadError(0));
    xhr.onabort = () => reject(new StorageUploadError(0, true));
    options.signal?.addEventListener("abort", () => xhr.abort(), {
      once: true,
    });
    if (options.signal?.aborted) {
      reject(new StorageUploadError(0, true));
      return;
    }
    xhr.timeout = 10 * 60 * 1000;
    xhr.send(file);
  });
}
