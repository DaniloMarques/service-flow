"use client";

import * as React from "react";

import { m } from "@/shared/i18n";
import { Button } from "@/shared/ui/button";
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogFooter,
} from "@/shared/ui/dialog";

type FormDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  title: string;
  description?: string;
  submitLabel?: string;
  submittingLabel?: string;
  submitting?: boolean;
  /** True when the person has typed something: a click outside no longer closes the dialog */
  dirty?: boolean;
  onSubmit: (event: React.FormEvent<HTMLFormElement>) => void;
  children: React.ReactNode;
};

/**
 * Modal with a short form (contato, endereço, serviço, técnico, DLG-01 to DLG-04, DLG-09 to
 * DLG-11). It gives the frame: title, `Esc` and "Voltar" to leave, the primary button last, disabled with "Salvando..."
 * while it sends. The form itself (react-hook-form, feedback) is the caller's, so the dialog stays a frame.
 */
export function FormDialog({
  open,
  onOpenChange,
  title,
  description,
  submitLabel = m.dialog.save,
  submittingLabel = m.dialog.saving,
  submitting = false,
  dirty = false,
  onSubmit,
  children,
}: FormDialogProps) {
  const opener = React.useRef<HTMLElement | null>(null);

  // The element that opened the dialog gets the focus back when it closes
  React.useLayoutEffect(() => {
    if (open) opener.current = document.activeElement as HTMLElement | null;
  }, [open]);

  return (
    <Dialog
      open={open}
      onOpenChange={(next) => !submitting && onOpenChange(next)}
    >
      <DialogContent
        title={title}
        description={description}
        onInteractOutside={(event) => {
          if (dirty || submitting) event.preventDefault();
        }}
        onCloseAutoFocus={(event) => {
          event.preventDefault();
          opener.current?.focus();
        }}
      >
        <form
          onSubmit={onSubmit}
          noValidate
          className="mt-3 flex flex-col gap-4"
        >
          {children}
          <DialogFooter className="-mx-4 mt-0 -mb-4">
            <DialogClose asChild>
              <Button variant="secondary" disabled={submitting}>
                {m.dialog.back}
              </Button>
            </DialogClose>
            <Button
              type="submit"
              variant="primary"
              loading={submitting}
              disabled={submitting}
            >
              {submitting ? submittingLabel : submitLabel}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
