import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import * as React from "react";
import { describe, expect, it, vi } from "vitest";

import { ApiError } from "@/shared/api-client";
import { expectNoA11yViolations } from "@/test/axe";

import { ConfirmDialog } from "./confirm-dialog";

function Harness(
  props: Partial<React.ComponentProps<typeof ConfirmDialog>> & {
    onConfirm?: React.ComponentProps<typeof ConfirmDialog>["onConfirm"];
  },
) {
  const [open, setOpen] = React.useState(false);
  return (
    <>
      <button type="button" onClick={() => setOpen(true)}>
        Arquivar
      </button>
      <ConfirmDialog
        open={open}
        onOpenChange={setOpen}
        title='Arquivar "Condomínio Aurora"?'
        description="O cliente some das listas. O histórico das ordens fica."
        confirmLabel="Arquivar cliente"
        destructive
        onConfirm={vi.fn()}
        {...props}
      />
    </>
  );
}

async function openDialog() {
  await userEvent.click(screen.getByRole("button", { name: "Arquivar" }));
  return screen.findByRole("alertdialog");
}

describe("ConfirmDialog (DLG-05, DLG-08)", () => {
  it("is an alertdialog named by the title and described by the consequence", async () => {
    render(<Harness />);
    const dialog = await openDialog();

    expect(dialog).toHaveAccessibleName('Arquivar "Condomínio Aurora"?');
    expect(dialog).toHaveAccessibleDescription(
      "O cliente some das listas. O histórico das ordens fica.",
    );
  });

  it("starts the focus on Voltar, never on the destructive button, and Voltar leaves", async () => {
    render(<Harness />);
    await openDialog();

    expect(screen.getByRole("button", { name: "Voltar" })).toHaveFocus();
    expect(
      screen.getByRole("button", { name: "Arquivar cliente" }),
    ).not.toHaveFocus();

    await userEvent.click(screen.getByRole("button", { name: "Voltar" }));
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    // the focus goes back to the button that opened the dialog
    await waitFor(() =>
      expect(screen.getByRole("button", { name: "Arquivar" })).toHaveFocus(),
    );
  });

  it("Esc leaves and a click outside does not", async () => {
    render(<Harness />);
    await openDialog();

    // A press on the scrim behind the dialog
    await userEvent.pointer({
      target: document.querySelector<HTMLElement>(
        "[data-state='open'].fixed.inset-0",
      )!,
      keys: "[MouseLeft]",
    });
    expect(screen.getByRole("alertdialog")).toBeInTheDocument();

    await userEvent.keyboard("{Escape}");
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
  });

  it("the way out is Voltar and the button repeats verb and object, in the critical color", async () => {
    render(<Harness />);
    await openDialog();

    expect(screen.queryByRole("button", { name: /^Cancelar$/ })).toBeNull();
    expect(
      screen.getByRole("button", { name: "Arquivar cliente" }).className,
    ).toContain("bg-action-critical-bg");
  });

  it("confirms: busy and disabled while it works, then closes", async () => {
    let finish!: () => void;
    const onConfirm = vi.fn(
      () => new Promise<void>((resolve) => (finish = resolve)),
    );
    render(<Harness onConfirm={onConfirm} confirmingLabel="Arquivando..." />);
    await openDialog();

    await userEvent.click(
      screen.getByRole("button", { name: "Arquivar cliente" }),
    );

    const busy = await screen.findByRole("button", { name: "Arquivando..." });
    expect(busy).toBeDisabled();
    expect(busy).toHaveAttribute("aria-busy", "true");
    expect(screen.getByRole("button", { name: "Voltar" })).toBeDisabled();
    await userEvent.keyboard("{Escape}");
    expect(screen.getByRole("alertdialog")).toBeInTheDocument();

    finish();
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());
    expect(onConfirm).toHaveBeenCalledWith(null);
  });

  it("a 409 stays inside as the conflict sentence, with Recarregar, and the dialog stays open", async () => {
    const onReload = vi.fn();
    const onConfirm = vi.fn().mockRejectedValue(
      new ApiError({
        status: 409,
        // a conflict with no member of its own (the customer that has open orders is the "blocked" banner, with its list)
        code: "work_order_version_conflict",
        message: "x",
      }),
    );
    render(<Harness onConfirm={onConfirm} onReload={onReload} />);
    await openDialog();
    await userEvent.click(
      screen.getByRole("button", { name: "Arquivar cliente" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "O item mudou enquanto você o via.",
    );
    expect(screen.getByRole("alertdialog")).toBeInTheDocument();
    expect(
      screen.getByRole("button", { name: "Arquivar cliente" }),
    ).toBeEnabled();

    await userEvent.click(screen.getByRole("button", { name: "Recarregar" }));
    expect(onReload).toHaveBeenCalledOnce();
  });

  it.each([
    [403, "Seu perfil não permite esta ação."],
    [404, "Não encontramos este item."],
    [429, "Muitas tentativas"],
  ])("a %i shows its own sentence inside the dialog", async (status, text) => {
    const onConfirm = vi.fn().mockRejectedValue(
      new ApiError({
        status,
        code: "x",
        message: "x",
        retryAfterSeconds: 30,
      }),
    );
    render(<Harness onConfirm={onConfirm} />);
    await openDialog();
    await userEvent.click(
      screen.getByRole("button", { name: "Arquivar cliente" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(text);
  });
});

describe("ConfirmDialog with a written justification (DLG-05)", () => {
  const reason = { minLength: 10 };

  it("starts the focus on the field, asks for at least 10 characters and does not send less", async () => {
    const onConfirm = vi.fn();
    render(
      <Harness
        title="Cancelar a ordem OS-2026-000123?"
        confirmLabel="Cancelar ordem"
        reason={reason}
        onConfirm={onConfirm}
      />,
    );
    await openDialog();

    const field = screen.getByRole("textbox", { name: /Motivo/ });
    expect(field).toHaveFocus();
    expect(screen.getByText("Mínimo de 10 caracteres")).toBeInTheDocument();

    await userEvent.type(field, "curto");
    await userEvent.click(
      screen.getByRole("button", { name: "Cancelar ordem" }),
    );

    expect(onConfirm).not.toHaveBeenCalled();
    expect(field).toHaveAttribute("aria-invalid", "true");
    expect(
      screen.getByText("Escreva pelo menos 10 caracteres."),
    ).toBeInTheDocument();
    expect(field).toHaveFocus();
  });

  it("sends the trimmed justification and keeps it out of the next dialog", async () => {
    const onConfirm = vi.fn().mockResolvedValue(undefined);
    render(
      <Harness
        confirmLabel="Cancelar ordem"
        reason={reason}
        onConfirm={onConfirm}
      />,
    );
    await openDialog();

    await userEvent.type(
      screen.getByRole("textbox", { name: /Motivo/ }),
      "  cliente desistiu do serviço  ",
    );
    await userEvent.click(
      screen.getByRole("button", { name: "Cancelar ordem" }),
    );

    await waitFor(() =>
      expect(onConfirm).toHaveBeenCalledWith("cliente desistiu do serviço"),
    );
    await waitFor(() => expect(screen.queryByRole("alertdialog")).toBeNull());

    await openDialog();
    expect(screen.getByRole("textbox", { name: /Motivo/ })).toHaveValue("");
  });

  it("keeps what was typed when the request fails", async () => {
    const onConfirm = vi
      .fn()
      .mockRejectedValue(ApiError.network(new Error("offline")));
    render(<Harness reason={reason} onConfirm={onConfirm} />);
    await openDialog();
    await userEvent.type(
      screen.getByRole("textbox", { name: /Motivo/ }),
      "motivo bem explicado",
    );
    await userEvent.click(
      screen.getByRole("button", { name: "Arquivar cliente" }),
    );

    expect(await screen.findByRole("alert")).toHaveTextContent(
      "Não foi possível conectar",
    );
    expect(screen.getByRole("textbox", { name: /Motivo/ })).toHaveValue(
      "motivo bem explicado",
    );
  });

  it("has no automatic accessibility violations", async () => {
    render(<Harness reason={reason} />);
    const dialog = await openDialog();
    await expectNoA11yViolations(dialog);
  });
});
