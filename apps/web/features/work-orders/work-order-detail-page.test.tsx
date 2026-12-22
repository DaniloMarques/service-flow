import { screen, within } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { json, makeMe, mockApi, problem } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import {
  attachment,
  attachments,
  comment,
  comments,
  detail,
  material,
  page,
} from "./test-data";
import { WorkOrderDetailPage } from "./work-order-detail-page";

vi.mock("next/navigation", () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
  usePathname: () => "/work-orders/7",
  useSearchParams: () => new URLSearchParams(),
}));

afterEach(() => {
  vi.unstubAllGlobals();
});

const DISPATCHER = makeMe({
  role: "dispatcher",
  permissions: {
    "work_orders.view": "all",
    "work_orders.update": "all",
    "customers.view": "all",
  },
});
const TECHNICIAN = makeMe({
  role: "technician",
  permissions: { "work_orders.view": "own" },
});
const ONE = "GET /api/v1/work-orders/7";
const HISTORY = "GET /api/v1/work-orders/7/history";
const NO_HISTORY = json(200, {
  data: [],
  meta: { limit: 25, has_more: false, next_cursor: null, prev_cursor: null },
});

describe("detalhe da ordem (SCR-10, parte de leitura)", () => {
  it("shows the number, the status and the priority, the problem, the customer with contact and address, the service, the visit, the deadline and the record, and is accessible", async () => {
    mockApi({
      [HISTORY]: NO_HISTORY,
      [ONE]: json(200, {
        data: detail("7", { priority: "high", status: "scheduled" }),
      }),
    });
    const { container } = renderSession(
      <WorkOrderDetailPage id="7" />,
      DISPATCHER,
    );

    expect(
      await screen.findByRole("heading", { level: 1, name: "OS-2026-000007" }),
    ).toBeInTheDocument();
    expect(document.querySelector("[data-status=scheduled]")).toHaveTextContent(
      "Agendada",
    );
    expect(screen.getByText("Prioridade alta")).toBeInTheDocument();
    expect(
      within(
        screen.getByRole("region", { name: "Problema relatado" }),
      ).getByText("Split da portaria não gela."),
    ).toBeInTheDocument();

    const customer = screen.getByRole("region", { name: "Cliente" });
    expect(
      within(customer).getByRole("link", { name: "Condomínio Aurora" }),
    ).toHaveAttribute("href", "/customers/c1");
    expect(within(customer).getByText("(11) 98888-7777")).toBeInTheDocument();
    expect(
      within(customer).getByRole("link", { name: "Ligar (11) 98888-7777" }),
    ).toHaveAttribute("href", "tel:+5511988887777");
    expect(
      within(customer).getByText("Helena Prado (Síndica)"),
    ).toBeInTheDocument();
    expect(
      within(customer).getByText("helena@aurora.example.test"),
    ).toBeInTheDocument();
    expect(
      within(customer).getByText(
        /Rua das Flores, 10, Centro, São Paulo - SP, 01001-000/,
      ),
    ).toBeInTheDocument();
    expect(
      within(customer).getByText("Acesso pela portaria B."),
    ).toBeInTheDocument();
    expect(
      within(customer).getByText(/Split Marca X Modelo Y · SN SN-123/),
    ).toBeInTheDocument();

    const service = screen.getByRole("region", { name: "Atendimento" });
    expect(
      within(service).getByText("Limpeza de ar-condicionado"),
    ).toBeInTheDocument();
    expect(
      within(service).getByText("Ver instruções do serviço"),
    ).toBeInTheDocument();
    expect(within(service).getByText("Jonas Albuquerque")).toBeInTheDocument();
    expect(within(service).getByText("23/12 às 14:00")).toBeInTheDocument();
    expect(within(service).getByText(/, 60 min/)).toBeInTheDocument();
    expect(within(service).getByText(/30\/12 às 18:00/)).toBeInTheDocument();
    expect(
      within(screen.getByRole("region", { name: "Registro" })).getByText(
        /Rafael Dias/,
      ),
    ).toBeInTheDocument();

    expect(
      screen.getByRole("link", { name: "Voltar para ordens" }),
    ).toHaveAttribute("href", "/work-orders");
    expect(screen.getByRole("link", { name: "Editar" })).toHaveAttribute(
      "href",
      "/work-orders/7/edit",
    );
    await expectNoA11yViolations(container);
  });

  it("the three cards (comments, attachments, materials) are there with their counts (the order's, then the list's), and the history is a card; no button of an action the order does not offer", async () => {
    mockApi({
      [HISTORY]: NO_HISTORY,
      [ONE]: json(200, {
        data: detail("7", {
          status: "in_progress",
          allowed_actions: ["comment", "attach", "register_material"],
          counts: { comments: 1, attachments: 1, materials: 1 },
        }),
      }),
      "GET /api/v1/work-orders/7/comments": comments([comment("c1")]),
      "GET /api/v1/work-orders/7/attachments": attachments([attachment("a1")]),
      "GET /api/v1/work-orders/7/materials": page([material("m1")]),
    });
    renderSession(<WorkOrderDetailPage id="7" />, DISPATCHER);

    const commentsCard = await screen.findByRole("region", {
      name: /Comentários/,
    });
    expect(commentsCard).toHaveTextContent("Comentários(1)");
    expect(
      await screen.findByRole("region", { name: /Anexos/ }),
    ).toHaveTextContent("Anexos(1)");
    expect(
      await screen.findByRole("region", { name: /Materiais/ }),
    ).toHaveTextContent("Materiais(1)");
    expect(
      await screen.findByRole("region", { name: "Histórico" }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("region", { name: "Em uma próxima etapa" }),
    ).toBeNull();
    // only the actions the order offers: the edition is not one of them here, nor the workflow
    for (const name of [
      "Atribuir",
      "Agendar",
      "Iniciar",
      "Concluir",
      "Cancelar ordem",
      "Fechar",
    ]) {
      expect(screen.queryByRole("button", { name })).toBeNull();
      expect(screen.queryByRole("link", { name })).toBeNull();
    }
  });

  it("the Technician reads the order of the field: the contact without the e-mail, a way back to his list, and no edition", async () => {
    const order = detail("7", {
      allowed_actions: [],
      contact: {
        id: "k1",
        name: "Helena Prado",
        role_title: "Síndica",
        phone: "5511977776666",
      },
    });
    mockApi({ [HISTORY]: NO_HISTORY, [ONE]: json(200, { data: order }) });
    renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);

    const customer = await screen.findByRole("region", { name: "Cliente" });
    expect(
      within(customer).getByText("Helena Prado (Síndica)"),
    ).toBeInTheDocument();
    expect(within(customer).queryByText(/@/)).toBeNull();
    // the customer is not a link for who cannot read customers
    expect(
      within(customer).queryByRole("link", { name: "Condomínio Aurora" }),
    ).toBeNull();
    expect(within(customer).getByText("Condomínio Aurora")).toBeInTheDocument();
    expect(screen.queryByRole("link", { name: "Editar" })).toBeNull();
    expect(
      screen.getByRole("link", { name: "Voltar para minhas ordens" }),
    ).toHaveAttribute("href", "/my-work");
  });

  it("an order that waits shows why and since when; a cancelled one shows the reason; a closed one says it is read only", async () => {
    mockApi({
      [HISTORY]: NO_HISTORY,
      [ONE]: json(200, {
        data: detail("7", {
          status: "waiting",
          waiting_reason: "awaiting_parts",
          waiting_note: "Capacitor encomendado.",
          status_changed_at: "2026-12-12T12:00:00Z",
        }),
      }),
    });
    const waiting = renderSession(<WorkOrderDetailPage id="7" />, DISPATCHER);
    expect(
      await screen.findByText(/Aguardando peça desde 12\/12\./),
    ).toBeInTheDocument();
    expect(screen.getByText(/Capacitor encomendado\./)).toBeInTheDocument();
    waiting.unmount();

    mockApi({
      [HISTORY]: NO_HISTORY,
      [ONE]: json(200, {
        data: detail("7", {
          status: "cancelled",
          cancelled_at: "2026-12-21T12:00:00Z",
          cancellation_reason: "Cliente desistiu do serviço.",
          allowed_actions: [],
        }),
      }),
    });
    const cancelled = renderSession(<WorkOrderDetailPage id="7" />, DISPATCHER);
    expect(await screen.findByText("Ordem cancelada")).toBeInTheDocument();
    expect(
      screen.getByText("Motivo: Cliente desistiu do serviço."),
    ).toBeInTheDocument();
    cancelled.unmount();

    mockApi({
      [HISTORY]: NO_HISTORY,
      [ONE]: json(200, {
        data: detail("7", {
          status: "closed",
          closed_at: "2026-12-21T12:00:00Z",
          result_summary: "Serviço executado e testado.",
          outcome: "resolved",
          allowed_actions: [],
        }),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, DISPATCHER);
    expect(
      await screen.findByText("Ordem fechada. Ela é somente para consulta."),
    ).toBeInTheDocument();
    const result = screen.getByRole("region", { name: "Resultado" });
    expect(within(result).getByText("Resolvido")).toBeInTheDocument();
    expect(
      within(result).getByText("Serviço executado e testado."),
    ).toBeInTheDocument();
  });

  it("an overdue order says so beside the deadline, and an order with no visit or deadline says that", async () => {
    mockApi({
      [HISTORY]: NO_HISTORY,
      [ONE]: json(200, {
        data: detail("7", {
          is_overdue: true,
          due_at: "2026-12-01T21:00:00Z",
          scheduled_at: null,
        }),
      }),
    });
    renderSession(<WorkOrderDetailPage id="7" />, DISPATCHER);

    const service = await screen.findByRole("region", { name: "Atendimento" });
    expect(within(service).getByText("Atrasada")).toBeInTheDocument();
    expect(within(service).getByText(/Sem data, 60 min/)).toBeInTheDocument();
  });

  it("states: loading, 404 (the same for an order of another company or of another technician) and a failure with a retry", async () => {
    mockApi({ [HISTORY]: NO_HISTORY, [ONE]: problem(404, "not_found") });
    const missing = renderSession(<WorkOrderDetailPage id="7" />, TECHNICIAN);
    expect(screen.getByText("Carregando a ordem")).toBeInTheDocument();
    expect(await screen.findByText("Ordem não encontrada")).toBeInTheDocument();
    expect(
      screen.getByText(/Ela não existe ou não está disponível para você\./),
    ).toBeInTheDocument();
    // the way out of a 404 of the Technician (an order that was reassigned) is his own list
    expect(
      screen.getByRole("link", { name: "Voltar para minhas ordens" }),
    ).toHaveAttribute("href", "/my-work");
    missing.unmount();

    mockApi({ [HISTORY]: NO_HISTORY, [ONE]: problem(500, "internal_error") });
    renderSession(<WorkOrderDetailPage id="7" />, DISPATCHER);
    expect(
      await screen.findByText("Não foi possível carregar a ordem."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Tentar novamente" }),
    ).toBeInTheDocument();
  });
});
