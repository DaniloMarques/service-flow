"use client";

import * as React from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { zodResolver } from "@hookform/resolvers/zod";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Controller, useForm, useWatch } from "react-hook-form";

import { ForbiddenPage } from "@/features/shell";
import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import {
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
import { Skeleton } from "@/shared/ui/skeleton";
import { Textarea } from "@/shared/ui/textarea";
import { useToast } from "@/shared/ui/toast";

import { AddressFields } from "./address-fields";
import {
  createCustomer,
  getCustomer,
  saveAddress,
  updateCustomer,
  type CustomerDetail,
} from "./api";
import { maskDocument } from "./document";
import { addressTouched, customerSchema, type CustomerValues } from "./schemas";

const EMPTY_ADDRESS: CustomerValues["address"] = {
  postal_code: "",
  street: "",
  number: "",
  complement: "",
  district: "",
  city: "",
  state: "",
  country: "BR",
  access_notes: "",
};

function initialValues(customer: CustomerDetail | null): CustomerValues {
  return {
    type: customer?.type ?? "individual",
    name: customer?.name ?? "",
    trade_name: customer?.trade_name ?? "",
    document: "",
    email: customer?.email ?? "",
    phone: customer?.phone ?? "",
    internal_notes: customer?.internal_notes ?? "",
    address: EMPTY_ADDRESS,
  };
}

/** What the API says about a document that already belongs to another customer (409, BR-CUS-05). */
type Duplicate = { id: string; archived: boolean };

function CustomerForm({ customer }: { customer: CustomerDetail | null }) {
  const editing = customer !== null;
  const router = useRouter();
  const toast = useToast();
  const queryClient = useQueryClient();
  const idempotency = useIdempotencyKey();
  const [changingDocument, setChangingDocument] = React.useState(false);
  const [duplicate, setDuplicate] = React.useState<Duplicate | null>(null);

  const form = useForm<CustomerValues>({
    resolver: zodResolver(customerSchema),
    defaultValues: initialValues(customer),
    mode: "onBlur",
    reValidateMode: "onChange",
  });
  const type = useWatch({ control: form.control, name: "type" });
  const company = type === "company";
  const documentLabel = company ? m.customers.cnpj : m.customers.cpf;

  const feedback = useFormFeedback(form, {
    name: company ? m.customers.legalName : m.customers.fullName,
    trade_name: m.customers.tradeName,
    document: documentLabel,
    email: m.customers.email,
    phone: m.customers.phone,
    internal_notes: m.customers.notes,
    "address.postal_code": m.customers.postalCode,
    "address.street": m.customers.street,
    "address.city": m.customers.city,
    "address.state": m.customers.state,
    "address.country": m.customers.country,
  });
  const blocked = useBlocked(feedback.problem);
  const create = useMutation({
    mutationFn: (input: { body: Parameters<typeof createCustomer>[0] }) =>
      createCustomer(input.body, idempotency.forPayload(input.body)),
  });
  const update = useMutation({
    mutationFn: (input: Parameters<typeof updateCustomer>) =>
      updateCustomer(...input),
  });
  const submitting = create.isPending || update.isPending;

  const onSubmit = form.handleSubmit(async (values) => {
    feedback.setProblem(null);
    setDuplicate(null);

    const body = {
      name: values.name,
      trade_name:
        company && values.trade_name !== "" ? values.trade_name : null,
      email: values.email === "" ? null : values.email,
      phone: values.phone === "" ? null : values.phone,
      internal_notes:
        values.internal_notes === "" ? null : values.internal_notes,
    };

    try {
      let saved: CustomerDetail;
      if (editing) {
        saved = await update.mutateAsync([
          customer.id,
          {
            ...body,
            // The document is sent only when the person chose to change it; empty then means "remove"
            ...(changingDocument
              ? { document: values.document === "" ? null : values.document }
              : {}),
          },
        ]);
      } else {
        saved = await create.mutateAsync({
          body: {
            ...body,
            type: values.type,
            ...(values.document === "" ? {} : { document: values.document }),
          },
        });
        idempotency.done();
        if (addressTouched(values.address)) {
          try {
            await saveAddress(saved.id, null, {
              label: m.customers.primary,
              ...values.address,
              number: values.address.number || null,
              complement: values.address.complement || null,
              district: values.address.district || null,
              access_notes: values.address.access_notes || null,
              is_primary: true,
            });
          } catch {
            // The customer is saved and stays (UX-12): the detail says what is missing
            toast.show(m.customers.savedWithoutAddress);
          }
        }
      }
      void queryClient.invalidateQueries({ queryKey: ["customers"] });
      void queryClient.invalidateQueries({ queryKey: ["onboarding"] });
      toast.show(m.customers.saved);
      router.push(`/customers/${saved.id}`);
    } catch (error) {
      if (
        error instanceof ApiError &&
        error.code === "customer_document_duplicate"
      ) {
        const id = error.extensions.existing_customer_id;
        const archived = error.extensions.existing_archived === true;
        if (typeof id === "string") setDuplicate({ id, archived });
        form.setError("document", {
          type: "server",
          message: archived
            ? m.customers.duplicateArchived
            : m.customers.duplicateTitle,
        });
        feedback.requestFocus();
      } else if (
        error instanceof ApiError &&
        error.code === "customer_archived"
      ) {
        feedback.setProblem({
          kind: "custom",
          title: m.customers.archivedCannotEdit,
        });
        feedback.requestFocus();
      } else {
        feedback.applyApiError(error);
      }
    }
  }, feedback.requestFocus);

  return (
    <form onSubmit={onSubmit} noValidate className="flex flex-col gap-4">
      <FormFeedback feedback={feedback} />

      <fieldset className="flex flex-wrap items-center gap-4">
        <legend className="sr-only">{m.customers.formType}</legend>
        <span aria-hidden="true" className="type-label">
          {m.customers.formType}
        </span>
        {(["individual", "company"] as const).map((option) => (
          <label
            key={option}
            className="flex items-center gap-2 type-body-md max-md:min-h-11"
          >
            <input
              type="radio"
              value={option}
              disabled={editing}
              className="size-4"
              {...form.register("type", {
                onChange: () => {
                  form.setValue("document", "");
                  form.clearErrors();
                },
              })}
            />
            {option === "individual"
              ? m.customers.typeIndividual
              : m.customers.typeCompany}
          </label>
        ))}
      </fieldset>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          <Card className="flex flex-col gap-4">
            <CardTitle>{m.customers.identification}</CardTitle>
            <FormField
              label={company ? m.customers.legalName : m.customers.fullName}
              error={form.formState.errors.name?.message}
            >
              {(control) => (
                <Input
                  autoComplete="off"
                  {...control}
                  {...form.register("name")}
                />
              )}
            </FormField>
            {company ? (
              <FormField
                label={m.customers.tradeName}
                optional
                error={form.formState.errors.trade_name?.message}
              >
                {(control) => (
                  <Input {...control} {...form.register("trade_name")} />
                )}
              </FormField>
            ) : null}
            {editing && !changingDocument ? (
              <div className="flex flex-col gap-1">
                <p className="type-label">{documentLabel}</p>
                <p className="type-body-md">
                  {customer.document_masked ?? m.customers.noDocument}
                </p>
                <div>
                  <Button
                    variant="plain"
                    onClick={() => setChangingDocument(true)}
                  >
                    {m.customers.changeDocument}
                  </Button>
                </div>
              </div>
            ) : (
              <div className="flex flex-col gap-1">
                <Controller
                  control={form.control}
                  name="document"
                  render={({ field }) => (
                    <FormField
                      label={documentLabel}
                      optional
                      hint={
                        editing ? m.customers.changeDocumentHint : undefined
                      }
                      error={form.formState.errors.document?.message}
                    >
                      {(control) => (
                        <Input
                          inputMode={company ? "text" : "numeric"}
                          autoComplete="off"
                          autoCapitalize="characters"
                          spellCheck={false}
                          {...control}
                          name={field.name}
                          ref={field.ref}
                          onBlur={field.onBlur}
                          value={field.value}
                          onChange={(event) =>
                            field.onChange(
                              maskDocument(type, event.target.value),
                            )
                          }
                        />
                      )}
                    </FormField>
                  )}
                />
                {duplicate ? (
                  <div>
                    <Button asChild variant="plain">
                      <Link href={`/customers/${duplicate.id}`}>
                        {m.customers.duplicateOpen}
                      </Link>
                    </Button>
                  </div>
                ) : null}
              </div>
            )}
          </Card>

          <Card className="flex flex-col gap-4">
            <div>
              <CardTitle>{m.customers.contact}</CardTitle>
              <p className="type-body-sm text-text-secondary">
                {m.customers.contactIntro}
              </p>
            </div>
            <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
              <FormField
                label={m.customers.email}
                error={form.formState.errors.email?.message}
              >
                {(control) => (
                  <Input
                    type="email"
                    inputMode="email"
                    autoComplete="off"
                    autoCapitalize="none"
                    spellCheck={false}
                    {...control}
                    {...form.register("email")}
                  />
                )}
              </FormField>
              <FormField
                label={m.customers.phone}
                error={form.formState.errors.phone?.message}
              >
                {(control) => (
                  <Input
                    type="tel"
                    inputMode="tel"
                    autoComplete="off"
                    {...control}
                    {...form.register("phone")}
                  />
                )}
              </FormField>
            </div>
          </Card>

          {editing ? null : (
            <Card className="flex flex-col gap-4">
              <div>
                <CardTitle>{m.customers.mainAddress}</CardTitle>
                <p className="type-body-sm text-text-secondary">
                  {m.customers.mainAddressIntro}
                </p>
              </div>
              <AddressFields
                register={form.register}
                errors={form.formState.errors}
                prefix="address."
              />
            </Card>
          )}
        </div>

        <div>
          <Card className="flex flex-col gap-4">
            <CardTitle>{m.customers.internalNotes}</CardTitle>
            <FormField
              label={m.customers.notesHint}
              error={form.formState.errors.internal_notes?.message}
            >
              {(control) => (
                <Textarea
                  rows={5}
                  {...control}
                  {...form.register("internal_notes")}
                />
              )}
            </FormField>
          </Card>
        </div>
      </div>

      <div className="flex justify-end gap-2">
        <Button asChild variant="secondary">
          <Link href={editing ? `/customers/${customer.id}` : "/customers"}>
            {m.dialog.back}
          </Link>
        </Button>
        <Button
          type="submit"
          variant="primary"
          loading={submitting}
          disabled={submitting || blocked}
        >
          {submitting ? m.customers.savingCustomer : m.customers.saveCustomer}
        </Button>
      </div>
    </form>
  );
}

function FormSkeleton() {
  return (
    <LoadingRegion label={m.customers.loading}>
      <div className="flex flex-col gap-4">
        <Skeleton className="h-40 w-full" />
        <Skeleton className="h-32 w-full" />
      </div>
    </LoadingRegion>
  );
}

/** SCR-16, editing: the customer is read first, an archived one is not editable (409 `customer_archived`). */
function EditCustomer({ id }: { id: string }) {
  const query = useQuery({
    queryKey: ["customer", id],
    queryFn: () => getCustomer(id),
  });

  if (query.isPending) return <FormSkeleton />;
  if (query.error) {
    const missing =
      query.error instanceof ApiError && query.error.kind === "not_found";
    return (
      <Alert
        tone="critical"
        title={missing ? m.customers.notFoundTitle : m.customers.loadFailed}
      >
        {missing ? m.customers.notFoundBody : errorMessage(query.error)}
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
  if (query.data.archived_at) {
    return <Alert tone="warning">{m.customers.archivedCannotEdit}</Alert>;
  }
  return <CustomerForm customer={query.data} />;
}

/** SCR-16 (US-CUS-01, 02, 04): `/customers/new` and `/customers/[id]/edit`. For `customers.create` and `customers.update`. */
export function CustomerFormPage({ id }: { id?: string }) {
  const { can } = useSession();
  const allowed = id ? can("customers.update") : can("customers.create");
  if (!allowed) return <ForbiddenPage />;

  return (
    <>
      <PageHeader
        title={id ? m.customers.formEdit : m.customers.formNew}
        back={
          id
            ? { href: `/customers/${id}`, label: m.customers.back }
            : { href: "/customers", label: m.customers.back }
        }
      />
      {id ? <EditCustomer id={id} /> : <CustomerForm customer={null} />}
    </>
  );
}
