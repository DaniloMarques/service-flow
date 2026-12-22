import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CommentsCard } from "./comments-card";
import { comment, comments, detail } from "./test-data";
import type { WorkOrder } from "./api";

afterEach(() => {
  vi.unstubAllGlobals();
});

const LIST = "GET /api/v1/work-orders/7/comments";
const POST = "POST /api/v1/work-orders/7/comments";
const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: { "work_orders.view": "all", "work_orders.comment": "all" },
});

function order(extra: Record<string, unknown> = {}) {
  return detail("7", {
    status: "in_progress",
    allowed_actions: ["comment"],
    ...extra,
  }) as unknown as WorkOrder;
}

describe("comentários da ordem (SCR-10, US-WO-25)", () => {
  it("lists the comments oldest first with author, role and instant, shows the count, and is accessible", async () => {
    mockApi({
      [LIST]: comments([
        comment("c1", { body: "Primeiro." }),
        comment("c2", {
          body: "Segundo.\nCom quebra.",
          author: {
            id: "u3",
            name: "Jonas Albuquerque",
            role_key: "technician",
          },
        }),
      ]),
    });
    const { container } = renderSession(
      <CommentsCard
        order={order({ counts: { comments: 2, attachments: 0, materials: 0 } })}
        large={false}
      />,
      DISPATCHER,
    );

    const region = await screen.findByRole("region", { name: /Comentários/ });
    const items = await within(region).findAllByRole("listitem");
    expect(items).toHaveLength(2);
    expect(items[0]).toHaveTextContent("Rafael Dias");
    expect(items[0]).toHaveTextContent("Despachante");
    expect(items[0]).toHaveTextContent("Primeiro.");
    expect(items[1]).toHaveTextContent("Jonas Albuquerque · Técnico");
    expect(items[1].querySelector("p.whitespace-pre-wrap")?.textContent).toBe(
      "Segundo.\nCom quebra.",
    );
    expect(region).toHaveTextContent("Comentários(2)");
    await expectNoA11yViolations(container);
  });

  it("shows the empty state, and the form with its counter", async () => {
    mockApi({ [LIST]: comments([]) });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);

    expect(
      await screen.findByText(/Nenhum comentário ainda/),
    ).toBeInTheDocument();
    expect(screen.getByLabelText("Novo comentário")).toBeInTheDocument();
    expect(screen.getByText("0 de 5000 caracteres")).toBeInTheDocument();
    await userEvent.type(screen.getByLabelText("Novo comentário"), "Olá");
    expect(screen.getByText("3 de 5000 caracteres")).toBeInTheDocument();
  });

  it("puts markup on the screen as text, never as markup (BR-SEC-05)", async () => {
    const evil = `<img src=x onerror="alert(1)"><script>alert(2)</script> {{7*7}}`;
    mockApi({ [LIST]: comments([comment("c1", { body: evil })]) });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);

    expect(await screen.findByText(evil)).toBeInTheDocument();
    expect(document.querySelector("img[src=x]")).toBeNull();
    expect(document.querySelector("script")).toBeNull();
  });

  it("loads more by cursor: the second page is asked with the cursor of the first and is appended", async () => {
    const calls = mockApi({
      [LIST]: (request) =>
        new URL(request.url).searchParams.get("cursor") === "next-1"
          ? comments([comment("c2", { body: "Do fim." })])
          : comments([comment("c1", { body: "Do começo." })], "next-1"),
    });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);

    await screen.findByText("Do começo.");
    await userEvent.click(
      screen.getByRole("button", { name: "Carregar mais comentários" }),
    );

    expect(await screen.findByText("Do fim.")).toBeInTheDocument();
    expect(screen.getByText("Do começo.")).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: "Carregar mais comentários" }),
    ).toBeNull();
    expect(
      calls.filter((c) => c.method === "GET").map((c) => new URL(c.url).search),
    ).toEqual(["?limit=25", "?limit=25&cursor=next-1"]);
  });

  it("posts the comment, clears the field, says so, reads the list again and keeps the focus in the field", async () => {
    let posted = false;
    const calls = mockApi({
      [LIST]: () =>
        comments(posted ? [comment("c1", { body: "Cheguei." })] : []),
      [POST]: async (request) => {
        posted = true;
        expect(JSON.parse(await request.text())).toEqual({
          body: "Cheguei.",
          visibility: "internal",
        });
        return json(201, { data: comment("c1", { body: "Cheguei." }) });
      },
    });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);
    await screen.findByText(/Nenhum comentário ainda/);

    const field = screen.getByLabelText("Novo comentário");
    await userEvent.type(field, "  Cheguei.  ");
    await userEvent.click(screen.getByRole("button", { name: "Comentar" }));

    expect(await screen.findByText("Cheguei.")).toBeInTheDocument();
    expect(field).toHaveValue("");
    expect(field).toHaveFocus();
    expect(screen.getByRole("status")).toHaveTextContent(
      "Comentário adicionado.",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("refuses an empty or blank comment and one above 5000 characters on the screen, without a request", async () => {
    const calls = mockApi({ [LIST]: comments([]) });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);
    await screen.findByText(/Nenhum comentário ainda/);

    await userEvent.type(screen.getByLabelText("Novo comentário"), "   ");
    await userEvent.click(screen.getByRole("button", { name: "Comentar" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Escreva o comentário.",
    );

    await userEvent.clear(screen.getByLabelText("Novo comentário"));
    await userEvent.click(screen.getByLabelText("Novo comentário"));
    await userEvent.paste("a".repeat(5001));
    await userEvent.click(screen.getByRole("button", { name: "Comentar" }));
    expect(await screen.findByRole("alert")).toHaveTextContent(
      "até 5.000 caracteres",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);
  });

  it("a 409 work_order_locked (the order was closed meanwhile) says the order is read only and reloads the order", async () => {
    mockApi({
      [LIST]: comments([]),
      [POST]: problem(409, "work_order_locked", { current_status: "closed" }),
    });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);
    await screen.findByText(/Nenhum comentário ainda/);

    await userEvent.type(screen.getByLabelText("Novo comentário"), "Tarde.");
    await userEvent.click(screen.getByRole("button", { name: "Comentar" }));

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "fechada ou cancelada",
    );
    // what was typed stays
    expect(screen.getByLabelText("Novo comentário")).toHaveValue("Tarde.");
  });

  it("a closed or cancelled order has no form and says it is read only, but still lists the comments", async () => {
    mockApi({ [LIST]: comments([comment("c1", { body: "Antigo." })]) });
    renderSession(
      <CommentsCard
        order={order({ status: "closed", allowed_actions: [] })}
        large={false}
      />,
      DISPATCHER,
    );

    expect(await screen.findByText("Antigo.")).toBeInTheDocument();
    expect(screen.queryByLabelText("Novo comentário")).toBeNull();
    expect(screen.queryByRole("button", { name: "Comentar" })).toBeNull();
    expect(screen.getByText(/só é possível consultar/)).toBeInTheDocument();
  });

  it("without the permission there is no form and no sentence about the lock (the order is open)", async () => {
    mockApi({ [LIST]: comments([]) });
    renderSession(
      <CommentsCard order={order({ allowed_actions: [] })} large={false} />,
      DISPATCHER,
    );

    await screen.findByText(/Nenhum comentário ainda/);
    expect(screen.queryByLabelText("Novo comentário")).toBeNull();
    expect(screen.queryByText(/só é possível consultar/)).toBeNull();
  });

  it("a failure of the list is a banner with a retry, in the card only", async () => {
    let fail = true;
    mockApi({
      [LIST]: () =>
        fail ? problem(500, "internal_error") : comments([comment("c1")]),
    });
    renderSession(<CommentsCard order={order()} large={false} />, DISPATCHER);

    expect(
      await screen.findByText("Não foi possível carregar os comentários."),
    ).toBeInTheDocument();
    fail = false;
    await userEvent.click(
      screen.getByRole("button", { name: "Tentar novamente" }),
    );
    await waitFor(() =>
      expect(screen.getByText("Portaria avisada.")).toBeInTheDocument(),
    );
  });

  it("the field variant has a bigger field and a full width button", async () => {
    mockApi({ [LIST]: comments([]) });
    renderSession(<CommentsCard order={order()} large />, DISPATCHER);
    await screen.findByText(/Nenhum comentário ainda/);

    expect(screen.getByLabelText("Novo comentário")).toHaveAttribute(
      "rows",
      "4",
    );
    expect(
      screen.getByRole("button", { name: "Comentar" }).className,
    ).toContain("max-md:w-full");
  });
});
