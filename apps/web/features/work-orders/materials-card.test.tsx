import { screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import type { WorkOrder } from "./api";
import { MaterialsCard } from "./materials-card";
import { attachments, detail, material, page } from "./test-data";

afterEach(() => {
  vi.unstubAllGlobals();
});

const LIST = "GET /api/v1/work-orders/7/materials";
const CREATE = "POST /api/v1/work-orders/7/materials";
const ITEM = (id: string) => `/api/v1/work-orders/7/materials/${id}`;

const FINANCE = makeMe({
  role: "administrator",
  permissions: {
    "work_orders.view": "all",
    "work_orders.materials": "all",
    "finance.view": "all",
  },
});
const TECHNICIAN = makeMe({
  role: "technician",
  permissions: { "work_orders.view": "own", "work_orders.materials": "own" },
});

function order(extra: Record<string, unknown> = {}) {
  return detail("7", {
    status: "in_progress",
    allowed_actions: ["register_material"],
    ...extra,
  }) as unknown as WorkOrder;
}

const costly = (id: string, extra: Record<string, unknown> = {}) =>
  material(id, { unit_cost: "120.50", line_cost: "60.25", ...extra });

async function bodyOf(request: Request) {
  return JSON.parse(await request.clone().text());
}

describe("materiais da ordem (SCR-10, SCR-13, US-WO-31)", () => {
  it("lists description, quantity and unit, with the unit cost and the line cost only for who holds finance.view, and is accessible", async () => {
    mockApi({ [LIST]: page([costly("m1")]) });
    const { container } = renderSession(
      <MaterialsCard order={order()} large={false} />,
      FINANCE,
    );

    const region = await screen.findByRole("region", { name: /Materiais/ });
    const row = await within(region).findByRole("listitem");
    expect(row).toHaveTextContent("Gás R410A");
    expect(row).toHaveTextContent("0,5 kg");
    expect(row).toHaveTextContent("R$ 120,50 cada");
    expect(row).toHaveTextContent("Custo da linha: R$ 60,25");
    await expectNoA11yViolations(container);
  });

  it("the Technician sees no cost (the API does not send it) and the form has no cost field", async () => {
    mockApi({ [LIST]: page([material("m1")]) });
    renderSession(<MaterialsCard order={order()} large />, TECHNICIAN);

    const row = await screen.findByRole("listitem");
    expect(row).toHaveTextContent("0,5 kg");
    expect(row).not.toHaveTextContent("R$");
    await userEvent.click(
      screen.getByRole("button", { name: "Adicionar material" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar material",
    });
    expect(within(dialog).queryByLabelText(/Custo unitário/)).toBeNull();
    expect(within(dialog).getByLabelText("Descrição")).toBeInTheDocument();
  });

  it("registers a material: comma becomes point, the unit and the cost are sent only when filled, and the list is read again", async () => {
    let added = false;
    const calls = mockApi({
      [LIST]: () =>
        page(
          added
            ? [
                costly("m1", {
                  description: "Fita",
                  quantity: "2.500",
                  unit: "m",
                }),
              ]
            : [],
        ),
      [CREATE]: async (request) => {
        added = true;
        expect(await bodyOf(request)).toEqual({
          description: "Fita",
          quantity: "2.5",
          unit: "m",
          unit_cost: "12.5",
        });
        return json(201, { data: costly("m1") });
      },
    });
    renderSession(<MaterialsCard order={order()} large={false} />, FINANCE);
    await screen.findByText("Nenhum material registrado.");

    await userEvent.click(
      screen.getByRole("button", { name: "Adicionar material" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar material",
    });
    await userEvent.type(within(dialog).getByLabelText("Descrição"), "Fita");
    await userEvent.type(within(dialog).getByLabelText("Quantidade"), "2,5");
    await userEvent.type(within(dialog).getByLabelText(/Unidade/), "m");
    await userEvent.type(
      within(dialog).getByLabelText(/Custo unitário/),
      "12,5",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );

    expect(await screen.findByText("Fita")).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent(
      "Material registrado.",
    );
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(1);
  });

  it("validates on the screen: no description, a quantity that is not a number or is zero, a cost with three decimals; nothing is sent", async () => {
    const calls = mockApi({ [LIST]: page([]) });
    renderSession(<MaterialsCard order={order()} large={false} />, FINANCE);
    await screen.findByText("Nenhum material registrado.");
    await userEvent.click(
      screen.getByRole("button", { name: "Adicionar material" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar material",
    });

    await userEvent.type(within(dialog).getByLabelText("Quantidade"), "0");
    await userEvent.type(
      within(dialog).getByLabelText(/Custo unitário/),
      "1,555",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );

    expect(
      (await within(dialog).findAllByText("Descreva o material.")).length,
    ).toBeGreaterThan(0);
    expect(
      within(dialog).getAllByText("A quantidade deve ser maior que zero.")
        .length,
    ).toBeGreaterThan(0);
    expect(
      within(dialog).getAllByText("Informe o custo, por exemplo 12,50.").length,
    ).toBeGreaterThan(0);
    expect(calls.filter((c) => c.method === "POST")).toHaveLength(0);

    await userEvent.clear(within(dialog).getByLabelText("Quantidade"));
    await userEvent.type(within(dialog).getByLabelText("Quantidade"), "abc");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );
    expect(
      (
        await within(dialog).findAllByText(
          "Informe a quantidade, por exemplo 2 ou 0,5.",
        )
      ).length,
    ).toBeGreaterThan(0);
  });

  it("a 422 of the server on the cost (the product is too big) is under the field", async () => {
    mockApi({
      [LIST]: page([]),
      [CREATE]: problem(422, "validation_failed", {
        errors: { unit_cost: [{ code: "out_of_range", message: "x" }] },
      }),
    });
    renderSession(<MaterialsCard order={order()} large={false} />, FINANCE);
    await screen.findByText("Nenhum material registrado.");
    await userEvent.click(
      screen.getByRole("button", { name: "Adicionar material" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar material",
    });
    await userEvent.type(within(dialog).getByLabelText("Descrição"), "Cabo");
    await userEvent.type(
      within(dialog).getByLabelText("Quantidade"),
      "9999999",
    );
    await userEvent.type(
      within(dialog).getByLabelText(/Custo unitário/),
      "9999999999",
    );
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );

    expect(
      (
        await within(dialog).findAllByText(
          "O custo da linha passa do limite permitido.",
        )
      ).length,
    ).toBeGreaterThan(0);
  });

  it("editing sends only what changed; with nothing changed it sends nothing", async () => {
    const calls = mockApi({
      [LIST]: page([costly("m1")]),
      [`PATCH ${ITEM("m1")}`]: async (request) => {
        expect(await bodyOf(request)).toEqual({ quantity: "2" });
        return json(200, { data: costly("m1", { quantity: "2.000" }) });
      },
    });
    renderSession(<MaterialsCard order={order()} large={false} />, FINANCE);
    await userEvent.click(
      await screen.findByRole("button", { name: "Editar Gás R410A" }),
    );
    let dialog = await screen.findByRole("dialog", { name: "Editar material" });
    expect(within(dialog).getByLabelText("Quantidade")).toHaveValue("0,5");
    expect(within(dialog).getByLabelText(/Custo unitário/)).toHaveValue(
      "120,50",
    );

    // nothing changed
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(calls.filter((c) => c.method === "PATCH")).toHaveLength(0);

    await userEvent.click(
      screen.getByRole("button", { name: "Editar Gás R410A" }),
    );
    dialog = await screen.findByRole("dialog", { name: "Editar material" });
    await userEvent.clear(within(dialog).getByLabelText("Quantidade"));
    await userEvent.type(within(dialog).getByLabelText("Quantidade"), "2");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );
    await waitFor(() =>
      expect(calls.filter((c) => c.method === "PATCH")).toHaveLength(1),
    );
  });

  it("removing asks first and then deletes", async () => {
    let removed = false;
    const calls = mockApi({
      [LIST]: () => page(removed ? [] : [material("m1")]),
      [`DELETE ${ITEM("m1")}`]: () => {
        removed = true;
        return new Response(null, { status: 204 });
      },
    });
    renderSession(<MaterialsCard order={order()} large={false} />, TECHNICIAN);

    await userEvent.click(
      await screen.findByRole("button", { name: "Remover Gás R410A" }),
    );
    const dialog = await screen.findByRole("alertdialog", {
      name: "Remover material?",
    });
    expect(calls.some((c) => c.method === "DELETE")).toBe(false);
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Remover material" }),
    );

    await waitFor(() => expect(screen.queryByText("Gás R410A")).toBeNull());
    expect(screen.getByRole("status")).toHaveTextContent("Material removido.");
  });

  it("before the visit starts there is no button and a sentence says why; a closed order says it is read only; the list is still shown", async () => {
    mockApi({ [LIST]: page([material("m1")]) });
    const early = renderSession(
      <MaterialsCard
        order={order({ status: "scheduled", allowed_actions: [] })}
        large={false}
      />,
      FINANCE,
    );
    expect(await screen.findByText("Gás R410A")).toBeInTheDocument();
    expect(
      screen.getByText(/a partir do início do atendimento/),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: /Adicionar|Editar|Remover/ }),
    ).toBeNull();
    early.unmount();

    mockApi({ [LIST]: page([material("m1")]) });
    renderSession(
      <MaterialsCard
        order={order({ status: "closed", allowed_actions: [] })}
        large={false}
      />,
      FINANCE,
    );
    expect(await screen.findByText("Gás R410A")).toBeInTheDocument();
    expect(screen.getByText(/só é possível consultar/)).toBeInTheDocument();
    expect(
      screen.queryByRole("button", { name: /Adicionar|Editar|Remover/ }),
    ).toBeNull();
  });

  it("a 409 because the order was closed meanwhile says so inside the dialog", async () => {
    mockApi({
      [LIST]: page([]),
      [CREATE]: problem(409, "work_order_locked", { current_status: "closed" }),
    });
    renderSession(<MaterialsCard order={order()} large={false} />, TECHNICIAN);
    await screen.findByText("Nenhum material registrado.");
    await userEvent.click(
      screen.getByRole("button", { name: "Adicionar material" }),
    );
    const dialog = await screen.findByRole("dialog", {
      name: "Adicionar material",
    });
    await userEvent.type(within(dialog).getByLabelText("Descrição"), "Cabo");
    await userEvent.type(within(dialog).getByLabelText("Quantidade"), "1");
    await userEvent.click(
      within(dialog).getByRole("button", { name: "Salvar material" }),
    );

    expect(
      await within(dialog).findByText(/foi fechada ou cancelada/),
    ).toBeInTheDocument();
  });

  it("markup in a description is text on the screen", async () => {
    const evil = `<script>alert(1)</script>`;
    mockApi({ [LIST]: page([material("m1", { description: evil })]) });
    renderSession(<MaterialsCard order={order()} large={false} />, TECHNICIAN);

    expect(await screen.findByText(evil)).toBeInTheDocument();
    expect(document.querySelector("script")).toBeNull();
  });
});

// keeps the unused helper of the shared fixtures honest: the attachments list shape is the one the materials page also uses for its counts
void attachments;
