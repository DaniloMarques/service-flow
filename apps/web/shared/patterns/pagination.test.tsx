import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { describe, expect, it, vi } from "vitest";

import type { Schemas } from "@/shared/api-client";
import { expectNoA11yViolations } from "@/test/axe";

import { LoadMore, Pagination } from "./pagination";

const meta = (
  patch: Partial<Schemas["PageMeta"]> = {},
): Schemas["PageMeta"] => ({
  page: 2,
  per_page: 25,
  total: 132,
  last_page: 6,
  from: 26,
  to: 50,
  ...patch,
});

describe("Pagination (offset lists)", () => {
  it("shows the range, the page for assistive technology and a page size select", () => {
    render(
      <Pagination
        meta={meta()}
        onPageChange={vi.fn()}
        onPerPageChange={vi.fn()}
      />,
    );

    expect(
      screen.getByRole("navigation", { name: "Paginação" }),
    ).toBeInTheDocument();
    expect(screen.getByText(/26.50 de 132/)).toBeInTheDocument();
    expect(screen.getByText("Página 2 de 6")).toHaveClass("sr-only");
    const select = screen.getByRole("combobox", { name: "Por página" });
    expect(select).toHaveValue("25");
    expect(
      screen.getAllByRole("option").map((option) => option.textContent),
    ).toEqual(["25", "50", "100"]);
  });

  it("goes to the previous and the next page, and changes the page size", async () => {
    const onPageChange = vi.fn();
    const onPerPageChange = vi.fn();
    render(
      <Pagination
        meta={meta()}
        onPageChange={onPageChange}
        onPerPageChange={onPerPageChange}
      />,
    );

    await userEvent.click(screen.getByRole("button", { name: "Anterior" }));
    await userEvent.click(screen.getByRole("button", { name: "Próxima" }));
    await userEvent.selectOptions(
      screen.getByRole("combobox", { name: "Por página" }),
      "100",
    );

    expect(onPageChange.mock.calls).toEqual([[1], [3]]);
    expect(onPerPageChange).toHaveBeenCalledWith(100);
  });

  it("Anterior is disabled on the first page and Próxima on the last", () => {
    const { rerender } = render(
      <Pagination
        meta={meta({ page: 1, from: 1, to: 25 })}
        onPageChange={vi.fn()}
        onPerPageChange={vi.fn()}
      />,
    );
    expect(screen.getByRole("button", { name: "Anterior" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Próxima" })).toBeEnabled();

    rerender(
      <Pagination
        meta={meta({ page: 6, from: 126, to: 132 })}
        onPageChange={vi.fn()}
        onPerPageChange={vi.fn()}
      />,
    );
    expect(screen.getByRole("button", { name: "Anterior" })).toBeEnabled();
    expect(screen.getByRole("button", { name: "Próxima" })).toBeDisabled();
  });

  it("renders nothing for an empty list and has no accessibility violations otherwise", async () => {
    const { container, rerender } = render(
      <Pagination
        meta={meta({ total: 0, from: null, to: null, last_page: 1, page: 1 })}
        onPageChange={vi.fn()}
        onPerPageChange={vi.fn()}
      />,
    );
    expect(container).toBeEmptyDOMElement();

    rerender(
      <Pagination
        meta={meta()}
        onPageChange={vi.fn()}
        onPerPageChange={vi.fn()}
      />,
    );
    await expectNoA11yViolations(container);
  });
});

describe("LoadMore (cursor lists)", () => {
  it("offers Carregar mais while there is more, busy while it loads, and nothing at the end", async () => {
    const onLoadMore = vi.fn();
    const { container, rerender } = render(
      <LoadMore hasMore loading={false} onLoadMore={onLoadMore} />,
    );

    await userEvent.click(
      screen.getByRole("button", { name: "Carregar mais" }),
    );
    expect(onLoadMore).toHaveBeenCalledOnce();

    rerender(<LoadMore hasMore loading onLoadMore={onLoadMore} />);
    const busy = screen.getByRole("button", { name: "Carregando..." });
    expect(busy).toBeDisabled();
    expect(busy).toHaveAttribute("aria-busy", "true");

    rerender(
      <LoadMore hasMore={false} loading={false} onLoadMore={onLoadMore} />,
    );
    expect(container).toBeEmptyDOMElement();
  });
});
