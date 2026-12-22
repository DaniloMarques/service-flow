import { screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import * as React from "react";
import { afterEach, describe, expect, it, vi } from "vitest";

import { expectNoA11yViolations } from "@/test/axe";
import { mockApi } from "@/test/fixtures";
import { renderSession } from "@/test/render";

import { CustomerCombobox, type ChosenCustomer } from "./customer-combobox";
import { page } from "./test-data";

afterEach(() => {
  vi.unstubAllGlobals();
});

const CUSTOMERS = page([
  {
    id: "c1",
    name: "Condomínio Aurora",
    trade_name: null,
    type: "company",
    phone: "5511988887777",
    email: "a@exemplo.test",
    archived_at: null,
  },
  {
    id: "c2",
    name: "Aurora Bakery",
    trade_name: null,
    type: "company",
    phone: null,
    email: "b@exemplo.test",
    archived_at: null,
  },
]);

function Harness({
  onChange,
}: {
  onChange?: (value: ChosenCustomer | null) => void;
}) {
  const [value, setValue] = React.useState<ChosenCustomer | null>(null);
  return (
    <>
      <label htmlFor="customer">Cliente</label>
      <CustomerCombobox
        id="customer"
        value={value}
        onChange={(next) => {
          setValue(next);
          onChange?.(next);
        }}
      />
    </>
  );
}

describe("combobox de cliente", () => {
  it("asks for nothing before two letters, then lists the matches with phone and e-mail, and is accessible", async () => {
    const calls = mockApi({ "GET /api/v1/customers": CUSTOMERS });
    const user = userEvent.setup();
    const { container } = renderSession(<Harness />);

    const field = screen.getByRole("combobox", { name: "Cliente" });
    await user.type(field, "a");
    expect(screen.queryByRole("listbox")).toBeNull();
    expect(calls).toHaveLength(0);

    await user.type(field, "u");
    const options = await screen.findAllByRole("option");
    expect(options).toHaveLength(2);
    expect(options[0]).toHaveTextContent("Condomínio Aurora");
    expect(options[0]).toHaveTextContent("(11) 98888-7777 · a@exemplo.test");
    expect(field).toHaveAttribute("aria-expanded", "true");
    expect(field).toHaveAttribute(
      "aria-controls",
      screen.getByRole("listbox").id,
    );
    expect(screen.getByRole("status")).toHaveTextContent("2 resultados");
    await expectNoA11yViolations(container);
  });

  it("the keyboard moves through the options, Enter chooses, and the choice is the name in the field", async () => {
    mockApi({ "GET /api/v1/customers": CUSTOMERS });
    const onChange = vi.fn();
    const user = userEvent.setup();
    renderSession(<Harness onChange={onChange} />);

    const field = screen.getByRole("combobox", { name: "Cliente" });
    await user.type(field, "aur");
    await screen.findAllByRole("option");
    await user.keyboard("{ArrowDown}");
    expect(field).toHaveAttribute(
      "aria-activedescendant",
      screen.getAllByRole("option")[1]!.id,
    );
    await user.keyboard("{Enter}");

    expect(onChange).toHaveBeenLastCalledWith({
      id: "c2",
      name: "Aurora Bakery",
    });
    expect(field).toHaveValue("Aurora Bakery");
    expect(screen.queryByRole("listbox")).toBeNull();
  });

  it("clicking an option chooses it; typing again clears the choice; Escape closes the list", async () => {
    mockApi({ "GET /api/v1/customers": CUSTOMERS });
    const onChange = vi.fn();
    const user = userEvent.setup();
    renderSession(<Harness onChange={onChange} />);

    const field = screen.getByRole("combobox", { name: "Cliente" });
    await user.type(field, "aur");
    await user.click(
      await screen.findByRole("option", { name: /Condomínio Aurora/ }),
    );
    expect(onChange).toHaveBeenLastCalledWith({
      id: "c1",
      name: "Condomínio Aurora",
    });

    await user.type(field, "x");
    expect(onChange).toHaveBeenLastCalledWith(null);

    await user.clear(field);
    await user.type(field, "aur");
    await screen.findAllByRole("option");
    await user.keyboard("{Escape}");
    expect(screen.queryByRole("listbox")).toBeNull();
  });

  it("says when nothing matches", async () => {
    mockApi({ "GET /api/v1/customers": page([]) });
    const user = userEvent.setup();
    renderSession(<Harness />);

    await user.type(screen.getByRole("combobox", { name: "Cliente" }), "zzz");

    expect(
      await screen.findByText("Nenhum cliente encontrado."),
    ).toBeInTheDocument();
    await waitFor(() =>
      expect(screen.getByRole("status")).toHaveTextContent("0 resultados"),
    );
  });
});
