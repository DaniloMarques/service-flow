import { act, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";

import { FilterChips, FilterMenu, SearchField } from "./list-toolbar";

afterEach(() => {
  vi.useRealTimers();
});

describe("SearchField", () => {
  it("has a label for assistive technology (the placeholder is not a label) and a search landmark", () => {
    render(
      <SearchField
        label="Buscar clientes"
        value=""
        onSearch={vi.fn()}
        placeholder="Nome ou e-mail"
      />,
    );

    expect(screen.getByRole("search")).toBeInTheDocument();
    expect(
      screen.getByRole("searchbox", { name: "Buscar clientes" }),
    ).toHaveAttribute("placeholder", "Nome ou e-mail");
  });

  it("searches after a pause in typing, once, with the final text", () => {
    vi.useFakeTimers();
    const onSearch = vi.fn();
    render(<SearchField label="Buscar" value="" onSearch={onSearch} />);
    const box = screen.getByRole("searchbox");

    act(() => {
      for (const text of ["p", "pa", "pad"]) {
        // fireEvent-like input without waiting for timers
        const setter = Object.getOwnPropertyDescriptor(
          HTMLInputElement.prototype,
          "value",
        )!.set!;
        setter.call(box, text);
        box.dispatchEvent(new Event("input", { bubbles: true }));
      }
    });
    expect(onSearch).not.toHaveBeenCalled();

    act(() => {
      vi.advanceTimersByTime(300);
    });
    expect(onSearch).toHaveBeenCalledOnce();
    expect(onSearch).toHaveBeenCalledWith("pad");
  });

  it("Enter searches at once and a value that did not change does not search again", async () => {
    const onSearch = vi.fn();
    render(<SearchField label="Buscar" value="padaria" onSearch={onSearch} />);

    const box = screen.getByRole("searchbox");
    await userEvent.type(box, "{Enter}");
    expect(onSearch).not.toHaveBeenCalled();

    await userEvent.type(box, " sol{Enter}");
    expect(onSearch).toHaveBeenCalledWith("padaria sol");
  });

  it("takes the new value when the URL changes from outside (clear filters, back button)", () => {
    const { rerender } = render(
      <SearchField label="Buscar" value="padaria" onSearch={vi.fn()} />,
    );
    expect(screen.getByRole("searchbox")).toHaveValue("padaria");

    rerender(<SearchField label="Buscar" value="" onSearch={vi.fn()} />);
    expect(screen.getByRole("searchbox")).toHaveValue("");
  });
});

describe("FilterMenu", () => {
  const options = [
    { value: "open", label: "Aberta" },
    { value: "waiting", label: "Aguardando" },
  ];

  it("opens a menu of checkable options, shows the count and reports the new selection", async () => {
    const onChange = vi.fn();
    render(
      <FilterMenu
        label="Status"
        options={options}
        selected={["open"]}
        onChange={onChange}
      />,
    );

    const trigger = screen.getByRole("button", { name: "Status (1)" });
    await userEvent.click(trigger);

    const aberta = screen.getByRole("menuitemcheckbox", { name: "Aberta" });
    expect(aberta).toHaveAttribute("aria-checked", "true");
    await userEvent.click(
      screen.getByRole("menuitemcheckbox", { name: "Aguardando" }),
    );
    expect(onChange).toHaveBeenLastCalledWith(["open", "waiting"]);

    await userEvent.click(aberta);
    expect(onChange).toHaveBeenLastCalledWith([]);
  });

  it("keeps the menu open while options are toggled and closes with Esc, returning the focus to the button", async () => {
    render(
      <FilterMenu
        label="Status"
        options={options}
        selected={[]}
        onChange={vi.fn()}
      />,
    );
    const trigger = screen.getByRole("button", { name: "Status" });

    await userEvent.click(trigger);
    await userEvent.click(
      screen.getByRole("menuitemcheckbox", { name: "Aberta" }),
    );
    expect(screen.getByRole("menu")).toBeInTheDocument();

    await userEvent.keyboard("{Escape}");
    expect(screen.queryByRole("menu")).toBeNull();
    expect(trigger).toHaveFocus();
  });
});

describe("FilterChips", () => {
  it("lists the applied filters, removes one or all, and renders nothing without filters", async () => {
    const onRemove = vi.fn();
    const onClear = vi.fn();
    const { container, rerender } = render(
      <FilterChips
        chips={[
          { key: "status", label: "Status: Aguardando" },
          { key: "search", label: "Busca: padaria" },
        ]}
        onRemove={onRemove}
        onClear={onClear}
      />,
    );

    expect(
      screen.getByRole("group", { name: "Filtros aplicados" }),
    ).toBeInTheDocument();
    await userEvent.click(
      screen.getByRole("button", { name: "Remover filtro Status: Aguardando" }),
    );
    expect(onRemove).toHaveBeenCalledWith("status");

    await userEvent.click(
      screen.getByRole("button", { name: "Limpar filtros" }),
    );
    expect(onClear).toHaveBeenCalledOnce();

    await expectNoA11yViolations(container);

    rerender(<FilterChips chips={[]} onRemove={onRemove} onClear={onClear} />);
    expect(container).toBeEmptyDOMElement();
  });
});
