"use client";

import * as React from "react";
import Link from "next/link";
import { useRouter, useSearchParams } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Controller, useForm, useWatch } from "react-hook-form";

import { ForbiddenPage } from "@/features/shell";
import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import {
  ConfirmDialog,
  errorMessage,
  FormFeedback,
  LoadingRegion,
  PageHeader,
  useBlocked,
  useFormFeedback,
  useIdempotencyKey,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { FormField } from "@/shared/ui/form-field";
import { Input } from "@/shared/ui/input";
import { Select } from "@/shared/ui/select";
import { Skeleton } from "@/shared/ui/skeleton";
import { Textarea } from "@/shared/ui/textarea";
import { useToast } from "@/shared/ui/toast";

import {
  createWorkOrder,
  getCustomerName,
  getWorkOrder,
  listActiveServices,
  listCustomerAddresses,
  listCustomerAssets,
  listCustomerContacts,
  PRIORITIES,
  updateWorkOrder,
  type WorkOrder,
} from "./api";
import { CustomerCombobox, type ChosenCustomer } from "./customer-combobox";
import { canEdit, isLocked, whyClosed, type EditableField } from "./editable";
import {
  DESCRIPTION_MAX,
  dueInstant,
  orderSchema,
  type OrderValues,
} from "./schemas";
import { instantToZoned, isPast } from "./zoned";

function initialValues(order: WorkOrder | null, timeZone: string): OrderValues {
  const due = instantToZoned(order?.due_at, timeZone);
  return {
    customer_id: order?.customer.id ?? "",
    address_id: order?.address.id ?? "",
    contact_id: order?.contact?.id ?? "",
    asset_id: order?.asset?.id ?? "",
    service_id: order?.service.id ?? "",
    description: order?.description ?? "",
    priority: order?.priority ?? "normal",
    due_date: due.date,
    due_time: due.time,
    due_at: "",
    estimated_duration_minutes: order
      ? String(order.estimated_duration_minutes)
      : "",
  };
}

/** A field that the status keeps closed: the value as text, and why it is closed. */
function ClosedField({
  label,
  value,
  reason,
}: {
  label: string;
  value: React.ReactNode;
  reason: string;
}) {
  return (
    <div className="flex flex-col gap-1">
      <p className="type-label">{label}</p>
      <p className="type-body-md">{value}</p>
      <p className="type-body-sm text-text-secondary">{reason}</p>
    </div>
  );
}

function OrderForm({
  order,
  presetCustomer,
}: {
  order: WorkOrder | null;
  presetCustomer: ChosenCustomer | null;
}) {
  const editing = order !== null;
  const status = order?.status ?? "open";
  const open = (field: EditableField) => !editing || canEdit(field, status);
  const router = useRouter();
  const toast = useToast();
  const queryClient = useQueryClient();
  const { me, can } = useSession();
  const timeZone = me.company.timezone;
  const idempotency = useIdempotencyKey();

  const [chosen, setChosen] = React.useState<ChosenCustomer | null>(
    order
      ? { id: order.customer.id, name: order.customer.name }
      : presetCustomer,
  );
  const [pending, setPending] = React.useState<ChosenCustomer | null>(null);
  const [durationTouched, setDurationTouched] = React.useState(editing);

  const form = useForm<OrderValues>({
    resolver: zodResolver(orderSchema),
    defaultValues: {
      ...initialValues(order, timeZone),
      customer_id: chosen?.id ?? "",
    },
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const customerId = useWatch({ control: form.control, name: "customer_id" });
  const description = useWatch({ control: form.control, name: "description" });
  const serviceId = useWatch({ control: form.control, name: "service_id" });

  const feedback = useFormFeedback(form, {
    customer_id: m.workOrders.customerLabel,
    address_id: m.workOrders.addressLabel,
    contact_id: m.workOrders.contactLabel,
    asset_id: m.workOrders.assetLabel,
    service_id: m.workOrders.serviceLabel,
    description: m.workOrders.descriptionLabel,
    priority: m.workOrders.priorityTitle,
    due_date: m.workOrders.dueDateLabel,
    due_time: m.workOrders.dueTimeLabel,
    due_at: m.workOrders.dueTitle,
    estimated_duration_minutes: m.workOrders.durationLabel,
  });
  const blocked = useBlocked(feedback.problem);

  const hasCustomer = customerId !== "";
  const addresses = useQuery({
    queryKey: ["work-orders", "form", "addresses", customerId],
    queryFn: () => listCustomerAddresses(customerId),
    enabled: hasCustomer,
  });
  const contacts = useQuery({
    queryKey: ["work-orders", "form", "contacts", customerId],
    queryFn: () => listCustomerContacts(customerId),
    enabled: hasCustomer,
  });
  const assets = useQuery({
    queryKey: ["work-orders", "form", "assets", customerId],
    queryFn: () => listCustomerAssets(customerId),
    enabled: hasCustomer,
  });
  const services = useQuery({
    queryKey: ["work-orders", "form", "services"],
    queryFn: listActiveServices,
    staleTime: 60_000,
  });

  // The main address is chosen for the person, when the customer has one and nothing is chosen yet [UX-11]
  const addressList = addresses.data;
  React.useEffect(() => {
    if (!addressList || form.getValues("address_id") !== "") return;
    const main =
      addressList.find((address) => address.is_primary) ??
      (addressList.length === 1 ? addressList[0] : undefined);
    if (main) form.setValue("address_id", main.id);
  }, [addressList, form]);

  // The duration comes from the service until the person types one of their own
  const serviceList = services.data;
  React.useEffect(() => {
    if (editing || durationTouched || !serviceList) return;
    const service = serviceList.find((item) => item.id === serviceId);
    form.setValue(
      "estimated_duration_minutes",
      service ? String(service.estimated_duration_minutes) : "",
    );
  }, [editing, durationTouched, serviceList, serviceId, form]);

  function applyCustomer(next: ChosenCustomer | null) {
    setChosen(next);
    form.setValue("customer_id", next?.id ?? "", {
      shouldValidate: form.formState.isSubmitted,
    });
    // What belonged to the other customer does not belong to this one
    form.setValue("address_id", "");
    form.setValue("contact_id", "");
    form.setValue("asset_id", "");
  }

  function onCustomerChange(next: ChosenCustomer | null) {
    if (next === null) {
      applyCustomer(null);
      return;
    }
    // Changing the customer of an order that exists clears the contact, the address and the equipment: the person confirms first (BR-WO-30)
    if (editing && order && next.id !== order.customer.id) {
      setPending(next);
      return;
    }
    applyCustomer(next);
  }

  const create = useMutation({
    mutationFn: (input: Parameters<typeof createWorkOrder>[0]) =>
      createWorkOrder(input, idempotency.forPayload(input)),
  });
  const update = useMutation({
    mutationFn: (input: Parameters<typeof updateWorkOrder>) =>
      updateWorkOrder(...input),
  });
  const submitting = create.isPending || update.isPending;

  function failWith(error: unknown) {
    if (error instanceof ApiError && error.code === "work_order_locked") {
      feedback.setProblem({
        kind: "custom",
        title: m.workOrders.lockedTitle,
        body: m.workOrders.lockedBody,
      });
      feedback.requestFocus();
      return;
    }
    if (error instanceof ApiError && error.code === "field_not_editable") {
      feedback.setProblem({
        kind: "custom",
        title: m.workOrders.notEditableTitle,
        body: m.workOrders.notEditableBody,
      });
      feedback.requestFocus();
      return;
    }
    feedback.applyApiError(error);
    if (error instanceof ApiError && error.isValidation) {
      // The two refusals that a person can act on have their own sentence
      if (error.fieldErrors.customer_id?.[0]?.code === "reference_inactive")
        form.setError("customer_id", {
          type: "server",
          message: m.workOrders.customerArchivedBody,
        });
      if (error.fieldErrors.service_id?.[0]?.code === "reference_inactive")
        form.setError("service_id", {
          type: "server",
          message: m.workOrders.serviceInactiveBody,
        });
    }
  }

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);

    const due = dueInstant(values, timeZone);
    if (due === undefined) {
      form.setError("due_date", {
        type: "validate",
        message: m.workOrders.dueInvalid,
      });
      feedback.requestFocus();
      return;
    }
    if (!editing && due !== null && isPast(due)) {
      form.setError("due_date", {
        type: "validate",
        message: m.workOrders.duePast,
      });
      feedback.requestFocus();
      return;
    }

    try {
      let saved: WorkOrder;
      if (editing && order) {
        const body: Parameters<typeof updateWorkOrder>[1] = {};
        if (values.customer_id !== order.customer.id) {
          body.customer_id = values.customer_id;
          body.address_id = values.address_id;
          if (values.contact_id !== "") body.contact_id = values.contact_id;
          if (values.asset_id !== "") body.asset_id = values.asset_id;
        } else {
          if (open("address_id") && values.address_id !== order.address.id)
            body.address_id = values.address_id;
          if (
            open("contact_id") &&
            values.contact_id !== (order.contact?.id ?? "")
          )
            body.contact_id =
              values.contact_id === "" ? null : values.contact_id;
          if (open("asset_id") && values.asset_id !== (order.asset?.id ?? ""))
            body.asset_id = values.asset_id === "" ? null : values.asset_id;
        }
        if (open("service_id") && values.service_id !== order.service.id)
          body.service_id = values.service_id;
        if (open("description") && values.description !== order.description)
          body.description = values.description;
        if (open("priority") && values.priority !== order.priority)
          body.priority = values.priority;
        if (
          open("due_at") &&
          due !==
            (order.due_at
              ? new Date(order.due_at).toISOString().replace(/\.\d{3}Z$/, "Z")
              : null)
        )
          body.due_at = due;

        if (Object.keys(body).length === 0) {
          toast.show(m.workOrders.nothingToSave);
          return;
        }
        saved = await update.mutateAsync([order.id, body]);
      } else {
        saved = await create.mutateAsync({
          customer_id: values.customer_id,
          address_id: values.address_id,
          service_id: values.service_id,
          description: values.description,
          priority: values.priority,
          ...(values.contact_id === ""
            ? {}
            : { contact_id: values.contact_id }),
          ...(values.asset_id === "" ? {} : { asset_id: values.asset_id }),
          ...(due === null ? {} : { due_at: due }),
          ...(values.estimated_duration_minutes === ""
            ? {}
            : {
                estimated_duration_minutes: Number(
                  values.estimated_duration_minutes,
                ),
              }),
        });
        idempotency.done();
      }
      void queryClient.invalidateQueries({ queryKey: ["work-orders"] });
      void queryClient.invalidateQueries({ queryKey: ["customers"] });
      toast.show(editing ? m.workOrders.saved : m.workOrders.createdToast);
      router.push(`/work-orders/${saved.id}`);
    } catch (error) {
      failWith(error);
    }
  }, feedback.requestFocus);

  const errors = form.formState.errors;
  const customerFieldError = errors.customer_id?.message;
  const noAddresses =
    hasCustomer && addresses.isSuccess && addresses.data.length === 0;
  const noServices = services.isSuccess && services.data.length === 0;
  const currentServiceMissing =
    editing &&
    order &&
    services.data &&
    !services.data.some((service) => service.id === order.service.id);

  return (
    <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
      <FormFeedback
        feedback={feedback}
        onReload={() => window.location.reload()}
      />

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          <Card className="flex flex-col gap-4">
            <CardTitle>{m.workOrders.customerAndPlace}</CardTitle>

            {open("customer_id") ? (
              <div className="flex flex-col gap-1">
                <FormField
                  label={m.workOrders.customerLabel}
                  hint={m.workOrders.customerHint}
                  error={customerFieldError}
                >
                  {(control) => (
                    <CustomerCombobox
                      id={control.id}
                      describedBy={control["aria-describedby"]}
                      invalid={control["aria-invalid"] === true}
                      value={chosen}
                      onChange={onCustomerChange}
                    />
                  )}
                </FormField>
                {can("customers.create") ? (
                  <div>
                    <Button asChild variant="plain">
                      <Link href="/customers/new">
                        {m.workOrders.customerAdd}
                      </Link>
                    </Button>
                  </div>
                ) : null}
              </div>
            ) : (
              <ClosedField
                label={m.workOrders.customerLabel}
                value={order?.customer.name}
                reason={whyClosed("customer_id")}
              />
            )}

            {open("address_id") ? (
              <Controller
                control={form.control}
                name="address_id"
                render={({ field }) => (
                  <FormField
                    label={m.workOrders.addressLabel}
                    error={errors.address_id?.message}
                  >
                    {(control) => (
                      <Select
                        {...control}
                        name={field.name}
                        ref={field.ref}
                        value={field.value}
                        disabled={!hasCustomer || addresses.isPending}
                        onBlur={field.onBlur}
                        onChange={(event) => field.onChange(event.target.value)}
                      >
                        <option value="">
                          {hasCustomer
                            ? m.workOrders.selectService
                            : m.workOrders.selectCustomerFirst}
                        </option>
                        {addresses.data?.map((address) => (
                          <option key={address.id} value={address.id}>
                            {address.is_primary
                              ? `${m.workOrders.addressMain} - `
                              : ""}
                            {address.label}: {address.street}
                            {address.number ? `, ${address.number}` : ""} -{" "}
                            {address.city}
                          </option>
                        ))}
                      </Select>
                    )}
                  </FormField>
                )}
              />
            ) : (
              <ClosedField
                label={m.workOrders.addressLabel}
                value={`${order?.address.label}: ${order?.address.street}${order?.address.number ? `, ${order.address.number}` : ""} - ${order?.address.city}`}
                reason={whyClosed("address_id")}
              />
            )}
            {noAddresses ? (
              <Alert tone="warning">
                {m.workOrders.noAddress}{" "}
                <Link
                  href={`/customers/${customerId}`}
                  className="text-text-link hover:underline"
                >
                  {m.workOrders.noAddressAction}
                </Link>
              </Alert>
            ) : null}

            {open("contact_id") ? (
              <FormField
                label={m.workOrders.contactLabel}
                optional
                error={errors.contact_id?.message}
              >
                {(control) => (
                  <Select
                    {...control}
                    disabled={!hasCustomer || contacts.isPending}
                    {...form.register("contact_id")}
                  >
                    <option value="">
                      {editing
                        ? m.workOrders.selectNone
                        : m.workOrders.mainContactDefault}
                    </option>
                    {contacts.data?.map((contact) => (
                      <option key={contact.id} value={contact.id}>
                        {contact.name}
                        {contact.is_primary
                          ? ` (${m.workOrders.mainContactDefault.toLowerCase()})`
                          : ""}
                      </option>
                    ))}
                  </Select>
                )}
              </FormField>
            ) : (
              <ClosedField
                label={m.workOrders.contactLabel}
                value={order?.contact?.name ?? "-"}
                reason={whyClosed("contact_id")}
              />
            )}

            {open("asset_id") ? (
              <FormField
                label={m.workOrders.assetLabel}
                optional
                error={errors.asset_id?.message}
              >
                {(control) => (
                  <Select
                    {...control}
                    disabled={!hasCustomer || assets.isPending}
                    {...form.register("asset_id")}
                  >
                    <option value="">{m.workOrders.selectNone}</option>
                    {assets.data?.map((asset) => (
                      <option key={asset.id} value={asset.id}>
                        {[asset.asset_type, asset.brand, asset.model]
                          .filter(Boolean)
                          .join(" ")}
                        {asset.serial_number
                          ? ` (SN ${asset.serial_number})`
                          : ""}
                      </option>
                    ))}
                  </Select>
                )}
              </FormField>
            ) : (
              <ClosedField
                label={m.workOrders.assetLabel}
                value={order?.asset?.asset_type ?? "-"}
                reason={whyClosed("asset_id")}
              />
            )}
          </Card>

          <Card className="flex flex-col gap-4">
            <CardTitle>{m.workOrders.attendance}</CardTitle>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
              <div className="md:col-span-2">
                {open("service_id") ? (
                  <FormField
                    label={m.workOrders.serviceLabel}
                    error={errors.service_id?.message}
                  >
                    {(control) => (
                      <Select
                        {...control}
                        disabled={services.isPending}
                        {...form.register("service_id")}
                      >
                        <option value="">{m.workOrders.selectService}</option>
                        {currentServiceMissing && order ? (
                          <option value={order.service.id}>
                            {order.service.name}
                          </option>
                        ) : null}
                        {services.data?.map((service) => (
                          <option key={service.id} value={service.id}>
                            {service.name}
                          </option>
                        ))}
                      </Select>
                    )}
                  </FormField>
                ) : (
                  <ClosedField
                    label={m.workOrders.serviceLabel}
                    value={order?.service.name}
                    reason={whyClosed("service_id")}
                  />
                )}
              </div>
              {editing ? (
                <ClosedField
                  label={m.workOrders.durationLabel}
                  value={order?.estimated_duration_minutes}
                  reason={m.workOrders.durationFixed}
                />
              ) : (
                <FormField
                  label={m.workOrders.durationLabel}
                  error={errors.estimated_duration_minutes?.message}
                >
                  {(control) => (
                    <Input
                      inputMode="numeric"
                      autoComplete="off"
                      {...control}
                      {...form.register("estimated_duration_minutes", {
                        onChange: () => setDurationTouched(true),
                      })}
                    />
                  )}
                </FormField>
              )}
            </div>
            {noServices ? (
              <Alert tone="warning">
                {m.workOrders.noServices}{" "}
                {can("services.manage") ? (
                  <Link
                    href="/services"
                    className="text-text-link hover:underline"
                  >
                    {m.workOrders.noServicesAction}
                  </Link>
                ) : null}
              </Alert>
            ) : null}

            {open("description") ? (
              <FormField
                label={m.workOrders.descriptionLabel}
                hint={
                  <span className="flex justify-between gap-2">
                    <span>{m.workOrders.descriptionHint}</span>
                    <span aria-hidden="true">
                      {m.workOrders.counter(description.length)}
                    </span>
                  </span>
                }
                error={errors.description?.message}
              >
                {(control) => (
                  <Textarea
                    rows={5}
                    maxLength={DESCRIPTION_MAX + 200}
                    {...control}
                    {...form.register("description")}
                  />
                )}
              </FormField>
            ) : (
              <ClosedField
                label={m.workOrders.descriptionLabel}
                value={order?.description}
                reason={whyClosed("description")}
              />
            )}
          </Card>
        </div>

        <div className="flex flex-col gap-4">
          <Card className="flex flex-col gap-3">
            <CardTitle>{m.workOrders.priorityTitle}</CardTitle>
            {open("priority") ? (
              <fieldset className="flex flex-col gap-1">
                <legend className="sr-only">
                  {m.workOrders.priorityRadio}
                </legend>
                {PRIORITIES.map((priority) => (
                  <label
                    key={priority}
                    className="flex items-center gap-2 type-body-md max-md:min-h-11"
                  >
                    <input
                      type="radio"
                      value={priority}
                      className="size-4"
                      {...form.register("priority")}
                    />
                    {m.priority[priority]}
                  </label>
                ))}
              </fieldset>
            ) : (
              <ClosedField
                label={m.workOrders.priorityTitle}
                value={order ? m.priority[order.priority] : ""}
                reason={whyClosed("priority")}
              />
            )}
          </Card>

          <Card className="flex flex-col gap-3">
            <CardTitle>{m.workOrders.dueTitle}</CardTitle>
            {open("due_at") ? (
              <>
                <div className="grid grid-cols-2 gap-3">
                  <FormField
                    label={m.workOrders.dueDateLabel}
                    optional
                    error={errors.due_date?.message ?? errors.due_at?.message}
                  >
                    {(control) => (
                      <Input
                        type="date"
                        {...control}
                        {...form.register("due_date")}
                      />
                    )}
                  </FormField>
                  <FormField
                    label={m.workOrders.dueTimeLabel}
                    optional
                    error={errors.due_time?.message}
                  >
                    {(control) => (
                      <Input
                        type="time"
                        {...control}
                        {...form.register("due_time")}
                      />
                    )}
                  </FormField>
                </div>
                <p className="type-body-sm text-text-secondary">
                  {m.workOrders.dueHint}
                </p>
              </>
            ) : (
              <ClosedField
                label={m.workOrders.dueTitle}
                value={order?.due_at ? "" : m.workOrders.noDue}
                reason={whyClosed("due_at")}
              />
            )}
          </Card>
        </div>
      </div>

      {editing ? null : (
        <p className="type-body-sm text-text-secondary">
          {m.workOrders.formLater}
        </p>
      )}

      <div className="flex justify-end gap-2">
        <Button asChild variant="secondary">
          <Link
            href={
              editing && order ? `/work-orders/${order.id}` : "/work-orders"
            }
          >
            {m.dialog.back}
          </Link>
        </Button>
        <Button
          type="submit"
          variant="primary"
          loading={submitting}
          disabled={submitting || blocked}
        >
          {submitting
            ? m.workOrders.submitting
            : editing
              ? m.workOrders.submitSave
              : m.workOrders.submitCreate}
        </Button>
      </div>

      <ConfirmDialog
        open={pending !== null}
        onOpenChange={(next) => {
          if (!next) setPending(null);
        }}
        title={m.workOrders.changeCustomerTitle}
        description={m.workOrders.changeCustomerBody}
        confirmLabel={m.workOrders.changeCustomerConfirm}
        onConfirm={() => {
          applyCustomer(pending);
          setPending(null);
        }}
      />
    </form>
  );
}

function FormSkeleton() {
  return (
    <LoadingRegion label={m.workOrders.loading}>
      <div className="flex flex-col gap-4">
        <Skeleton className="h-48 w-full" />
        <Skeleton className="h-40 w-full" />
      </div>
    </LoadingRegion>
  );
}

/** The customer of `?customer_id=` (the button "Nova ordem" of SCR-15), read for its name; an id that is not a customer is simply not preselected. */
function NewOrder() {
  const params = useSearchParams();
  const id = params.get("customer_id");
  const query = useQuery({
    queryKey: ["customer-name", id],
    queryFn: () => getCustomerName(id as string),
    enabled: Boolean(id),
    retry: false,
  });

  if (id && query.isPending) return <FormSkeleton />;
  return (
    <OrderForm
      order={null}
      presetCustomer={id && query.data ? { id, name: query.data } : null}
    />
  );
}

/** SCR-11, editing: the order is read first; closed and cancelled orders are not editable (409 `work_order_locked`). */
function EditOrder({ id }: { id: string }) {
  const query = useQuery({
    queryKey: ["work-orders", "detail", id],
    queryFn: () => getWorkOrder(id),
  });

  if (query.isPending) return <FormSkeleton />;
  if (query.error) {
    const missing =
      query.error instanceof ApiError && query.error.kind === "not_found";
    return (
      <Alert
        tone="critical"
        title={missing ? m.workOrders.notFoundTitle : m.workOrders.loadFailed}
      >
        {missing ? m.workOrders.notFoundBody : errorMessage(query.error)}
        {missing ? null : (
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        )}
      </Alert>
    );
  }
  if (
    isLocked(query.data.status) ||
    !query.data.allowed_actions.includes("edit")
  ) {
    return <Alert tone="warning">{m.workOrders.editBlockedStatus}</Alert>;
  }
  return <OrderForm order={query.data} presetCustomer={null} />;
}

/** SCR-11 (US-WO-01, 06, 07): `/work-orders/new` and `/work-orders/[id]/edit`, for `work_orders.create` and `work_orders.update`. */
export function WorkOrderFormPage({ id }: { id?: string }) {
  const { can } = useSession();
  const allowed = id ? can("work_orders.update") : can("work_orders.create");
  if (!allowed) return <ForbiddenPage />;

  return (
    <>
      <PageHeader
        title={id ? m.workOrders.formEdit : m.workOrders.formNew}
        back={
          id
            ? { href: `/work-orders/${id}`, label: m.workOrders.back }
            : { href: "/work-orders", label: m.workOrders.back }
        }
      />
      {id ? <EditOrder id={id} /> : <NewOrder />}
    </>
  );
}
