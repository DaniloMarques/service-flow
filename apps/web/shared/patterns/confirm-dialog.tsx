"use client";

import * as React from "react";

import { m } from "@/shared/i18n";
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
} from "@/shared/ui/alert-dialog";
import { Button } from "@/shared/ui/button";
import { DialogFooter } from "@/shared/ui/dialog";
import { FormField } from "@/shared/ui/form-field";
import { Textarea } from "@/shared/ui/textarea";

import { FormProblemAlert, toProblem, type Problem } from "./form-problem";

type ConfirmDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** "Arquivar cliente?" : verb and object */
  title: string;
  /** What happens and whether it can be undone, in one or two sentences */
  description: string;
  /** Repeats verb and object: "Cancelar ordem". The way out is always "Voltar", never "Cancelar" */
  confirmLabel: string;
  confirmingLabel?: string;
  /** Destructive actions use the critical button and start with the focus on "Voltar" */
  destructive?: boolean;
  /** A written justification, when the rule asks for one (DLG-05: cancelar ordem, mínimo de 10 caracteres) */
  reason?: { label?: string; minLength: number };
  /** Resolves when done (the dialog closes); a rejection stays inside as a banner and keeps what was typed */
  onConfirm: (reason: string | null) => Promise<void> | void;
  onReload?: () => void;
  /** Something the person must read or choose before confirming (the new primary contact of DLG-08) */
  children?: React.ReactNode;
  /** Keeps "confirm" off until what `children` asks for is filled in */
  confirmDisabled?: boolean;
};

/**
 * Confirmation dialog (DLG-05, DLG-08): `role="alertdialog"`, focus trapped,
 * `Esc` and "Voltar" leave, clicking outside does not. Focus starts on "Voltar", or on the justification field when there
 * is one, never on the destructive button. The button is disabled while it works; a failure shows as
 * a banner with the right sentence (409: "mudou enquanto você via") and the dialog stays open.
 */
export function ConfirmDialog({
  open,
  onOpenChange,
  title,
  description,
  confirmLabel,
  confirmingLabel = m.dialog.confirming,
  destructive = false,
  reason,
  onConfirm,
  onReload,
  children,
  confirmDisabled = false,
}: ConfirmDialogProps) {
  const [text, setText] = React.useState("");
  const [touched, setTouched] = React.useState(false);
  const [busy, setBusy] = React.useState(false);
  const [problem, setProblem] = React.useState<Problem | null>(null);
  const cancelRef = React.useRef<HTMLButtonElement>(null);
  const opener = React.useRef<HTMLElement | null>(null);

  // The element that opened the dialog gets the focus back when it closes. Taken in a layout effect, which
  // runs before the focus moves into the dialog.
  React.useLayoutEffect(() => {
    if (open) opener.current = document.activeElement as HTMLElement | null;
  }, [open]);
  const reasonRef = React.useRef<HTMLTextAreaElement>(null);

  const tooShort = reason ? text.trim().length < reason.minLength : false;
  const showError = reason && touched && tooShort;

  function reset(next: boolean) {
    if (busy) return;
    if (!next) {
      setText("");
      setTouched(false);
      setProblem(null);
    }
    onOpenChange(next);
  }

  async function confirm() {
    if (reason && tooShort) {
      setTouched(true);
      reasonRef.current?.focus();
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      await onConfirm(reason ? text.trim() : null);
      setText("");
      setTouched(false);
      onOpenChange(false);
    } catch (error) {
      setProblem(toProblem(error));
    } finally {
      setBusy(false);
    }
  }

  return (
    <AlertDialog open={open} onOpenChange={reset}>
      <AlertDialogContent
        title={title}
        description={description}
        onOpenAutoFocus={(event) => {
          event.preventDefault();
          (reason ? reasonRef.current : cancelRef.current)?.focus();
        }}
        onCloseAutoFocus={(event) => {
          event.preventDefault();
          opener.current?.focus();
        }}
      >
        <div className="mt-3 flex flex-col gap-3">
          <FormProblemAlert problem={problem} onReload={onReload} />
          {children}
          {reason ? (
            <FormField
              label={reason.label ?? m.dialog.reason}
              hint={m.dialog.reasonMin(reason.minLength)}
              error={
                showError
                  ? m.dialog.reasonTooShort(reason.minLength)
                  : undefined
              }
            >
              {(control) => (
                <Textarea
                  ref={reasonRef}
                  value={text}
                  onChange={(event) => setText(event.target.value)}
                  onBlur={() => setTouched(true)}
                  {...control}
                />
              )}
            </FormField>
          ) : null}
        </div>
        <DialogFooter className="-mx-4 mt-4 -mb-4">
          <AlertDialogCancel asChild>
            <Button ref={cancelRef} variant="secondary" disabled={busy}>
              {m.dialog.back}
            </Button>
          </AlertDialogCancel>
          <Button
            variant={destructive ? "critical" : "primary"}
            loading={busy}
            disabled={busy || confirmDisabled}
            onClick={() => void confirm()}
          >
            {busy ? confirmingLabel : confirmLabel}
          </Button>
        </DialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
