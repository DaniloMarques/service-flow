"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery } from "@tanstack/react-query";
import { useForm, useWatch } from "react-hook-form";
import { z } from "zod";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import {
  ConfirmDialog,
  FormDialog,
  FormFeedback,
  useFormFeedback,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { Textarea } from "@/shared/ui/textarea";

import { listActiveTechnicians, type WorkOrder } from "./api";
import {
  reassignOrder,
  rescheduleOrder,
  saveResult,
  transitionOrder,
  type ActionName,
  type Outcome,
  type WaitingReason,
} from "./workflow-api";
import { instantToZoned, zonedToInstant } from "./zoned";

/** What every dialog gets: the order as the person saw it, and what to do when it worked (the page takes the new order) or when the order changed. */
type DialogProps = {
  order: WorkOrder;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  onDone: (action: ActionName, order: WorkOrder) => void;
  onReload: () => void;
};

const REASON_MAX = 1000;

function useCloseOnOpen(
  open: boolean,
  reset: () => void,
  clear: () => void,
): void {
  React.useEffect(() => {
    if (open) {
      reset();
      clear();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens
  }, [open]);
}

// ---- DLG-01: assign or change the technician ----

const assignSchema = z.object({
  technician_id: z.string().min(1, m.workflow.technicianRequired),
  reason: z.string().trim().max(REASON_MAX),
});
type AssignValues = z.infer<typeof assignSchema>;

/** DLG-01 (T01, E01): the technician from the active ones, and the reason of the change. */
export function AssignDialog({
  mode,
  ...props
}: DialogProps & { mode: "assign" | "reassign" }) {
  const { order, open, onOpenChange, onDone, onReload } = props;
  const reassign = mode === "reassign";
  const form = useForm<AssignValues>({
    resolver: zodResolver(assignSchema),
    defaultValues: { technician_id: "", reason: "" },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    technician_id: m.workflow.technicianLabel,
    reason: m.workflow.reassignReasonLabel,
  });
  useCloseOnOpen(
    open,
    () => form.reset({ technician_id: "", reason: "" }),
    () => feedback.setProblem(null),
  );

  const technicians = useQuery({
    queryKey: ["work-orders", "assignable-technicians"],
    queryFn: listActiveTechnicians,
    enabled: open,
  });
  const options = (technicians.data ?? []).filter(
    (technician) =>
      technician.is_active &&
      technician.archived_at === null &&
      technician.id !== order.technician?.id,
  );

  const mutation = useMutation({
    mutationFn: async (values: AssignValues) => {
      if (reassign) {
        return reassignOrder(order.id, {
          expected_status: order.status,
          technician_id: values.technician_id,
          reason: values.reason,
        });
      }
      return transitionOrder(order.id, {
        action: "assign",
        expected_status: order.status,
        technician_id: values.technician_id,
      });
    },
  });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    if (reassign && values.reason === "") {
      form.setError("reason", { message: m.workflow.reasonRequired });
      feedback.requestFocus();
      return;
    }
    try {
      const updated = await mutation.mutateAsync(values);
      onOpenChange(false);
      onDone(reassign ? "reassign" : "assign", updated);
    } catch (error) {
      if (
        error instanceof ApiError &&
        error.fieldErrors.technician_id?.[0]?.code === "reference_inactive"
      ) {
        form.setError("technician_id", {
          type: "server",
          message: m.workflow.technicianInactive,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.fieldErrors.technician_id?.[0]?.code === "invalid_choice"
      ) {
        form.setError("technician_id", {
          type: "server",
          message: m.workflow.technicianSame,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={reassign ? m.workflow.reassignTitle : m.workflow.assignTitle}
      submitLabel={
        reassign ? m.workflow.action.reassign : m.workflow.action.assign
      }
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback
        feedback={feedback}
        onReload={onReload}
        showRequiredNote={false}
      />
      {technicians.isPending ? (
        <p role="status" className="type-body-md text-text-secondary">
          {m.workflow.technicianLoading}
        </p>
      ) : technicians.error ? (
        <p role="alert" className="type-body-md text-text-critical">
          {m.workflow.technicianLoadFailed}
        </p>
      ) : options.length === 0 ? (
        <div>
          <p className="type-body-md font-medium">
            {m.workflow.technicianNone}
          </p>
          <p className="type-body-sm text-text-secondary">
            {m.workflow.technicianNoneBody}
          </p>
        </div>
      ) : (
        <FormField
          label={m.workflow.technicianLabel}
          error={form.formState.errors.technician_id?.message}
        >
          {(control) => (
            <Select {...control} {...form.register("technician_id")}>
              <option value="">{m.workflow.technicianChoose}</option>
              {options.map((technician) => (
                <option key={technician.id} value={technician.id}>
                  {technician.specialties.length > 0
                    ? `${technician.name} (${technician.specialties.join(", ")})`
                    : technician.name}
                </option>
              ))}
            </Select>
          )}
        </FormField>
      )}
      {reassign ? (
        <FormField
          label={m.workflow.reassignReasonLabel}
          error={form.formState.errors.reason?.message}
        >
          {(control) => (
            <Textarea
              rows={3}
              maxLength={REASON_MAX}
              {...control}
              {...form.register("reason")}
            />
          )}
        </FormField>
      ) : null}
    </FormDialog>
  );
}

// ---- DLG-02: schedule, reschedule, new visit ----

const PAST_TOLERANCE_MS = 5 * 60_000;

/** BR-WO-23: a visit may be set at most five minutes before now (the server decides; this only saves a round trip). */
function isTooFarInThePast(instant: string): boolean {
  return new Date(instant).getTime() < Date.now() - PAST_TOLERANCE_MS;
}

const scheduleSchema = z.object({
  date: z.string().trim(),
  time: z.string().trim(),
  duration: z.string().trim(),
  reason: z.string().trim().max(REASON_MAX),
});
type ScheduleValues = z.infer<typeof scheduleSchema>;

/** DLG-02 (T03, E02, T15): the date and the hour in the timezone of the company, the duration and, when it changes a visit, the reason. */
export function ScheduleDialog({
  mode,
  ...props
}: DialogProps & { mode: "schedule" | "reschedule" | "reschedule_visit" }) {
  const { order, open, onOpenChange, onDone, onReload } = props;
  const { me } = useSession();
  const timeZone = me.company.timezone;
  const needsReason = mode !== "schedule";
  const initial = React.useCallback(
    (): ScheduleValues => ({
      // A new date is typed from scratch; only the reschedule of a visit starts from the one it has (a new visit after a wait has an old date)
      ...(mode === "reschedule"
        ? instantToZoned(order.scheduled_at, timeZone)
        : { date: "", time: "" }),
      duration: String(order.estimated_duration_minutes),
      reason: "",
    }),
    [mode, order.scheduled_at, order.estimated_duration_minutes, timeZone],
  );
  const form = useForm<ScheduleValues>({
    resolver: zodResolver(scheduleSchema),
    defaultValues: initial(),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    date: m.workflow.dateLabel,
    time: m.workflow.timeLabel,
    duration: m.workflow.durationLabel,
    reason: m.workflow.scheduleReasonLabel,
  });
  useCloseOnOpen(
    open,
    () => form.reset(initial()),
    () => feedback.setProblem(null),
  );

  const mutation = useMutation({
    mutationFn: async (input: {
      scheduled_at: string;
      duration: number | undefined;
      reason: string;
    }) => {
      const base = {
        expected_status: order.status,
        scheduled_at: input.scheduled_at,
        ...(input.duration !== undefined
          ? { estimated_duration_minutes: input.duration }
          : {}),
      };
      if (mode === "schedule")
        return transitionOrder(order.id, { action: "schedule", ...base });
      if (mode === "reschedule")
        return rescheduleOrder(order.id, { ...base, reason: input.reason });
      return transitionOrder(order.id, {
        action: "reschedule_visit",
        ...base,
        reason: input.reason,
      });
    },
  });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    let invalid = false;
    const fail = (field: keyof ScheduleValues, message: string) => {
      form.setError(field, { type: "validate", message });
      invalid = true;
    };

    let instant: string | null = null;
    if (values.date === "" || values.time === "") {
      fail(values.date === "" ? "date" : "time", m.workflow.dateRequired);
    } else {
      instant = zonedToInstant(values.date, values.time, timeZone);
      if (instant === null) fail("date", m.workflow.dateInvalid);
      else if (isTooFarInThePast(instant)) fail("date", m.workflow.datePast);
    }
    const minutes = Number(values.duration);
    if (!/^\d+$/.test(values.duration) || minutes < 5 || minutes > 1440)
      fail("duration", m.workflow.durationInvalid);
    if (needsReason && values.reason === "")
      fail("reason", m.workflow.reasonRequired);
    if (invalid || instant === null) {
      feedback.requestFocus();
      return;
    }

    try {
      const updated = await mutation.mutateAsync({
        scheduled_at: instant,
        duration:
          minutes === order.estimated_duration_minutes ? undefined : minutes,
        reason: values.reason,
      });
      onOpenChange(false);
      onDone(mode, updated);
    } catch (error) {
      // The server's field names are the ones of the contract; the date and the hour share `scheduled_at`
      if (error instanceof ApiError && error.fieldErrors.scheduled_at?.[0]) {
        form.setError("date", {
          type: "server",
          message:
            error.fieldErrors.scheduled_at[0].code === "date_in_past"
              ? m.workflow.datePast
              : m.workflow.dateInvalid,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.fieldErrors.estimated_duration_minutes?.[0]
      ) {
        form.setError("duration", {
          type: "server",
          message: m.workflow.durationInvalid,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const title =
    mode === "schedule"
      ? m.workflow.scheduleTitle
      : mode === "reschedule"
        ? m.workflow.rescheduleTitle
        : m.workflow.visitTitle;

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={title}
      description={
        mode === "reschedule_visit" ? m.workflow.visitIntro : undefined
      }
      submitLabel={m.dialog.save}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback
        feedback={feedback}
        onReload={onReload}
        showRequiredNote={false}
      />
      <div className="grid grid-cols-2 gap-3">
        <FormField
          label={m.workflow.dateLabel}
          error={form.formState.errors.date?.message}
        >
          {(control) => (
            <Input type="date" {...control} {...form.register("date")} />
          )}
        </FormField>
        <FormField
          label={m.workflow.timeLabel}
          error={form.formState.errors.time?.message}
        >
          {(control) => (
            <Input type="time" {...control} {...form.register("time")} />
          )}
        </FormField>
      </div>
      <FormField
        label={m.workflow.durationLabel}
        error={form.formState.errors.duration?.message}
      >
        {(control) => (
          <Input
            inputMode="numeric"
            autoComplete="off"
            {...control}
            {...form.register("duration")}
          />
        )}
      </FormField>
      {needsReason ? (
        <FormField
          label={m.workflow.scheduleReasonLabel}
          error={form.formState.errors.reason?.message}
        >
          {(control) => (
            <Textarea
              rows={3}
              maxLength={REASON_MAX}
              {...control}
              {...form.register("reason")}
            />
          )}
        </FormField>
      ) : null}
      <p className="type-body-sm text-text-secondary">
        {m.workflow.noConflictCheck}
      </p>
    </FormDialog>
  );
}

// ---- DLG-03: pause ----

const WAITING_REASONS: readonly WaitingReason[] = [
  "awaiting_customer",
  "awaiting_parts",
  "awaiting_access",
  "awaiting_approval",
  "other",
];

const pauseSchema = z.object({
  waiting_reason: z.string(),
  note: z.string().trim().max(REASON_MAX),
});
type PauseValues = z.infer<typeof pauseSchema>;

/** DLG-03 (T11): the reason of the wait, and a note that is required when it is "Outro". */
export function PauseDialog(props: DialogProps) {
  const { order, open, onOpenChange, onDone, onReload } = props;
  const form = useForm<PauseValues>({
    resolver: zodResolver(pauseSchema),
    defaultValues: { waiting_reason: "", note: "" },
    mode: "onSubmit",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    waiting_reason: m.workflow.pauseReasonLegend,
    note: m.workflow.pauseNoteLabel,
  });
  useCloseOnOpen(
    open,
    () => form.reset({ waiting_reason: "", note: "" }),
    () => feedback.setProblem(null),
  );
  const mutation = useMutation({
    mutationFn: (values: PauseValues) =>
      transitionOrder(order.id, {
        action: "pause",
        expected_status: order.status,
        waiting_reason: values.waiting_reason as WaitingReason,
        ...(values.note === "" ? {} : { note: values.note }),
      }),
  });
  const chosen = useWatch({ control: form.control, name: "waiting_reason" });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    if (values.waiting_reason === "") {
      form.setError("waiting_reason", {
        message: m.workflow.pauseReasonRequired,
      });
      feedback.requestFocus();
      return;
    }
    if (values.waiting_reason === "other" && values.note === "") {
      form.setError("note", { message: m.workflow.pauseNoteOtherRequired });
      feedback.requestFocus();
      return;
    }
    try {
      const updated = await mutation.mutateAsync(values);
      onOpenChange(false);
      onDone("pause", updated);
    } catch (error) {
      feedback.applyApiError(error);
    }
  }, feedback.requestFocus);

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={m.workflow.pauseTitle}
      submitLabel={m.workflow.action.pause}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback
        feedback={feedback}
        onReload={onReload}
        showRequiredNote={false}
      />
      <fieldset
        className="flex flex-col gap-1"
        aria-invalid={form.formState.errors.waiting_reason ? true : undefined}
      >
        <legend className="mb-1 type-label">
          {m.workflow.pauseReasonLegend}
        </legend>
        {WAITING_REASONS.map((reason) => (
          <label
            key={reason}
            className="flex items-center gap-2 type-body-md max-md:min-h-11"
          >
            <input
              type="radio"
              value={reason}
              className="size-4"
              {...form.register("waiting_reason")}
            />
            {m.workflow.pauseReasons[reason]}
          </label>
        ))}
        {form.formState.errors.waiting_reason ? (
          <p role="alert" className="type-body-sm text-text-critical">
            {form.formState.errors.waiting_reason.message}
          </p>
        ) : null}
      </fieldset>
      <FormField
        label={m.workflow.pauseNoteLabel}
        optional={chosen !== "other"}
        error={form.formState.errors.note?.message}
      >
        {(control) => (
          <Textarea
            rows={3}
            maxLength={REASON_MAX}
            {...control}
            {...form.register("note")}
          />
        )}
      </FormField>
    </FormDialog>
  );
}

// ---- DLG-04 and DLG-11: conclude, update the result ----

const OUTCOMES: readonly Outcome[] = [
  "resolved",
  "partially_resolved",
  "unresolved",
];

const resultSchema = z.object({
  result_summary: z.string().trim().max(5000),
  outcome: z.string(),
});
type ResultValues = z.infer<typeof resultSchema>;

/**
 * DLG-04 (T12) and DLG-11 (E04). To conclude, and to change the result of a concluded order, the summary has 10 characters or more and the outcome
 * is chosen. While the work goes on (in progress, waiting) the result is a draft: any text, and no outcome is allowed.
 */
export function ResultDialog({
  mode,
  ...props
}: DialogProps & { mode: "complete" | "update_result" }) {
  const { order, open, onOpenChange, onDone, onReload } = props;
  const whole = mode === "complete" || order.status === "completed";
  const initial = React.useCallback(
    (): ResultValues => ({
      result_summary: order.result_summary ?? "",
      outcome: order.outcome ?? "",
    }),
    [order.result_summary, order.outcome],
  );
  const form = useForm<ResultValues>({
    resolver: zodResolver(resultSchema),
    defaultValues: initial(),
    mode: "onSubmit",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    result_summary: m.workflow.summaryLabel,
    outcome: m.workflow.outcomeLegend,
  });
  useCloseOnOpen(
    open,
    () => form.reset(initial()),
    () => feedback.setProblem(null),
  );
  const mutation = useMutation({
    mutationFn: (values: ResultValues) =>
      mode === "complete"
        ? transitionOrder(order.id, {
            action: "complete",
            expected_status: order.status,
            result_summary: values.result_summary,
            outcome: values.outcome as Outcome,
          })
        : saveResult(order.id, {
            expected_status: order.status,
            result_summary:
              values.result_summary === "" ? null : values.result_summary,
            outcome: values.outcome === "" ? null : (values.outcome as Outcome),
          }),
  });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    let invalid = false;
    if (whole && values.result_summary.length < 10) {
      form.setError("result_summary", { message: m.workflow.summaryRequired });
      invalid = true;
    }
    if (whole && values.outcome === "") {
      form.setError("outcome", { message: m.workflow.outcomeRequired });
      invalid = true;
    }
    if (invalid) {
      feedback.requestFocus();
      return;
    }
    try {
      const updated = await mutation.mutateAsync(values);
      onOpenChange(false);
      onDone(mode, updated);
    } catch (error) {
      feedback.applyApiError(error);
    }
  }, feedback.requestFocus);

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={
        mode === "complete" ? m.workflow.completeTitle : m.workflow.resultTitle
      }
      submitLabel={
        mode === "complete" ? m.workflow.action.complete : m.dialog.save
      }
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback
        feedback={feedback}
        onReload={onReload}
        showRequiredNote={false}
      />
      <FormField
        label={m.workflow.summaryLabel}
        optional={!whole}
        hint={whole ? m.workflow.summaryHint : m.workflow.summaryHintDraft}
        error={form.formState.errors.result_summary?.message}
      >
        {(control) => (
          <Textarea
            rows={4}
            maxLength={5200}
            {...control}
            {...form.register("result_summary")}
          />
        )}
      </FormField>
      <fieldset
        className="flex flex-col gap-1"
        aria-invalid={form.formState.errors.outcome ? true : undefined}
      >
        <legend className="mb-1 type-label">
          {m.workflow.outcomeLegend}
          {whole ? null : (
            <span className="font-regular text-text-secondary">
              {" "}
              {m.common.optional}
            </span>
          )}
        </legend>
        {OUTCOMES.map((outcome) => (
          <label
            key={outcome}
            className="flex items-center gap-2 type-body-md max-md:min-h-11"
          >
            <input
              type="radio"
              value={outcome}
              className="size-4"
              {...form.register("outcome")}
            />
            {m.workflow.outcomeOptions[outcome]}
          </label>
        ))}
        {form.formState.errors.outcome ? (
          <p role="alert" className="type-body-sm text-text-critical">
            {form.formState.errors.outcome.message}
          </p>
        ) : null}
      </fieldset>
    </FormDialog>
  );
}

// ---- DLG-06: a reason (unassign, unschedule, reopen) ----

const reasonSchema = z.object({ reason: z.string().trim().max(REASON_MAX) });
type ReasonValues = z.infer<typeof reasonSchema>;

/** DLG-06 (T04 and T09, T08, T18): the consequence in a sentence and the reason, which is required. */
export function ReasonDialog({
  action,
  ...props
}: DialogProps & { action: "unassign" | "unschedule" | "reopen" }) {
  const { order, open, onOpenChange, onDone, onReload } = props;
  const form = useForm<ReasonValues>({
    resolver: zodResolver(reasonSchema),
    defaultValues: { reason: "" },
    mode: "onSubmit",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, { reason: m.workflow.reasonLabel });
  useCloseOnOpen(
    open,
    () => form.reset({ reason: "" }),
    () => feedback.setProblem(null),
  );
  const mutation = useMutation({
    mutationFn: (values: ReasonValues) =>
      transitionOrder(order.id, {
        action,
        expected_status: order.status,
        reason: values.reason,
      }),
  });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    if (values.reason === "") {
      form.setError("reason", { message: m.workflow.reasonRequired });
      feedback.requestFocus();
      return;
    }
    try {
      const updated = await mutation.mutateAsync(values);
      onOpenChange(false);
      onDone(action, updated);
    } catch (error) {
      feedback.applyApiError(error);
    }
  }, feedback.requestFocus);

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={m.workflow.reasonTitle[action] ?? ""}
      description={m.workflow.reasonBody[action]}
      submitLabel={m.workflow.reasonConfirm[action]}
      submitting={mutation.isPending}
      dirty={form.formState.isDirty}
      onSubmit={onSubmit}
    >
      <FormFeedback
        feedback={feedback}
        onReload={onReload}
        showRequiredNote={false}
      />
      <FormField
        label={m.workflow.reasonLabel}
        error={form.formState.errors.reason?.message}
      >
        {(control) => (
          <Textarea
            rows={3}
            maxLength={REASON_MAX}
            {...control}
            {...form.register("reason")}
          />
        )}
      </FormField>
    </FormDialog>
  );
}

// ---- DLG-05 and DLG-07: cancel, close ----

/** DLG-05 (T02, T06, T10, T13, T16): the cancellation, with a justification of 10 characters or more. */
export function CancelDialog({
  order,
  open,
  onOpenChange,
  onDone,
  onReload,
}: DialogProps) {
  return (
    <ConfirmDialog
      open={open}
      onOpenChange={onOpenChange}
      title={m.workflow.cancelTitle(order.number)}
      description={m.workflow.cancelBody}
      confirmLabel={m.workflow.cancelConfirm}
      destructive
      reason={{ label: m.workflow.cancelLabel, minLength: 10 }}
      onReload={onReload}
      onConfirm={async (reason) => {
        const updated = await transitionOrder(order.id, {
          action: "cancel",
          expected_status: order.status,
          reason: reason ?? "",
        });
        onDone("cancel", updated);
      }}
    />
  );
}

/** DLG-07 (T17): closing makes the order read only, with a note that is optional. */
export function CloseDialog({
  order,
  open,
  onOpenChange,
  onDone,
  onReload,
}: DialogProps) {
  const [note, setNote] = React.useState("");

  return (
    <ConfirmDialog
      open={open}
      onOpenChange={(next) => {
        // The note of an earlier opening is not offered again
        if (!next) setNote("");
        onOpenChange(next);
      }}
      title={m.workflow.closeTitle}
      description={m.workflow.closeBody}
      confirmLabel={m.workflow.closeConfirm}
      onReload={onReload}
      onConfirm={async () => {
        const trimmed = note.trim();
        const updated = await transitionOrder(order.id, {
          action: "close",
          expected_status: order.status,
          ...(trimmed === "" ? {} : { note: trimmed }),
        });
        onDone("close", updated);
      }}
    >
      <FormField label={m.workflow.closeNoteLabel} optional>
        {(control) => (
          <Textarea
            rows={3}
            maxLength={REASON_MAX}
            value={note}
            onChange={(event) => setNote(event.target.value)}
            {...control}
          />
        )}
      </FormField>
    </ConfirmDialog>
  );
}
