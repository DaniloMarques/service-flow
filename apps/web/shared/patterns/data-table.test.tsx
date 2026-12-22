import { act, render, screen, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { ApiError } from "@/shared/api-client";
import { expectNoA11yViolations } from "@/test/axe";

import { DataTable, ListCard, type Column } from "./data-table";

type Row = { id: string; number: string; customer: string };

const ROWS: Row[] = [
  { id: "1", number: "OS-2026-000101", customer: "Padaria Sol" },
  { id: "2", number: "OS-2026-000102", customer: "Condomínio Aurora" },
];

const COLUMNS: Column<Row>[] = [
  {
    key: "number",
    header: "Número",
    sortField: "number",
    cell: (row) => <a href={`/work-orders/${row.id}`}>{row.number}</a>,
  },
  { key: "customer", header: "Cliente", cell: (row) => row.customer },
];

function table(
  props: Partial<React.ComponentProps<typeof DataTable<Row>>> = {},
) {
  return (
    <ListCard>
      <DataTable<Row>
        caption="Lista de ordens"
        noun="ordem"
        nounPlural="ordens"
        nounGender="f"
        columns={COLUMNS}
        rows={ROWS}
        rowKey={(row) => row.id}
        loading={false}
        empty={{
          title: "Nenhuma ordem",
          body: "As ordens criadas aparecem aqui.",
          action: <button type="button">Nova ordem</button>,
        }}
        {...props}
      />
    </ListCard>
  );
}

afterEach(() => {
  vi.useRealTimers();
});

describe("DataTable with rows", () => {
  it("is a table with a caption, scoped headers and a link in the first cell", () => {
    render(table());

    const grid = screen.getByRole("table", { name: "Lista de ordens" });
    const headers = within(grid).getAllByRole("columnheader");
    expect(headers.map((h) => h.textContent)).toEqual(["Número", "Cliente"]);
    for (const header of headers)
      expect(header).toHaveAttribute("scope", "col");
    expect(within(grid).getAllByRole("row")).toHaveLength(3);
    expect(
      screen.getByRole("link", { name: "OS-2026-000101" }),
    ).toHaveAttribute("href", "/work-orders/1");
  });

  it("a sortable column is a button with aria-sort and flips the direction on each click", async () => {
    const onSortChange = vi.fn();
    const { rerender } = render(table({ sort: "-created_at", onSortChange }));
    const header = screen.getByRole("columnheader", { name: /Número/ });
    expect(header).toHaveAttribute("aria-sort", "none");

    await userEvent.click(
      screen.getByRole("button", { name: "Ordenar por Número" }),
    );
    expect(onSortChange).toHaveBeenLastCalledWith("number");

    rerender(table({ sort: "number", onSortChange }));
    expect(
      screen.getByRole("columnheader", { name: /Número/ }),
    ).toHaveAttribute("aria-sort", "ascending");
    await userEvent.click(
      screen.getByRole("button", { name: "Ordenar por Número" }),
    );
    expect(onSortChange).toHaveBeenLastCalledWith("-number");

    rerender(table({ sort: "-number", onSortChange }));
    expect(
      screen.getByRole("columnheader", { name: /Número/ }),
    ).toHaveAttribute("aria-sort", "descending");
    // a column without sortField is plain text
    expect(
      screen.getByRole("columnheader", { name: "Cliente" }),
    ).not.toHaveAttribute("aria-sort");
  });

  it("marks the table busy while the next page is fetched, and renders a stacked item for a narrow screen", () => {
    const { container } = render(
      table({
        refreshing: true,
        mobileItem: (row) => <strong>{row.customer} (item)</strong>,
      }),
    );

    expect(container.querySelector("[aria-busy='true']")).not.toBeNull();
    expect(screen.getByText("Padaria Sol (item)")).toBeInTheDocument();
  });

  it("text of a record is shown as text: HTML in a name is never executed (BR-SEC-05, AC-SEC-12-02)", () => {
    const hostile =
      '<img src=x onerror="window.__xss = 1"><script>window.__xss = 1</script>';
    const { container } = render(
      table({
        rows: [{ id: "9", number: "OS-2026-000109", customer: hostile }],
      }),
    );

    expect(screen.getByText(hostile)).toBeInTheDocument();
    expect(container.querySelector("script, img")).toBeNull();
    expect((window as unknown as { __xss?: number }).__xss).toBeUndefined();
  });

  it("has no automatic accessibility violations", async () => {
    const { container } = render(table());
    await expectNoA11yViolations(container);
  });
});

describe("DataTable states (wireframes 2.2, design-system 11)", () => {
  it("loading: a status region says what loads, and the skeleton only appears after 300 ms", () => {
    vi.useFakeTimers();
    render(table({ loading: true, rows: undefined }));

    const region = screen.getByRole("status");
    expect(region).toHaveTextContent("Carregando ordens");
    expect(region).toHaveAttribute("aria-busy", "true");
    expect(region.querySelectorAll("[aria-hidden='true']")).toHaveLength(0);

    act(() => {
      vi.advanceTimersByTime(299);
    });
    expect(region.querySelectorAll("[aria-hidden='true']")).toHaveLength(0);

    act(() => {
      vi.advanceTimersByTime(2);
    });
    expect(
      region.querySelectorAll("[aria-hidden='true']").length,
    ).toBeGreaterThan(8);
    expect(screen.queryByRole("table")).toBeNull();
  });

  it("a fast answer never flashes the skeleton", () => {
    vi.useFakeTimers();
    const { rerender } = render(table({ loading: true, rows: undefined }));
    act(() => {
      vi.advanceTimersByTime(100);
    });
    rerender(table());
    act(() => {
      vi.advanceTimersByTime(1000);
    });

    expect(screen.getByRole("table")).toBeInTheDocument();
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("error: a banner with the sentence of the status, the request code and Tentar novamente", async () => {
    const onRetry = vi.fn();
    const error = new ApiError({
      status: 500,
      code: "internal_error",
      message: "SQLSTATE[42P01] relation does not exist",
      requestId: "req-77",
    });
    render(table({ rows: undefined, error, onRetry }));

    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent("Não foi possível carregar ordens.");
    expect(alert).toHaveTextContent("Código: req-77");
    expect(alert).not.toHaveTextContent("SQLSTATE");

    await userEvent.click(
      screen.getByRole("button", { name: "Tentar novamente" }),
    );
    expect(onRetry).toHaveBeenCalledOnce();
  });

  it("a 403 on a list says it is a permission matter, a network failure says to check the connection", () => {
    const { rerender } = render(
      table({
        rows: undefined,
        error: new ApiError({ status: 403, code: "forbidden", message: "x" }),
      }),
    );
    expect(screen.getByRole("alert")).toHaveTextContent(
      "Seu perfil não permite esta ação.",
    );

    rerender(
      table({ rows: undefined, error: ApiError.network(new Error("offline")) }),
    );
    expect(screen.getByRole("alert")).toHaveTextContent("Verifique a conexão");
  });

  it("empty (first use): title, one sentence and the one button, no filters offered", () => {
    render(table({ rows: [] }));

    expect(
      screen.getByRole("heading", { name: "Nenhuma ordem" }),
    ).toBeInTheDocument();
    expect(
      screen.getByText("As ordens criadas aparecem aqui."),
    ).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Nova ordem" }),
    ).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Limpar filtros" })).toBeNull();
    expect(screen.queryByRole("table")).toBeNull();
  });

  it("no result of the filters: the noun follows the list and Limpar filtros is offered", async () => {
    const onClearFilters = vi.fn();
    render(table({ rows: [], filtersActive: true, onClearFilters }));

    expect(
      screen.getByRole("heading", { name: "Nenhuma ordem com esses filtros" }),
    ).toBeInTheDocument();
    expect(screen.queryByText("As ordens criadas aparecem aqui.")).toBeNull();

    await userEvent.click(
      screen.getByRole("button", { name: "Limpar filtros" }),
    );
    expect(onClearFilters).toHaveBeenCalledOnce();
  });

  it("every state is free of automatic accessibility violations", async () => {
    const error = new ApiError({
      status: 500,
      code: "internal_error",
      message: "x",
    });
    for (const props of [
      { rows: [] as Row[] },
      { rows: [] as Row[], filtersActive: true, onClearFilters: vi.fn() },
      { rows: undefined, error, onRetry: vi.fn() },
      { rows: undefined, loading: true },
    ]) {
      const { container, unmount } = render(table(props));
      await expectNoA11yViolations(container);
      unmount();
    }
  });
});
