import { fireEvent, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import type { WorkOrder } from "./api";
import { AttachmentsCard } from "./attachments-card";
import { attachment, attachments, detail } from "./test-data";

/** The browser's XMLHttpRequest, driven by the test: what the storage would answer and how far the upload went. */
class FakeXhr {
  static all: FakeXhr[] = [];
  method = "";
  url = "";
  headers: Record<string, string> = {};
  body: unknown = null;
  status = 0;
  timeout = 0;
  aborted = false;
  upload: { onprogress: ((event: unknown) => void) | null } = {
    onprogress: null,
  };
  onload: (() => void) | null = null;
  onerror: (() => void) | null = null;
  onabort: (() => void) | null = null;
  ontimeout: (() => void) | null = null;
  constructor() {
    FakeXhr.all.push(this);
  }
  open(method: string, url: string) {
    this.method = method;
    this.url = url;
  }
  setRequestHeader(name: string, value: string) {
    this.headers[name] = value;
  }
  send(body: unknown) {
    this.body = body;
  }
  abort() {
    this.aborted = true;
    this.onabort?.();
  }
  progress(loaded: number, total: number) {
    this.upload.onprogress?.({ lengthComputable: true, loaded, total });
  }
  answer(status: number) {
    this.status = status;
    this.onload?.();
  }
}

beforeEach(() => {
  FakeXhr.all = [];
  vi.stubGlobal("XMLHttpRequest", FakeXhr);
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

const LIST = "GET /api/v1/work-orders/7/attachments";
const CREATE = "POST /api/v1/work-orders/7/attachments";
const CONFIRM = (id: string) =>
  `POST /api/v1/work-orders/7/attachments/${id}/confirm`;
const REMOVE = (id: string) => `DELETE /api/v1/work-orders/7/attachments/${id}`;

const ME_ID = "0193a5c2-7b1e-7001-9a1b-000000000001";
const OFFICE = makeMe({
  role: "dispatcher",
  permissions: { "work_orders.view": "all", "work_orders.attach": "all" },
});
const TECHNICIAN = makeMe({
  role: "technician",
  permissions: { "work_orders.view": "own", "work_orders.attach": "own" },
});

function order(extra: Record<string, unknown> = {}) {
  return detail("7", {
    status: "in_progress",
    allowed_actions: ["attach"],
    ...extra,
  }) as unknown as WorkOrder;
}

function upload(id: string, extra: Record<string, unknown> = {}) {
  return json(201, {
    data: {
      attachment: attachment(id, {
        status: "pending",
        stage: "uploading",
        uploaded_by: { id: ME_ID, name: "Marta Oliveira" },
        ...extra,
      }),
      upload: {
        method: "PUT",
        url: `http://localhost:8334/serviceflow/companies/x/work-orders/7/attachments/${id}?signed=fake`,
        headers: { "Content-Type": "image/jpeg", "Content-Length": "300" },
        expires_at: "2026-12-20T12:20:00Z",
        max_size_bytes: 300,
      },
    },
  });
}

const photo = (name = "foto.jpg", size = 300, type = "image/jpeg") =>
  new File([new Uint8Array(size)], name, { type });

function choose(label: string, ...files: File[]) {
  fireEvent.change(screen.getByTestId(`file-${label}`), {
    target: { files },
  });
}

describe("anexos da ordem (SCR-10, SCR-13, US-WO-27 a 30)", () => {
  it("lists the files with their state: a picture by <img> through the authorized endpoint, a PDF by link, the one being verified, the rejected one with the reason; and is accessible", async () => {
    mockApi({
      [LIST]: attachments([
        attachment("a1", { original_filename: "caixa.jpg" }),
        attachment("a2", {
          original_filename: "laudo.pdf",
          content_type: "application/pdf",
        }),
        attachment("a3", {
          original_filename: "novo.png",
          content_type: "image/png",
          status: "pending",
          stage: "verifying",
        }),
        attachment("a4", {
          original_filename: "falso.jpg",
          status: "rejected",
          stage: "rejected",
          rejection_reason: "signature_mismatch",
        }),
      ]),
    });
    const { container } = renderSession(
      <AttachmentsCard order={order()} large={false} />,
      OFFICE,
    );

    const region = await screen.findByRole("region", { name: /Anexos/ });
    const image = await within(region).findByAltText("Miniatura de caixa.jpg");
    expect(image).toHaveAttribute(
      "src",
      "/api/v1/work-orders/7/attachments/a1/content",
    );
    expect(
      within(region).getByRole("link", { name: "Baixar PDF" }),
    ).toHaveAttribute("href", "/api/v1/work-orders/7/attachments/a2/content");
    // a file that is not available has no thumbnail and no link to its content
    expect(within(region).queryByAltText("Miniatura de novo.png")).toBeNull();
    expect(within(region).queryByAltText("Miniatura de falso.jpg")).toBeNull();
    expect(region).toHaveTextContent("Verificando o arquivo");
    expect(region).toHaveTextContent("Recusado");
    expect(region).toHaveTextContent("O conteúdo não é do tipo do arquivo.");
    expect(region).toHaveTextContent("1,95 MB".replace("1,95", "2"));
    await expectNoA11yViolations(container);
  });

  it("a file name with markup is text on the screen", async () => {
    const evil = `<img src=x onerror="alert(1)">.jpg`;
    mockApi({
      [LIST]: attachments([attachment("a1", { original_filename: evil })]),
    });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);

    expect(await screen.findByText(evil)).toBeInTheDocument();
    expect(document.querySelector("img[src=x]")).toBeNull();
  });

  it("an empty list says what can be sent", async () => {
    mockApi({ [LIST]: attachments([]) });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);

    expect(await screen.findByText(/Nenhum anexo ainda/)).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Adicionar arquivo" }),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Tirar foto" }),
    ).toBeInTheDocument();
  });

  it("sends a file in the three steps: the API signs, the browser PUTs to the storage with the signed headers and progress, the API confirms; then the list is read again", async () => {
    let confirmed = false;
    const calls = mockApi({
      [LIST]: () =>
        attachments(
          confirmed
            ? [
                attachment("n1", {
                  status: "pending",
                  stage: "verifying",
                  original_filename: "foto.jpg",
                }),
              ]
            : [],
        ),
      [CREATE]: upload("n1"),
      [CONFIRM("n1")]: () => {
        confirmed = true;
        return json(202, {
          data: attachment("n1", { status: "pending", stage: "verifying" }),
        });
      },
    });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);
    await screen.findByText(/Nenhum anexo ainda/);

    choose("Adicionar arquivo", photo());
    await waitFor(() => expect(FakeXhr.all).toHaveLength(1));
    const xhr = FakeXhr.all[0];
    expect(xhr.method).toBe("PUT");
    expect(xhr.url).toContain("localhost:8334");
    // the browser sends what the API signed, and leaves Content-Length to itself
    expect(xhr.headers).toEqual({ "Content-Type": "image/jpeg" });
    expect(xhr.body).toBeInstanceOf(File);

    xhr.progress(150, 300);
    expect(
      await screen.findByRole("progressbar", { name: "Enviando foto.jpg" }),
    ).toHaveAttribute("aria-valuenow", "50");
    expect(screen.getByText(/Enviando 50%/)).toBeInTheDocument();

    xhr.answer(200);
    await waitFor(() =>
      expect(screen.getByRole("status")).toHaveTextContent(
        "foto.jpg enviado. Verificando o arquivo.",
      ),
    );
    await waitFor(() => expect(screen.queryByRole("progressbar")).toBeNull());
    expect(
      await screen.findByText(/Verificando o arquivo ·/),
    ).toBeInTheDocument();

    const create = calls.find(
      (c) => c.method === "POST" && c.url.endsWith("/attachments"),
    );
    expect(JSON.parse(await create!.clone().text())).toEqual({
      filename: "foto.jpg",
      content_type: "image/jpeg",
      size_bytes: 300,
      visibility: "internal",
    });
    expect(create!.headers.get("Idempotency-Key")).toMatch(/.{8,}/);
    // none of the requests to the API carries the file
    expect(calls.filter((c) => c.url.includes("localhost:8334"))).toHaveLength(
      0,
    );
  });

  it("refuses on the screen what the server would refuse, naming the file, and sends nothing", async () => {
    const calls = mockApi({ [LIST]: attachments([]) });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);
    await screen.findByText(/Nenhum anexo ainda/);

    choose(
      "Adicionar arquivo",
      photo("desenho.svg", 100, "image/svg+xml"),
      photo("grande.jpg", 10 * 1024 * 1024 + 1),
      photo("vazio.jpg", 0),
    );

    const alert = await screen.findByRole("alert");
    expect(alert).toHaveTextContent("desenho.svg: use JPEG, PNG, WebP ou PDF.");
    expect(alert).toHaveTextContent("grande.jpg: o arquivo passa de 10 MB.");
    expect(alert).toHaveTextContent("vazio.jpg: o arquivo está vazio.");
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
    expect(FakeXhr.all).toHaveLength(0);
  });

  it("the camera button opens the camera of the phone (capture) and asks for pictures only", async () => {
    mockApi({ [LIST]: attachments([]) });
    renderSession(<AttachmentsCard order={order()} large />, TECHNICIAN);
    await screen.findByText(/Nenhum anexo ainda/);

    const camera = screen.getByTestId("file-Tirar foto");
    expect(camera).toHaveAttribute("capture", "environment");
    expect(camera).toHaveAttribute("accept", "image/*");
    expect(screen.getByTestId("file-Adicionar arquivo")).toHaveAttribute(
      "accept",
      "image/jpeg,image/png,image/webp,application/pdf",
    );
  });

  it("the storage refusing the PUT (403) or being out of reach (status 0, CORS) is said, and the file can be tried again with the same key", async () => {
    const calls = mockApi({
      [LIST]: attachments([]),
      [CREATE]: upload("n1"),
      [CONFIRM("n1")]: json(202, {
        data: attachment("n1", { status: "pending", stage: "verifying" }),
      }),
    });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);
    await screen.findByText(/Nenhum anexo ainda/);

    choose("Adicionar arquivo", photo());
    await waitFor(() => expect(FakeXhr.all).toHaveLength(1));
    FakeXhr.all[0].answer(403);
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "O armazenamento recusou o envio",
    );

    await userEvent.click(
      screen.getByRole("button", { name: "Tentar de novo" }),
    );
    await waitFor(() => expect(FakeXhr.all).toHaveLength(2));
    FakeXhr.all[1].onerror?.();
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Verifique a conexão",
    );

    const keys = calls
      .filter((c) => c.method === "POST" && c.url.endsWith("/attachments"))
      .map((c) => c.headers.get("Idempotency-Key"));
    expect(keys).toHaveLength(2);
    expect(keys[0]).toBe(keys[1]);

    await userEvent.click(screen.getByRole("button", { name: "Dispensar" }));
    expect(screen.queryByText("foto.jpg")).toBeNull();
  });

  it("cancelling an upload aborts the PUT and gives the place back (the attachment that was asked for is removed)", async () => {
    const calls = mockApi({
      [LIST]: attachments([]),
      [CREATE]: upload("n1"),
      [REMOVE("n1")]: new Response(null, { status: 204 }),
    });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);
    await screen.findByText(/Nenhum anexo ainda/);

    choose("Adicionar arquivo", photo());
    await waitFor(() => expect(FakeXhr.all).toHaveLength(1));
    await userEvent.click(
      screen.getByRole("button", { name: "Cancelar envio" }),
    );

    expect(FakeXhr.all[0].aborted).toBe(true);
    await waitFor(() => expect(screen.queryByRole("progressbar")).toBeNull());
    await waitFor(() =>
      expect(calls.some((c) => c.method === "DELETE")).toBe(true),
    );
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("each server refusal of the first step has its own sentence: 30 attachments, order closed, no permission, order gone, too many requests", async () => {
    const cases: [Response, RegExp][] = [
      [
        problem(422, "validation_failed", {
          errors: { filename: [{ code: "limit_reached", message: "x" }] },
        }),
        /já tem 30 anexos/,
      ],
      [
        problem(409, "work_order_locked", { current_status: "closed" }),
        /fechada ou cancelada/,
      ],
      [problem(403, "forbidden"), /não permite anexar/],
      [problem(404, "not_found"), /não está mais disponível/],
      [
        problem(429, "rate_limited", {}, { "retry-after": "30" }),
        /Muitas tentativas|Aguarde|tente/i,
      ],
    ];
    for (const [response, expected] of cases) {
      mockApi({ [LIST]: attachments([]), [CREATE]: response });
      const { unmount } = renderSession(
        <AttachmentsCard order={order()} large={false} />,
        OFFICE,
      );
      await screen.findByText(/Nenhum anexo ainda/);
      choose("Adicionar arquivo", photo());
      expect(await screen.findByRole("alert")).toHaveTextContent(expected);
      expect(FakeXhr.all).toHaveLength(0);
      unmount();
    }
  });

  it("the author removes his own file after a confirmation; someone else's is not offered to a Technician, and is to who may manage them", async () => {
    mockApi({
      [LIST]: attachments([
        attachment("mine", {
          original_filename: "minha.jpg",
          uploaded_by: { id: ME_ID, name: "Eu" },
        }),
        attachment("theirs", {
          original_filename: "dele.jpg",
          uploaded_by: { id: "u9", name: "Outro" },
        }),
      ]),
    });
    const tech = renderSession(
      <AttachmentsCard order={order()} large />,
      TECHNICIAN,
    );

    await screen.findByText("minha.jpg");
    expect(
      screen.getByRole("button", { name: "Remover minha.jpg" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Remover dele.jpg" }),
    ).toBeNull();
    tech.unmount();

    mockApi({
      [LIST]: attachments([
        attachment("theirs", {
          original_filename: "dele.jpg",
          uploaded_by: { id: "u9", name: "Outro" },
        }),
      ]),
    });
    renderSession(
      <AttachmentsCard
        order={order({ allowed_actions: ["attach", "manage_attachments"] })}
        large={false}
      />,
      OFFICE,
    );
    expect(
      await screen.findByRole("button", { name: "Remover dele.jpg" }),
    ).toBeInTheDocument();
  });

  it("removing asks first (the way out is 'Voltar'), deletes, and reads the list again", async () => {
    let removed = false;
    const calls = mockApi({
      [LIST]: () =>
        attachments(
          removed
            ? []
            : [
                attachment("mine", {
                  original_filename: "minha.jpg",
                  uploaded_by: { id: ME_ID, name: "Eu" },
                }),
              ],
        ),
      [REMOVE("mine")]: () => {
        removed = true;
        return new Response(null, { status: 204 });
      },
    });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);

    await userEvent.click(
      await screen.findByRole("button", { name: "Remover minha.jpg" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: "Remover anexo?",
    });
    expect(
      within(dialog).getByRole("button", { name: "Voltar" }),
    ).toHaveFocus();
    expect(calls.some((c) => c.method === "DELETE")).toBe(false);
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Remover anexo" }),
    );

    await waitFor(() => expect(screen.queryByText("minha.jpg")).toBeNull());
    expect(calls.filter((c) => c.method === "DELETE")).toHaveLength(1);
  });

  it("a closed or cancelled order has no way to add or to remove, says so, and still shows the files", async () => {
    mockApi({
      [LIST]: attachments([
        attachment("mine", {
          original_filename: "minha.jpg",
          uploaded_by: { id: ME_ID, name: "Eu" },
        }),
      ]),
    });
    renderSession(
      <AttachmentsCard
        order={order({ status: "closed", allowed_actions: [] })}
        large={false}
      />,
      OFFICE,
    );

    expect(await screen.findByText("minha.jpg")).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Adicionar arquivo" }),
    ).toBeNull();
    expect(screen.queryByRole("button", { name: "Tirar foto" })).toBeNull();
    expect(screen.queryByRole("button", { name: /Remover/ })).toBeNull();
    expect(screen.getByText(/só é possível consultar/)).toBeInTheDocument();
  });

  it("an attachment that is being verified is asked about again every few seconds until it is decided, and the change is announced", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    let answers = 0;
    mockApi({
      [LIST]: () => {
        answers += 1;
        return attachments([
          attachment("a1", {
            original_filename: "foto.jpg",
            ...(answers < 2 ? { status: "pending", stage: "verifying" } : {}),
          }),
        ]);
      },
    });
    renderSession(<AttachmentsCard order={order()} large={false} />, OFFICE);
    await screen.findByText(/Verificando o arquivo ·/);

    await vi.advanceTimersByTimeAsync(3100);

    expect(await screen.findByText(/Disponível ·/)).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent(
      "foto.jpg disponível.",
    );
    const asked = answers;
    await vi.advanceTimersByTimeAsync(10_000);
    // decided: it stops asking
    expect(answers).toBe(asked);
  });

  it("the field variant has targets of 44 px (size lg) on its buttons", async () => {
    mockApi({ [LIST]: attachments([]) });
    renderSession(<AttachmentsCard order={order()} large />, TECHNICIAN);
    await screen.findByText(/Nenhum anexo ainda/);

    for (const name of ["Adicionar arquivo", "Tirar foto"]) {
      expect(screen.getByRole("button", { name }).className).toContain(
        "h-(--size-control-lg)",
      );
    }
  });
});
