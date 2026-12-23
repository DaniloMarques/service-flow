"use client";

import * as React from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useMutation, useQueryClient } from "@tanstack/react-query";

import { m } from "@/shared/i18n";
import { ActionsMenu, FormProblemAlert, toProblem } from "@/shared/patterns";
import type { MenuAction, Problem } from "@/shared/patterns";
import { cn } from "@/shared/lib/utils";
import { Button } from "@/shared/ui/button";
import { useToast } from "@/shared/ui/toast";

import { planField, planOffice, needsDialog } from "./actions";
import {
  AssignDialog,
  CancelDialog,
  CloseDialog,
  PauseDialog,
  ReasonDialog,
  ResultDialog,
  ScheduleDialog,
} from "./action-dialogs";
import type { WorkOrder } from "./api";
import { transitionOrder, type ActionName } from "./workflow-api";

/** The state of the actions of one open order: which dialog is open, the failure of an action done with one press, and what was just announced. */
export type OrderWorkflow = {
  order: WorkOrder;
  dialog: ActionName | null;
  /** Opens the dialog of the action, or does it at once (`start` and `resume` have no dialog) */
  choose: (action: ActionName) => void;
  closeDialog: () => void;
  busy: ActionName | null;
  failure: Problem | null;
  /** The sentence read by assistive technology after a change, and the counter that moves the focus to the title */
  announcement: string;
  announced: number;
  onDone: (action: ActionName, updated: WorkOrder) => void;
  reload: () => void;
};

export function useOrderWorkflow(order: WorkOrder): OrderWorkflow {
  const queryClient = useQueryClient();
  const toast = useToast();
  const [dialog, setDialog] = React.useState<ActionName | null>(null);
  const [failure, setFailure] = React.useState<Problem | null>(null);
  const [announcement, setAnnouncement] = React.useState("");
  const [announced, setAnnounced] = React.useState(0);
  const [busy, setBusy] = React.useState<ActionName | null>(null);

  const onDone = React.useCallback(
    (action: ActionName, updated: WorkOrder) => {
      setFailure(null);
      // The answer is the order as it is now, with its new `allowed_actions`: the screen takes it as it is, and every list and the history are read again
      queryClient.setQueryData(["work-orders", "detail", updated.id], updated);
      void queryClient.invalidateQueries({
        queryKey: ["work-orders"],
        predicate: (query) =>
          !(query.queryKey[1] === "detail" && query.queryKey[2] === updated.id),
      });
      void queryClient.invalidateQueries({ queryKey: ["customer"] });
      toast.show(m.workflow.done[action] ?? "");
      setAnnouncement(
        m.workflow.nowStatus(
          m.status[updated.status as keyof typeof m.status] ?? updated.status,
        ),
      );
      setAnnounced((count) => count + 1);
    },
    [queryClient, toast],
  );

  const reload = React.useCallback(() => {
    setDialog(null);
    setFailure(null);
    void queryClient.invalidateQueries({ queryKey: ["work-orders"] });
  }, [queryClient]);

  const direct = useMutation({
    mutationFn: (action: "start" | "resume") =>
      transitionOrder(order.id, { action, expected_status: order.status }),
  });

  const choose = React.useCallback(
    (action: ActionName) => {
      setFailure(null);
      if (needsDialog(action)) {
        setDialog(action);
        return;
      }
      if (action !== "start" && action !== "resume") return;
      setBusy(action);
      direct
        .mutateAsync(action)
        .then((updated) => onDone(action, updated))
        .catch((error: unknown) => setFailure(toProblem(error)))
        .finally(() => setBusy(null));
    },
    [direct, onDone],
  );

  return {
    order,
    dialog,
    choose,
    closeDialog: () => setDialog(null),
    busy,
    failure,
    announcement,
    announced,
    onDone,
    reload,
  };
}

function ActionButton({
  workflow,
  action,
  variant,
  label,
  size,
}: {
  workflow: OrderWorkflow;
  action: ActionName;
  variant: "primary" | "secondary";
  label?: string;
  size?: "md" | "lg";
}) {
  const text = label ?? m.workflow.action[action];
  if (action === "edit")
    return (
      <Button asChild variant={variant} size={size}>
        <Link href={`/work-orders/${workflow.order.id}/edit`}>{text}</Link>
      </Button>
    );
  return (
    <Button
      variant={variant}
      size={size}
      loading={workflow.busy === action}
      disabled={workflow.busy !== null}
      onClick={() => workflow.choose(action)}
    >
      {text}
    </Button>
  );
}

const NARROW = "(max-width: 1023px)";

/** Below the `lg` breakpoint. Rendering one layout or the other keeps a single button per action in the document. */
function useNarrow(): boolean {
  return React.useSyncExternalStore(
    (notify) => {
      const media = window.matchMedia?.(NARROW);
      media?.addEventListener("change", notify);
      return () => media?.removeEventListener("change", notify);
    },
    () => window.matchMedia?.(NARROW).matches ?? false,
    () => false,
  );
}

/**
 * The actions of the office in the header of SCR-10: the secondary ones, the menu "Mais ações" and, last, the
 * primary one. They come from `allowed_actions` of the order, so what the status or the permission do not allow is not a button.
 */
export function OfficeActions({ workflow }: { workflow: OrderWorkflow }) {
  const narrow = useNarrow();
  const router = useRouter();
  const plan = planOffice(
    workflow.order.status,
    workflow.order.allowed_actions,
  );
  // "Editar" is a link and is never in the menu: it is always one of the two visible secondary actions (`planOffice`)
  const menu: MenuAction[] = plan.more.map((action) => ({
    key: action,
    label: m.workflow.action[action] ?? action,
    destructive: action === "cancel",
    onSelect: () => workflow.choose(action),
  }));

  // On a phone the header has no room: the primary action and "Ações" (all the others) sit in a bar fixed at the foot of the screen (SCR-10, O/A/D)
  if (narrow) {
    const others: MenuAction[] = [
      ...plan.secondary.map((action) => ({
        key: action,
        label: m.workflow.action[action] ?? action,
        onSelect: () =>
          action === "edit"
            ? router.push(`/work-orders/${workflow.order.id}/edit`)
            : workflow.choose(action),
      })),
      ...menu,
    ];
    if (!plan.primary && others.length === 0) return null;
    return (
      <div
        role="toolbar"
        aria-label={m.workflow.officeBarLabel}
        className="fixed inset-x-0 bottom-0 z-(--z-index-header) flex gap-2 border-t border-border-default bg-bg-surface-default p-3 *:flex-1 [&_button]:h-(--size-control-lg) [&_button]:w-full"
      >
        {plan.primary ? (
          <div>
            <ActionButton
              workflow={workflow}
              action={plan.primary}
              variant="primary"
              size="lg"
            />
          </div>
        ) : null}
        <ActionsMenu actions={others} label={m.workflow.officeMenu} />
      </div>
    );
  }

  return (
    <>
      {plan.secondary.map((action) => (
        <ActionButton
          key={action}
          workflow={workflow}
          action={action}
          variant="secondary"
        />
      ))}
      <ActionsMenu actions={menu} label={m.list.moreActions} />
      {plan.primary ? (
        <ActionButton
          workflow={workflow}
          action={plan.primary}
          variant="primary"
        />
      ) : null}
    </>
  );
}

/** The actions of the Technician (SCR-13): the secondary one first, the primary one last, with the longer verbs of the field. */
export function FieldActions({
  workflow,
  className,
  role,
  size,
}: {
  workflow: OrderWorkflow;
  className?: string;
  role?: "toolbar";
  size?: "md" | "lg";
}) {
  const actions = planField(
    workflow.order.status,
    workflow.order.allowed_actions,
  );
  if (actions.length === 0) return null;
  return (
    <div
      role={role}
      aria-label={role ? m.workflow.fieldBarLabel : undefined}
      className={cn("flex gap-2", className)}
    >
      {actions.map((action, index) => (
        <div key={action} className="flex-1">
          <ActionButton
            workflow={workflow}
            action={action}
            variant={index === actions.length - 1 ? "primary" : "secondary"}
            label={m.workflow.fieldAction[action]}
            size={size}
          />
        </div>
      ))}
    </div>
  );
}

/** The bar fixed at the foot of the screen for the Technician on a phone, above the bottom bar of the shell; on a wide screen the actions are in the header. */
export function FieldBar({ workflow }: { workflow: OrderWorkflow }) {
  const actions = planField(
    workflow.order.status,
    workflow.order.allowed_actions,
  );
  if (actions.length === 0) return null;
  return (
    <div className="fixed inset-x-0 bottom-(--size-layout-bottom-bar) z-(--z-index-header) border-t border-border-default bg-bg-surface-default p-3 lg:hidden [&_a]:w-full [&_button]:w-full">
      <FieldActions workflow={workflow} role="toolbar" size="lg" />
    </div>
  );
}

/** A failure of an action done with one press (`start`, `resume`): it stays above the content, with "Recarregar" when the order changed. */
export function ActionFailure({ workflow }: { workflow: OrderWorkflow }) {
  if (!workflow.failure) return null;
  return (
    <div className="mb-4">
      <FormProblemAlert problem={workflow.failure} onReload={workflow.reload} />
    </div>
  );
}

/** Every dialog of the workflow; only the one that was chosen is open. */
export function WorkflowDialogs({ workflow }: { workflow: OrderWorkflow }) {
  const common = (action: ActionName) => ({
    order: workflow.order,
    open: workflow.dialog === action,
    onOpenChange: (open: boolean) => {
      if (!open) workflow.closeDialog();
    },
    onDone: workflow.onDone,
    onReload: workflow.reload,
  });

  return (
    <>
      <AssignDialog mode="assign" {...common("assign")} />
      <AssignDialog mode="reassign" {...common("reassign")} />
      <ScheduleDialog mode="schedule" {...common("schedule")} />
      <ScheduleDialog mode="reschedule" {...common("reschedule")} />
      <ScheduleDialog mode="reschedule_visit" {...common("reschedule_visit")} />
      <PauseDialog {...common("pause")} />
      <ResultDialog mode="complete" {...common("complete")} />
      <ResultDialog mode="update_result" {...common("update_result")} />
      <ReasonDialog action="unassign" {...common("unassign")} />
      <ReasonDialog action="unschedule" {...common("unschedule")} />
      <ReasonDialog action="reopen" {...common("reopen")} />
      <CancelDialog {...common("cancel")} />
      <CloseDialog {...common("close")} />
    </>
  );
}
