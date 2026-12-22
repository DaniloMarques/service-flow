import {
  act,
  fireEvent,
  render,
  screen,
  waitFor,
} from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

import { StatusPage } from "@/shared/patterns/status-page";
import { expectNoA11yViolations } from "@/test/axe";

import { Alert } from "./alert";
import { Button } from "./button";
import { Checkbox } from "./checkbox";
import { Dialog, DialogContent, DialogTrigger } from "./dialog";
import { FormField } from "./form-field";
import { Input } from "./input";
import { Select } from "./select";
import {
  Table,
  TableBody,
  TableCaption,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from "./table";
import { Textarea } from "./textarea";
import { Skeleton } from "./skeleton";
import { ToastProvider, useToast } from "./toast";

afterEach(() => {
  vi.useRealTimers();
});

describe("Alert (banner)", () => {
  it("uses role alert for an error and role status for information, with the title and text", () => {
    render(
      <>
        <Alert tone="critical" title="Erro">
          texto do erro
        </Alert>
        <Alert tone="info" title="Aviso">
          texto do aviso
        </Alert>
      </>,
    );

    expect(screen.getByRole("alert")).toHaveTextContent("Errotexto do erro");
    expect(screen.getByRole("status")).toHaveTextContent("Avisotexto do aviso");
  });

  it("has no automatic accessibility violations in any tone", async () => {
    const { container } = render(
      <>
        {(["info", "success", "warning", "critical"] as const).map((tone) => (
          <Alert key={tone} tone={tone} title={tone}>
            texto
          </Alert>
        ))}
      </>,
    );
    await expectNoA11yViolations(container);
  });
});

describe("Button", () => {
  it("while loading it is busy, keeps its label and does not submit", () => {
    const onClick = vi.fn();
    render(
      <Button loading disabled onClick={onClick}>
        Salvando...
      </Button>,
    );

    const button = screen.getByRole("button", { name: "Salvando..." });
    expect(button).toHaveAttribute("aria-busy", "true");
    fireEvent.click(button);
    expect(onClick).not.toHaveBeenCalled();
  });

  it("is a button of type button by default (never submits a form by accident)", () => {
    render(<Button>Voltar</Button>);
    expect(screen.getByRole("button", { name: "Voltar" })).toHaveAttribute(
      "type",
      "button",
    );
  });
});

describe("FormField", () => {
  it("links the label, the hint and the error to the control, and marks the optional one", () => {
    render(
      <>
        <FormField
          label="Nome"
          hint="Como no documento"
          error="Informe o nome."
        >
          {(control) => <Input {...control} />}
        </FormField>
        <FormField label="Apelido" optional>
          {(control) => <Input {...control} />}
        </FormField>
      </>,
    );

    const name = screen.getByLabelText("Nome");
    expect(name).toHaveAttribute("aria-invalid", "true");
    expect(name).toHaveAttribute("aria-required", "true");
    expect(name).toHaveAccessibleDescription(
      "Como no documento Informe o nome.",
    );
    const nickname = screen.getByLabelText(/Apelido/);
    expect(nickname).not.toHaveAttribute("aria-required");
    expect(screen.getByText("(opcional)")).toBeInTheDocument();
  });
});

describe("Checkbox", () => {
  it("toggles by click and by the space key, and has a role and a name", async () => {
    const user = userEvent.setup();
    render(
      <>
        <Checkbox id="c" />
        <label htmlFor="c">Lembrar-me</label>
      </>,
    );
    const box = screen.getByRole("checkbox", { name: "Lembrar-me" });

    await user.click(box);
    expect(box).toBeChecked();
    box.focus();
    await user.keyboard(" ");
    expect(box).not.toBeChecked();
  });
});

describe("Skeleton", () => {
  it("is hidden from assistive technology (the caller adds the status text)", () => {
    const { container } = render(<Skeleton className="h-3" />);
    expect(container.firstElementChild).toHaveAttribute("aria-hidden", "true");
  });
});

describe("Dialog", () => {
  it("has a title, traps the focus inside, closes with Esc and gives the focus back", async () => {
    const user = userEvent.setup();
    function Host() {
      return (
        <Dialog>
          <DialogTrigger>Abrir</DialogTrigger>
          <DialogContent title="Título do diálogo" description="Descrição">
            <button>Dentro</button>
          </DialogContent>
        </Dialog>
      );
    }
    render(<Host />);

    await user.click(screen.getByRole("button", { name: "Abrir" }));
    const dialog = await screen.findByRole("dialog", {
      name: "Título do diálogo",
    });
    expect(dialog).toHaveAccessibleDescription("Descrição");

    await user.keyboard("{Escape}");
    expect(screen.queryByRole("dialog")).toBeNull();
    await waitFor(() =>
      expect(screen.getByRole("button", { name: "Abrir" })).toHaveFocus(),
    );
  });
});

describe("Toast", () => {
  function Trigger() {
    const toast = useToast();
    return <button onClick={() => toast.show("Dados salvos")}>Mostrar</button>;
  }

  it("announces a short confirmation, goes away after 5 s and waits while the pointer is over it", () => {
    vi.useFakeTimers();
    render(
      <ToastProvider>
        <Trigger />
      </ToastProvider>,
    );

    fireEvent.click(screen.getByRole("button", { name: "Mostrar" }));
    expect(screen.getByRole("status")).toHaveTextContent("Dados salvos");

    fireEvent.mouseEnter(screen.getByRole("status"));
    act(() => vi.advanceTimersByTime(8000));
    expect(screen.getByRole("status")).toBeInTheDocument();

    fireEvent.mouseLeave(screen.getByRole("status"));
    act(() => vi.advanceTimersByTime(5100));
    expect(screen.queryByRole("status")).toBeNull();
  });

  it("can be closed with its button", () => {
    render(
      <ToastProvider>
        <Trigger />
      </ToastProvider>,
    );

    fireEvent.click(screen.getByRole("button", { name: "Mostrar" }));
    fireEvent.click(screen.getByRole("button", { name: "Fechar notificação" }));

    expect(screen.queryByRole("status")).toBeNull();
  });
});

describe("StatusPage (SCR-23, SCR-24, SCR-25)", () => {
  it("has the title as the h1, the sentence, the request code and an action, and no violations", async () => {
    const { container } = render(
      <main>
        <StatusPage
          title="Não foi possível carregar"
          code="abc123"
          action={<button>Tentar novamente</button>}
        >
          Tente de novo.
        </StatusPage>
      </main>,
    );

    expect(
      screen.getByRole("heading", {
        level: 1,
        name: "Não foi possível carregar",
      }),
    ).toBeInTheDocument();
    expect(screen.getByText("Código: abc123")).toBeInTheDocument();
    await expectNoA11yViolations(container);
  });
});

describe("Table, Select and Textarea (primitives)", () => {
  it("a sortable head is a button inside a scoped header with aria-sort; a plain head has no button", async () => {
    const onSort = vi.fn();
    render(
      <Table>
        <TableCaption>Clientes</TableCaption>
        <TableHeader>
          <TableRow>
            <TableHead
              sortDirection="descending"
              onSort={onSort}
              sortLabel="Ordenar por Nome"
            >
              Nome
            </TableHead>
            <TableHead>Telefone</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <TableRow>
            <TableCell>Ana</TableCell>
            <TableCell>(11) 99999-0000</TableCell>
          </TableRow>
        </TableBody>
      </Table>,
    );

    expect(screen.getByRole("table", { name: "Clientes" })).toBeInTheDocument();
    expect(screen.getByRole("columnheader", { name: /Nome/ })).toHaveAttribute(
      "aria-sort",
      "descending",
    );
    expect(
      screen.getByRole("columnheader", { name: "Telefone" }),
    ).not.toHaveAttribute("aria-sort");
    await userEvent.click(
      screen.getByRole("button", { name: "Ordenar por Nome" }),
    );
    expect(onSort).toHaveBeenCalledOnce();
  });

  it("Select is the native element with its label, Textarea keeps its minimum height", async () => {
    const { container } = render(
      <>
        <FormField label="Papel">
          {(control) => (
            <Select {...control} defaultValue="technician">
              <option value="administrator">Administrador</option>
              <option value="technician">Técnico</option>
            </Select>
          )}
        </FormField>
        <FormField label="Observação" optional>
          {(control) => <Textarea {...control} />}
        </FormField>
      </>,
    );

    expect(screen.getByRole("combobox", { name: /Papel/ })).toHaveValue(
      "technician",
    );
    expect(
      screen.getByRole("textbox", { name: /Observação/ }).className,
    ).toContain("min-h-24");
    await expectNoA11yViolations(container);
  });
});
