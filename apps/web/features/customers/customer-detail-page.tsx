"use client";

import * as React from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { formatPhone } from "@/shared/lib/format";
import {
  ActionsMenu,
  ConfirmDialog,
  errorMessage,
  LoadingRegion,
  PageHeader,
  useRetained,
  type MenuAction,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Badge } from "@/shared/ui/badge";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Select } from "@/shared/ui/select";
import { Skeleton } from "@/shared/ui/skeleton";
import { useToast } from "@/shared/ui/toast";

import { AddressDialog } from "./address-dialog";
import {
  archiveAddress,
  archiveAsset,
  archiveCustomer,
  deleteContact,
  getCustomer,
  revealDocument,
  type CustomerAddress,
  type CustomerAsset,
  type CustomerContact,
  type CustomerDetail,
} from "./api";
import { AssetDialog } from "./asset-dialog";
import { ContactDialog } from "./contact-dialog";

function formatPostalCode(value: string): string {
  return /^\d{8}$/.test(value)
    ? `${value.slice(0, 5)}-${value.slice(5)}`
    : value;
}

function addressLine(address: CustomerAddress): string {
  const street = [address.street, address.number].filter(Boolean).join(", ");
  const place = `${address.city} - ${address.state}, ${formatPostalCode(address.postal_code)}`;
  return [street, address.district, place].filter(Boolean).join(", ");
}

function formatInstalled(value: string): string {
  const [year, month, day] = value.split("-");
  return `${day}/${month}/${year}`;
}

function Section({
  title,
  action,
  children,
}: {
  title: string;
  action?: React.ReactNode;
  children: React.ReactNode;
}) {
  return (
    <Card className="flex flex-col gap-3">
      <div className="flex items-center justify-between gap-2">
        <CardTitle>{title}</CardTitle>
      </div>
      {children}
      {action ? <div>{action}</div> : null}
    </Card>
  );
}

function Field({
  label,
  children,
}: {
  label: string;
  children: React.ReactNode;
}) {
  return (
    <div className="flex flex-col gap-0.5">
      <dt className="type-body-sm text-text-secondary">{label}</dt>
      <dd className="type-body-md">{children}</dd>
    </div>
  );
}

/**
 * The document of the customer: masked by default; "Revelar" asks the API (`customers.view_sensitive`, no audit event in the MVP)
 * and shows it in the clear until "Ocultar" or until the person leaves the screen, because the value lives only in this component.
 * The change is announced in a polite region, without reading the number out.
 */
function DocumentField({
  customer,
  canReveal,
}: {
  customer: CustomerDetail;
  canReveal: boolean;
}) {
  const label =
    customer.type === "company" ? m.customers.cnpj : m.customers.cpf;
  const [revealed, setRevealed] = React.useState<string | null>(null);
  const [announcement, setAnnouncement] = React.useState("");
  const [failed, setFailed] = React.useState(false);

  const reveal = useMutation({
    mutationFn: () => revealDocument(customer.id),
    onSuccess: (data) => {
      setFailed(false);
      setRevealed(data.document_formatted);
      setAnnouncement(m.customers.revealedAnnounce(label));
    },
    onError: () => setFailed(true),
  });

  if (!customer.has_document) {
    return <Field label={label}>{m.customers.noDocument}</Field>;
  }

  return (
    <div className="flex flex-col gap-0.5">
      <dt className="type-body-sm text-text-secondary">{label}</dt>
      <dd className="type-body-md">
        <div className="flex items-center justify-between gap-2">
          <span data-testid="document-value">
            {revealed ?? customer.document_masked}
          </span>
          {canReveal ? (
            revealed === null ? (
              <Button
                variant="plain"
                aria-label={m.customers.revealLabel(label)}
                loading={reveal.isPending}
                disabled={reveal.isPending}
                onClick={() => reveal.mutate()}
              >
                {reveal.isPending ? m.customers.revealing : m.customers.reveal}
              </Button>
            ) : (
              <Button
                variant="plain"
                aria-label={m.customers.hideLabel(label)}
                onClick={() => {
                  setRevealed(null);
                  setAnnouncement(m.customers.hiddenAnnounce(label));
                }}
              >
                {m.customers.hide}
              </Button>
            )
          ) : null}
        </div>
        {failed ? (
          <p role="alert" className="type-body-sm text-text-critical">
            {m.customers.revealFailed}
          </p>
        ) : null}
        <p role="status" className="sr-only">
          {announcement}
        </p>
      </dd>
    </div>
  );
}

type Dialog =
  | { kind: "contact"; contact: CustomerContact | null }
  | { kind: "address"; address: CustomerAddress | null }
  | { kind: "asset"; asset: CustomerAsset | null }
  | { kind: "delete-contact"; contact: CustomerContact }
  | { kind: "archive-address"; address: CustomerAddress }
  | { kind: "archive-asset"; asset: CustomerAsset }
  | { kind: "archive-customer" }
  | null;

function DeleteContactDialog({
  customerId,
  contact,
  others,
  onClose,
}: {
  customerId: string;
  contact: CustomerContact | null;
  others: readonly CustomerContact[];
  onClose: () => void;
}) {
  const toast = useToast();
  const queryClient = useQueryClient();
  const shown = useRetained(contact);
  const [replacement, setReplacement] = React.useState("");
  const needsReplacement = shown?.is_primary === true && others.length > 0;

  // The chosen contact, or the first of the others until the person chooses
  const chosen = others.some((other) => other.id === replacement)
    ? replacement
    : (others[0]?.id ?? "");

  return (
    <ConfirmDialog
      open={contact !== null}
      onOpenChange={(open) => !open && onClose()}
      title={shown ? m.customers.deleteContactTitle(shown.name) : ""}
      description={
        needsReplacement
          ? m.customers.deleteContactPrimary
          : m.customers.deleteContactBody
      }
      confirmLabel={m.customers.deleteContactConfirm}
      destructive
      confirmDisabled={needsReplacement && chosen === ""}
      onConfirm={async () => {
        if (!contact) return;
        await deleteContact(
          customerId,
          contact.id,
          needsReplacement ? chosen : null,
        );
        await queryClient.invalidateQueries({
          queryKey: ["customer", customerId],
        });
        toast.show(m.customers.contactDeleted);
      }}
    >
      {needsReplacement ? (
        <div className="flex flex-col gap-1">
          <label htmlFor="new-primary" className="type-label">
            {m.customers.newPrimary}
          </label>
          <Select
            id="new-primary"
            value={chosen}
            onChange={(event) => setReplacement(event.target.value)}
          >
            {others.map((other) => (
              <option key={other.id} value={other.id}>
                {other.name}
              </option>
            ))}
          </Select>
          <p className="type-body-sm text-text-secondary">
            {m.customers.deleteContactBody}
          </p>
        </div>
      ) : null}
    </ConfirmDialog>
  );
}

function CustomerDetail({ customer }: { customer: CustomerDetail }) {
  const { can } = useSession();
  const router = useRouter();
  const toast = useToast();
  const queryClient = useQueryClient();
  const [dialog, setDialog] = React.useState<Dialog>(null);
  const archived = customer.archived_at !== null;
  const canUpdate = can("customers.update") && !archived;
  const canAssets = can("customers.assets") && !archived;
  const refresh = () =>
    queryClient.invalidateQueries({ queryKey: ["customer", customer.id] });

  const company = customer.type === "company";
  const retainedAddress = useRetained(
    dialog?.kind === "archive-address" ? dialog.address : null,
  );
  const retainedAsset = useRetained(
    dialog?.kind === "archive-asset" ? dialog.asset : null,
  );
  const contactDialog = dialog?.kind === "contact" ? dialog : null;
  const addressDialog = dialog?.kind === "address" ? dialog : null;
  const assetDialog = dialog?.kind === "asset" ? dialog : null;
  const contactToDelete =
    dialog?.kind === "delete-contact" ? dialog.contact : null;
  const close = () => setDialog(null);

  const menu: MenuAction[] =
    can("customers.delete") && !archived
      ? [
          {
            key: "archive",
            label: m.customers.archive,
            destructive: true,
            onSelect: () => setDialog({ kind: "archive-customer" }),
          },
        ]
      : [];

  return (
    <>
      <PageHeader
        title={customer.name}
        back={{ href: "/customers", label: m.customers.back }}
        badges={
          <>
            <Badge tone="neutral">
              {company
                ? m.customers.typeBadgeCompany
                : m.customers.typeBadgeIndividual}
            </Badge>
            {archived ? (
              <Badge tone="neutral">{m.customers.archivedBadge}</Badge>
            ) : null}
          </>
        }
      >
        {canUpdate ? (
          <Button asChild variant="secondary">
            <Link href={`/customers/${customer.id}/edit`}>
              {m.customers.edit}
            </Link>
          </Button>
        ) : null}
        <ActionsMenu actions={menu} label={m.customers.moreActions} />
        {can("work_orders.create") && !archived ? (
          <Button asChild variant="primary">
            <Link href={`/work-orders/new?customer_id=${customer.id}`}>
              {m.customers.newOrder}
            </Link>
          </Button>
        ) : null}
      </PageHeader>

      {archived ? (
        <Alert tone="info" className="mb-4">
          {m.customers.archivedNotice}
        </Alert>
      ) : null}

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 max-lg:order-2 lg:col-span-2">
          <Section
            title={m.customers.contacts}
            action={
              canUpdate ? (
                <Button
                  variant="plain"
                  onClick={() => setDialog({ kind: "contact", contact: null })}
                >
                  {m.customers.addContact}
                </Button>
              ) : null
            }
          >
            {customer.contacts.length === 0 ? (
              <p className="type-body-md text-text-secondary">
                {m.customers.noContacts}
              </p>
            ) : (
              <ul className="divide-y divide-border-default">
                {customer.contacts.map((contact) => (
                  <li
                    key={contact.id}
                    className="flex items-start justify-between gap-3 py-3 first:pt-0"
                  >
                    <div className="min-w-0">
                      <p className="type-label">{contact.name}</p>
                      <p className="type-body-sm text-text-secondary">
                        {[
                          contact.role_title,
                          contact.is_primary ? m.customers.primary : null,
                        ]
                          .filter(Boolean)
                          .join(" · ")}
                      </p>
                      <p className="type-body-md">
                        {[
                          contact.phone ? formatPhone(contact.phone) : null,
                          contact.email,
                        ]
                          .filter(Boolean)
                          .join(" · ")}
                      </p>
                    </div>
                    {canUpdate ? (
                      <div className="flex shrink-0 gap-3">
                        <Button
                          variant="plain"
                          aria-label={m.customers.editOf(contact.name)}
                          onClick={() =>
                            setDialog({ kind: "contact", contact })
                          }
                        >
                          {m.customers.edit}
                        </Button>
                        <Button
                          variant="plain"
                          aria-label={m.customers.deleteOf(contact.name)}
                          onClick={() =>
                            setDialog({ kind: "delete-contact", contact })
                          }
                        >
                          {m.customers.delete}
                        </Button>
                      </div>
                    ) : null}
                  </li>
                ))}
              </ul>
            )}
          </Section>

          <Section
            title={m.customers.addresses}
            action={
              canUpdate ? (
                <Button
                  variant="plain"
                  onClick={() => setDialog({ kind: "address", address: null })}
                >
                  {m.customers.addAddress}
                </Button>
              ) : null
            }
          >
            {customer.addresses.length === 0 ? (
              <Alert tone="warning">
                {m.customers.noAddresses} {m.customers.addressRequired}
              </Alert>
            ) : (
              <ul className="divide-y divide-border-default">
                {customer.addresses.map((address) => (
                  <li
                    key={address.id}
                    className="flex items-start justify-between gap-3 py-3 first:pt-0"
                  >
                    <div className="min-w-0">
                      <p className="type-label">
                        {address.label}
                        {address.is_primary ? ` · ${m.customers.primary}` : ""}
                      </p>
                      <p className="type-body-md">{addressLine(address)}</p>
                      {address.access_notes ? (
                        <p className="type-body-sm text-text-secondary">
                          {m.customers.accessNotes}: {address.access_notes}
                        </p>
                      ) : null}
                    </div>
                    {canUpdate ? (
                      <div className="flex shrink-0 gap-3">
                        <Button
                          variant="plain"
                          aria-label={m.customers.editOf(address.label)}
                          onClick={() =>
                            setDialog({ kind: "address", address })
                          }
                        >
                          {m.customers.edit}
                        </Button>
                        <Button
                          variant="plain"
                          aria-label={m.customers.archiveOf(address.label)}
                          onClick={() =>
                            setDialog({ kind: "archive-address", address })
                          }
                        >
                          {m.customers.archiveAction}
                        </Button>
                      </div>
                    ) : null}
                  </li>
                ))}
              </ul>
            )}
          </Section>

          <Section
            title={m.customers.assets}
            action={
              canAssets ? (
                <Button
                  variant="plain"
                  onClick={() => setDialog({ kind: "asset", asset: null })}
                >
                  {m.customers.addAsset}
                </Button>
              ) : null
            }
          >
            {customer.assets.length === 0 ? (
              <p className="type-body-md text-text-secondary">
                {m.customers.noAssets}
              </p>
            ) : (
              <ul className="divide-y divide-border-default">
                {customer.assets.map((asset) => (
                  <li
                    key={asset.id}
                    className="flex items-start justify-between gap-3 py-3 first:pt-0"
                  >
                    <div className="min-w-0">
                      <p className="type-label">{asset.asset_type}</p>
                      <p className="type-body-sm text-text-secondary">
                        {[
                          asset.brand,
                          asset.model
                            ? `${m.customers.modelOf} ${asset.model}`
                            : null,
                          asset.serial_number
                            ? `${m.customers.serial} ${asset.serial_number}`
                            : null,
                        ]
                          .filter(Boolean)
                          .join(" · ")}
                      </p>
                      {asset.installed_on ? (
                        <p className="type-body-sm text-text-secondary">
                          {m.customers.installedAt(
                            formatInstalled(asset.installed_on),
                          )}
                        </p>
                      ) : null}
                    </div>
                    {canAssets ? (
                      <div className="flex shrink-0 gap-3">
                        <Button
                          variant="plain"
                          aria-label={m.customers.editOf(asset.asset_type)}
                          onClick={() => setDialog({ kind: "asset", asset })}
                        >
                          {m.customers.edit}
                        </Button>
                        <Button
                          variant="plain"
                          aria-label={m.customers.archiveOf(asset.asset_type)}
                          onClick={() =>
                            setDialog({ kind: "archive-asset", asset })
                          }
                        >
                          {m.customers.archiveAction}
                        </Button>
                      </div>
                    ) : null}
                  </li>
                ))}
              </ul>
            )}
          </Section>

          <Section title={m.customers.orders}>
            <div className="py-4 text-center">
              <h3 className="type-heading-sm">
                {m.customers.ordersEmptyTitle}
              </h3>
              <p className="mx-auto mt-1 max-w-prose type-body-md text-text-secondary">
                {m.customers.ordersEmptyBody}
              </p>
            </div>
          </Section>
        </div>

        <div className="flex flex-col gap-4 max-lg:order-1">
          <Card className="flex flex-col gap-3">
            <CardTitle>{m.customers.data}</CardTitle>
            <dl className="flex flex-col gap-3">
              <Field
                label={company ? m.customers.legalName : m.customers.fullName}
              >
                {customer.name}
              </Field>
              {company && customer.trade_name ? (
                <Field label={m.customers.tradeName}>
                  {customer.trade_name}
                </Field>
              ) : null}
              <DocumentField
                key={customer.id}
                customer={customer}
                canReveal={can("customers.view_sensitive")}
              />
              <Field label={m.customers.email}>{customer.email ?? "-"}</Field>
              <Field label={m.customers.phone}>
                {customer.phone ? formatPhone(customer.phone) : "-"}
              </Field>
            </dl>
          </Card>
          <Card className="flex flex-col gap-2">
            <CardTitle>{m.customers.notes}</CardTitle>
            <p className="type-body-md">
              {customer.internal_notes || m.customers.noNotes}
            </p>
          </Card>
        </div>
      </div>

      <ContactDialog
        customerId={customer.id}
        contact={contactDialog?.contact ?? null}
        first={customer.contacts.length === 0}
        open={contactDialog !== null}
        onOpenChange={(open) => !open && close()}
      />
      <AddressDialog
        customerId={customer.id}
        address={addressDialog?.address ?? null}
        first={customer.addresses.length === 0}
        open={addressDialog !== null}
        onOpenChange={(open) => !open && close()}
      />
      <AssetDialog
        customerId={customer.id}
        asset={assetDialog?.asset ?? null}
        addresses={customer.addresses}
        open={assetDialog !== null}
        onOpenChange={(open) => !open && close()}
      />
      <DeleteContactDialog
        customerId={customer.id}
        contact={contactToDelete}
        others={customer.contacts.filter(
          (contact) => contact.id !== contactToDelete?.id,
        )}
        onClose={close}
      />
      <ConfirmDialog
        open={dialog?.kind === "archive-address"}
        onOpenChange={(open) => !open && close()}
        title={
          retainedAddress
            ? m.customers.archiveAddressTitle(retainedAddress.label)
            : ""
        }
        description={m.customers.archiveAddressBody}
        confirmLabel={m.customers.archiveAddressConfirm}
        destructive
        onConfirm={async () => {
          if (dialog?.kind !== "archive-address") return;
          await archiveAddress(customer.id, dialog.address.id);
          await refresh();
          void queryClient.invalidateQueries({ queryKey: ["customers"] });
          toast.show(m.customers.addressArchived);
        }}
      />
      <ConfirmDialog
        open={dialog?.kind === "archive-asset"}
        onOpenChange={(open) => !open && close()}
        title={
          retainedAsset
            ? m.customers.archiveAssetTitle(retainedAsset.asset_type)
            : ""
        }
        description={m.customers.archiveAssetBody}
        confirmLabel={m.customers.archiveAssetConfirm}
        destructive
        onConfirm={async () => {
          if (dialog?.kind !== "archive-asset") return;
          await archiveAsset(customer.id, dialog.asset.id);
          await refresh();
          toast.show(m.customers.assetArchived);
        }}
      />
      <ConfirmDialog
        open={dialog?.kind === "archive-customer"}
        onOpenChange={(open) => !open && close()}
        title={m.customers.archiveTitle}
        description={m.customers.archiveBody(customer.name)}
        confirmLabel={m.customers.archiveConfirm}
        destructive
        onConfirm={async () => {
          await archiveCustomer(customer.id);
          void queryClient.invalidateQueries({ queryKey: ["customers"] });
          void queryClient.invalidateQueries({
            queryKey: ["customer", customer.id],
          });
          toast.show(m.customers.archived);
          router.push("/customers");
        }}
      />
    </>
  );
}

function DetailSkeleton() {
  return (
    <LoadingRegion label={m.customers.loading}>
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 lg:col-span-2">
          <Skeleton className="h-32 w-full" />
          <Skeleton className="h-32 w-full" />
        </div>
        <Skeleton className="h-48 w-full" />
      </div>
    </LoadingRegion>
  );
}

function CustomerLoader({ id }: { id: string }) {
  const query = useQuery({
    queryKey: ["customer", id],
    queryFn: () => getCustomer(id),
  });

  if (query.isPending) return <DetailSkeleton />;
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
  return <CustomerDetail customer={query.data} />;
}

/** SCR-15 (US-CUS-03, 05 to 09): the customer with contacts, addresses, equipment and the (still empty) history of orders. */
export function CustomerDetailPage({ id }: { id: string }) {
  const { can } = useSession();
  return can("customers.view") ? <CustomerLoader id={id} /> : <ForbiddenPage />;
}
