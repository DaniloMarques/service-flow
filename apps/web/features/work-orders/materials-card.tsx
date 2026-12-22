"use client";

import * as React from "react";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useForm } from "react-hook-form";
import { z } from "zod";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { formatMoney } from "@/shared/lib/format";
import {
  ConfirmDialog,
  errorMessage,
  FormDialog,
  FormFeedback,
  LoadingRegion,
  useFormFeedback,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Skeleton } from "@/shared/ui/skeleton";

import type { WorkOrder } from "./api";
import {
  createMaterial,
  listMaterials,
  removeMaterial,
  updateMaterial,
  type Material,
} from "./cards-api";

const QUANTITY = /^\d{1,7}([.,]\d{1,3})?$/;
const COST = /^(\d{1,10}([.,]\d{1,2})?)?$/;

const schema = z.object({
  description: z
    .string()
    .trim()
    .min(1, m.orderCards.materialDescriptionRequired)
    .max(255),
  quantity: z
    .string()
    .trim()
    .regex(QUANTITY, m.orderCards.materialQuantityInvalid)
    .refine(
      (value) => Number(value.replace(",", ".")) > 0,
      m.orderCards.materialQuantityZero,
    ),
  unit: z.string().trim().max(20),
  unit_cost: z.string().trim().regex(COST, m.orderCards.materialCostInvalid),
});
type Values = z.infer<typeof schema>;

const EMPTY: Values = {
  description: "",
  quantity: "",
  unit: "",
  unit_cost: "",
};

const QUANTITY_FORMAT = new Intl.NumberFormat("pt-BR", {
  maximumFractionDigits: 3,
});

function showQuantity(value: string): string {
  return QUANTITY_FORMAT.format(value as unknown as number);
}

/** What the form shows of a stored value: the point of the API becomes the comma of the person. */
function toInput(value: string | null | undefined): string {
  return value === null || value === undefined ? "" : value.replace(".", ",");
}

/**
 * The materials of the order (SCR-10, SCR-13, US-WO-31): a plain list (description, quantity, unit) with the cost only for who may see it
 * (`finance.view`: the API leaves the fields out of the answer for the others, and this card never asks for them). The buttons exist only when the
 * order allows a material (`allowed_actions` has `register_material`: from the start of the visit until the closing); otherwise a sentence says why.
 */
export function MaterialsCard({
  order,
  large,
}: {
  order: WorkOrder;
  large: boolean;
}) {
  const { me, can } = useSession();
  const queryClient = useQueryClient();
  const canWrite = order.allowed_actions.includes("register_material");
  const seesCost = can("finance.view");
  const locked = order.status === "closed" || order.status === "cancelled";
  const [editing, setEditing] = React.useState<Material | "new" | null>(null);
  const [removing, setRemoving] = React.useState<Material | null>(null);
  const [announcement, setAnnouncement] = React.useState("");
  const key = ["work-orders", "materials", order.id];
  const size = large ? "lg" : "md";

  const query = useQuery({
    queryKey: key,
    queryFn: () => listMaterials(order.id),
  });
  const items = query.data ?? [];

  function refresh() {
    void queryClient.invalidateQueries({ queryKey: key });
    void queryClient.invalidateQueries({
      queryKey: ["work-orders", "detail", order.id],
    });
    void queryClient.invalidateQueries({
      queryKey: ["work-orders", "history", order.id],
    });
  }

  return (
    <Card
      role="region"
      aria-labelledby="materials-title"
      className="flex flex-col gap-3"
    >
      <div className="flex flex-wrap items-center justify-between gap-2">
        <CardTitle id="materials-title">
          {m.orderCards.materialsTitle}
          <span className="ml-1 font-regular text-text-secondary">
            ({query.data ? items.length : order.counts.materials})
          </span>
        </CardTitle>
        {canWrite ? (
          <Button
            size={size}
            variant="secondary"
            onClick={() => setEditing("new")}
          >
            {m.orderCards.materialAdd}
          </Button>
        ) : null}
      </div>
      <p role="status" className="sr-only">
        {announcement}
      </p>

      {!canWrite ? (
        <p className="type-body-sm text-text-secondary">
          {locked ? m.orderCards.readOnly : m.orderCards.materialsNotYet}
        </p>
      ) : null}

      {query.isPending ? (
        <LoadingRegion label={m.orderCards.materialsLoading}>
          <div className="flex flex-col gap-2">
            {[0, 1].map((item) => (
              <Skeleton key={item} className="h-10 w-full" />
            ))}
          </div>
        </LoadingRegion>
      ) : query.error ? (
        <Alert tone="critical" role="alert" title={m.orderCards.materialsError}>
          {errorMessage(query.error)}
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        </Alert>
      ) : items.length === 0 ? (
        <p className="type-body-md text-text-secondary">
          {m.orderCards.materialsEmpty}
        </p>
      ) : (
        <ul className="flex flex-col gap-2">
          {items.map((item) => (
            <li
              key={item.id}
              className="flex flex-col gap-1 rounded-control border border-border-default p-3 sm:flex-row sm:items-start sm:justify-between"
            >
              <div className="flex min-w-0 flex-col gap-0.5">
                <span className="type-body-md font-medium [overflow-wrap:anywhere]">
                  {item.description}
                </span>
                <span className="type-body-sm text-text-secondary">
                  {showQuantity(item.quantity)}
                  {item.unit ? ` ${item.unit}` : ""}
                  {seesCost && item.unit_cost != null
                    ? ` · ${formatMoney(item.unit_cost, me.company.currency_code)} ${m.orderCards.each}`
                    : ""}
                </span>
                {seesCost && item.line_cost != null ? (
                  <span className="type-body-sm text-text-secondary">
                    {m.orderCards.materialLineCost}:{" "}
                    {formatMoney(item.line_cost, me.company.currency_code)}
                  </span>
                ) : null}
              </div>
              {canWrite ? (
                <div className="flex shrink-0 flex-wrap gap-x-4 gap-y-1">
                  <Button
                    variant="plain"
                    size={size}
                    onClick={() => setEditing(item)}
                    aria-label={m.orderCards.materialEditFor(item.description)}
                  >
                    {m.orderCards.materialEdit}
                  </Button>
                  <Button
                    variant="plain"
                    size={size}
                    onClick={() => setRemoving(item)}
                    aria-label={m.orderCards.materialRemoveFor(
                      item.description,
                    )}
                  >
                    {m.orderCards.materialRemove}
                  </Button>
                </div>
              ) : null}
            </li>
          ))}
        </ul>
      )}

      <MaterialDialog
        order={order}
        material={editing === "new" ? null : editing}
        open={editing !== null}
        seesCost={seesCost}
        onOpenChange={(open) => !open && setEditing(null)}
        onDone={(done) => {
          setAnnouncement(
            done === "created"
              ? m.orderCards.materialAdded
              : m.orderCards.materialSaved,
          );
          refresh();
        }}
        onReload={() => {
          setEditing(null);
          refresh();
        }}
        onLocked={refresh}
      />

      <ConfirmDialog
        open={removing !== null}
        onOpenChange={(open) => !open && setRemoving(null)}
        title={m.orderCards.materialRemoveTitle}
        description={m.orderCards.materialRemoveBody}
        confirmLabel={m.orderCards.materialRemoveConfirm}
        confirmingLabel={m.orderCards.removing}
        destructive
        onReload={refresh}
        onConfirm={async () => {
          if (removing === null) return;
          await removeMaterial(order.id, removing.id);
          setAnnouncement(m.orderCards.materialRemoved);
          refresh();
        }}
      />
    </Card>
  );
}

function MaterialDialog({
  order,
  material,
  open,
  seesCost,
  onOpenChange,
  onDone,
  onReload,
  onLocked,
}: {
  order: WorkOrder;
  material: Material | null;
  open: boolean;
  seesCost: boolean;
  onOpenChange: (open: boolean) => void;
  onDone: (what: "created" | "updated") => void;
  onReload: () => void;
  onLocked: () => void;
}) {
  const form = useForm<Values>({
    resolver: zodResolver(schema),
    defaultValues: EMPTY,
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const feedback = useFormFeedback(form, {
    description: m.orderCards.materialDescription,
    quantity: m.orderCards.materialQuantity,
    unit: m.orderCards.materialUnit,
    unit_cost: m.orderCards.materialUnitCost,
  });

  React.useEffect(() => {
    if (!open) return;
    form.reset(
      material
        ? {
            description: material.description,
            quantity: toInput(material.quantity).replace(/,?0+$/, ""),
            unit: material.unit ?? "",
            unit_cost: toInput(material.unit_cost),
          }
        : EMPTY,
    );
    feedback.setProblem(null);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset only when the dialog opens
  }, [open, material?.id]);

  const mutation = useMutation({
    mutationFn: async (values: Values) => {
      const dot = (value: string) => value.replace(",", ".");
      if (material === null) {
        return createMaterial(order.id, {
          description: values.description,
          quantity: dot(values.quantity),
          ...(values.unit !== "" ? { unit: values.unit } : {}),
          // the person who cannot see the cost never sends the field (403 otherwise)
          ...(seesCost && values.unit_cost !== ""
            ? { unit_cost: dot(values.unit_cost) }
            : {}),
        });
      }
      const changed: Record<string, string | null> = {};
      if (values.description !== material.description)
        changed.description = values.description;
      if (Number(dot(values.quantity)) !== Number(material.quantity))
        changed.quantity = dot(values.quantity);
      if (values.unit !== (material.unit ?? ""))
        changed.unit = values.unit === "" ? null : values.unit;
      if (
        seesCost &&
        dot(values.unit_cost) !== (material.unit_cost ?? "") &&
        !(values.unit_cost === "" && material.unit_cost == null)
      ) {
        changed.unit_cost =
          values.unit_cost === "" ? null : dot(values.unit_cost);
      }
      // nothing changed: nothing to send
      if (Object.keys(changed).length === 0) return material;
      return updateMaterial(order.id, material.id, changed);
    },
  });

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    try {
      await mutation.mutateAsync(values);
      onOpenChange(false);
      onDone(material === null ? "created" : "updated");
    } catch (error) {
      if (
        error instanceof ApiError &&
        error.fieldErrors.unit_cost?.[0]?.code === "out_of_range"
      ) {
        form.setError("unit_cost", {
          type: "server",
          message: m.orderCards.materialTooBig,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.fieldErrors.quantity?.[0]?.code === "out_of_range"
      ) {
        form.setError("quantity", {
          type: "server",
          message: m.orderCards.materialTooBig,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.code === "work_order_locked"
      ) {
        feedback.setProblem({
          kind: "custom",
          title: m.orderCards.materialLocked,
        });
        // the order is read again (its actions go), and the dialog stays to say why
        onLocked();
      } else if (
        error instanceof ApiError &&
        error.code === "action_not_allowed_in_status"
      ) {
        feedback.setProblem({
          kind: "custom",
          title: m.orderCards.materialNotAllowedNow,
        });
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  const errors = form.formState.errors;

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={
        material === null
          ? m.orderCards.materialAddTitle
          : m.orderCards.materialEditTitle
      }
      submitLabel={m.orderCards.materialSave}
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
        label={m.orderCards.materialDescription}
        error={errors.description?.message}
      >
        {(control) => (
          <Input
            {...control}
            maxLength={255}
            {...form.register("description")}
          />
        )}
      </FormField>
      <div className="grid grid-cols-2 gap-3">
        <FormField
          label={m.orderCards.materialQuantity}
          hint={m.orderCards.materialQuantityHint}
          error={errors.quantity?.message}
        >
          {(control) => (
            <Input
              {...control}
              inputMode="decimal"
              {...form.register("quantity")}
            />
          )}
        </FormField>
        <FormField
          label={m.orderCards.materialUnit}
          hint={m.orderCards.materialUnitHint}
          optional
          error={errors.unit?.message}
        >
          {(control) => (
            <Input {...control} maxLength={20} {...form.register("unit")} />
          )}
        </FormField>
      </div>
      {seesCost ? (
        <FormField
          label={m.orderCards.materialUnitCost}
          hint={m.orderCards.materialUnitCostHint}
          optional
          error={errors.unit_cost?.message}
        >
          {(control) => (
            <Input
              {...control}
              inputMode="decimal"
              {...form.register("unit_cost")}
            />
          )}
        </FormField>
      ) : null}
    </FormDialog>
  );
}
