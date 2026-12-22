"use client";

import * as React from "react";
import Link from "next/link";
import { useQuery } from "@tanstack/react-query";

import { ApiError } from "@/shared/api-client";
import { m } from "@/shared/i18n";
import { formatPhone } from "@/shared/lib/format";
import {
  DateTime,
  errorMessage,
  LoadingRegion,
  PageHeader,
  PriorityLabel,
  StatusBadge,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { cn } from "@/shared/lib/utils";
import { Alert } from "@/shared/ui/alert";
import { Button } from "@/shared/ui/button";
import { Card, CardTitle } from "@/shared/ui/card";
import { Skeleton } from "@/shared/ui/skeleton";

import { getWorkOrder, type WorkOrder } from "./api";
import { HistoryCard } from "./history-card";
import { OrderCards } from "./order-cards";
import {
  ActionFailure,
  FieldActions,
  FieldBar,
  OfficeActions,
  useOrderWorkflow,
  WorkflowDialogs,
} from "./order-actions";

function Field({
  label,
  children,
}: {
  label: string;
  children: React.ReactNode;
}) {
  return (
    <div className="flex flex-col gap-0.5">
      <dt className="type-label text-text-secondary">{label}</dt>
      <dd className="type-body-md [overflow-wrap:anywhere]">{children}</dd>
    </div>
  );
}

function addressLine(order: WorkOrder): string {
  const { address } = order;
  const street = [address.street, address.number].filter(Boolean).join(", ");
  const postal = /^\d{8}$/.test(address.postal_code)
    ? `${address.postal_code.slice(0, 5)}-${address.postal_code.slice(5)}`
    : address.postal_code;
  return [
    street,
    address.complement,
    address.district,
    `${address.city} - ${address.state}, ${postal}`,
  ]
    .filter(Boolean)
    .join(", ");
}

function PhoneLink({ phone }: { phone: string | null | undefined }) {
  if (!phone) return <>-</>;
  return (
    <span className="flex flex-wrap items-center gap-2">
      <span>{formatPhone(phone)}</span>
      <a
        href={`tel:+${phone.replace(/\D/g, "")}`}
        className="text-text-link hover:underline"
        aria-label={`${m.workOrders.call} ${formatPhone(phone)}`}
      >
        {m.workOrders.call}
      </a>
    </span>
  );
}

/** Banners of the states that need to be read before the rest: waiting (with the reason), cancelled (with its reason) and closed. */
function StateBanner({ order }: { order: WorkOrder }) {
  if (order.status === "waiting") {
    const reason =
      m.workOrders.waitingReason[order.waiting_reason ?? "other"] ?? "";
    return (
      <Alert tone="warning" className="mb-4">
        {m.workOrders.waitingBanner(
          reason,
          new Date(order.status_changed_at).toLocaleDateString("pt-BR", {
            day: "2-digit",
            month: "2-digit",
          }),
        )}
        {order.waiting_note ? ` "${order.waiting_note}"` : ""}
      </Alert>
    );
  }
  if (order.status === "cancelled") {
    return (
      <Alert
        tone="critical"
        role="status"
        title={m.workOrders.cancelledBanner}
        className="mb-4"
      >
        {order.cancellation_reason
          ? m.workOrders.cancelledReason(order.cancellation_reason)
          : null}
      </Alert>
    );
  }
  if (order.status === "closed") {
    return (
      <Alert tone="info" className="mb-4">
        {m.workOrders.closedBanner}
      </Alert>
    );
  }
  return null;
}

/**
 * SCR-10 (US-WO-04, 08 to 24, 32, 33, US-SCH-01) and, for the Technician, its field variant SCR-13: the header with the status and the priority and
 * the actions of the workflow, the problem, the result, the customer with the contact and the address, the service with its instructions, the visit,
 * the deadline, the record and the history. The actions are the ones of `allowed_actions` (status, matrix and permission), so no button exists for
 * an action the API would refuse. The Technician receives the customer without document, notes or e-mail (BR-PER-06): what is not in the answer is
 * not on the screen. The cards of comments, attachments and materials read their own lists and offer what `allowed_actions` says.
 */
function OrderDetail({ order }: { order: WorkOrder }) {
  const { can, me } = useSession();
  const technician = me.membership.role_key === "technician";
  const workflow = useOrderWorkflow(order);
  const headingRef = React.useRef<HTMLDivElement>(null);
  const canUpdateResult = order.allowed_actions.includes("update_result");
  const showResult =
    ["in_progress", "waiting", "completed", "closed"].includes(order.status) &&
    (order.result_summary !== null || canUpdateResult);

  // After an action the focus goes to the title, which now carries the new status
  React.useEffect(() => {
    if (workflow.announced === 0) return;
    const timer = window.setTimeout(
      () => headingRef.current?.querySelector("h1")?.focus(),
      50,
    );
    return () => window.clearTimeout(timer);
  }, [workflow.announced]);

  return (
    <div ref={headingRef} className={cn(technician && "max-lg:pb-24")}>
      <PageHeader
        title={order.number}
        back={
          technician
            ? { href: "/my-work", label: m.workOrders.backToMine }
            : { href: "/work-orders", label: m.workOrders.back }
        }
        badges={
          <>
            <StatusBadge status={order.status} />
            <PriorityLabel priority={order.priority} withNoun />
          </>
        }
      >
        {technician ? (
          <FieldActions workflow={workflow} className="max-lg:hidden" />
        ) : (
          <OfficeActions workflow={workflow} />
        )}
      </PageHeader>

      <p role="status" className="sr-only">
        {workflow.announcement}
      </p>
      <ActionFailure workflow={workflow} />
      <StateBanner order={order} />

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
        <div className="flex flex-col gap-4 max-lg:order-2 lg:col-span-2">
          <Card
            role="region"
            aria-labelledby="problem-title"
            className="flex flex-col gap-2"
          >
            <CardTitle id="problem-title">
              {m.workOrders.problemTitle}
            </CardTitle>
            <p className="type-body-md [overflow-wrap:anywhere] whitespace-pre-wrap">
              {order.description}
            </p>
          </Card>

          {showResult ? (
            <Card
              role="region"
              aria-labelledby="result-title"
              className="flex flex-col gap-2"
            >
              <div className="flex items-center justify-between gap-2">
                <CardTitle id="result-title">
                  {m.workOrders.resultTitle}
                </CardTitle>
                {canUpdateResult ? (
                  <Button
                    variant="plain"
                    onClick={() => workflow.choose("update_result")}
                  >
                    {m.workflow.action.update_result}
                  </Button>
                ) : null}
              </div>
              <dl className="flex flex-col gap-3">
                <Field label={m.workOrders.outcomeLabel}>
                  {order.outcome
                    ? (m.workOrders.outcome[order.outcome] ?? order.outcome)
                    : "-"}
                </Field>
                <Field label={m.workOrders.summaryLabel}>
                  <span className="whitespace-pre-wrap">
                    {order.result_summary ?? "-"}
                  </span>
                </Field>
              </dl>
            </Card>
          ) : null}

          <OrderCards order={order} field={technician} />

          <HistoryCard orderId={order.id} collapsible={technician} />
        </div>

        <div className="flex flex-col gap-4 max-lg:order-1">
          <Card
            role="region"
            aria-labelledby="customer-title"
            className="flex flex-col gap-3"
          >
            <CardTitle id="customer-title">
              {m.workOrders.customerTitle}
            </CardTitle>
            <dl className="flex flex-col gap-3">
              <Field label={m.customers.fullName}>
                {can("customers.view") ? (
                  <Link
                    href={`/customers/${order.customer.id}`}
                    className="text-text-link hover:underline"
                  >
                    {order.customer.name}
                  </Link>
                ) : (
                  order.customer.name
                )}
              </Field>
              <Field label={m.workOrders.phone}>
                <PhoneLink phone={order.customer.phone} />
              </Field>
              {order.contact ? (
                <Field label={m.workOrders.contact}>
                  <span className="flex flex-col">
                    <span>
                      {order.contact.name}
                      {order.contact.role_title
                        ? ` (${order.contact.role_title})`
                        : ""}
                    </span>
                    {order.contact.phone ? (
                      <PhoneLink phone={order.contact.phone} />
                    ) : null}
                    {order.contact.email ? (
                      <span>{order.contact.email}</span>
                    ) : null}
                  </span>
                </Field>
              ) : null}
              <Field label={m.workOrders.address}>
                <span className="flex flex-col">
                  <span className="font-medium">{order.address.label}</span>
                  <span>{addressLine(order)}</span>
                </span>
              </Field>
              {order.address.access_notes ? (
                <Field label={m.workOrders.accessNotes}>
                  {order.address.access_notes}
                </Field>
              ) : null}
              {order.asset ? (
                <Field label={m.workOrders.equipment}>
                  {[
                    order.asset.asset_type,
                    order.asset.brand,
                    order.asset.model,
                  ]
                    .filter(Boolean)
                    .join(" ")}
                  {order.asset.serial_number
                    ? ` · SN ${order.asset.serial_number}`
                    : ""}
                </Field>
              ) : null}
            </dl>
          </Card>

          <Card
            role="region"
            aria-labelledby="service-title"
            className="flex flex-col gap-3"
          >
            <CardTitle id="service-title">
              {m.workOrders.serviceTitle}
            </CardTitle>
            <dl className="flex flex-col gap-3">
              <Field label={m.workOrders.service}>
                <span className="flex flex-col gap-1">
                  <span>{order.service.name}</span>
                  {order.service.instructions ? (
                    <details>
                      <summary className="cursor-pointer text-text-link">
                        {m.workOrders.instructions}
                      </summary>
                      <p className="mt-1 type-body-sm whitespace-pre-wrap">
                        {order.service.instructions}
                      </p>
                    </details>
                  ) : null}
                </span>
              </Field>
              <Field label={m.workOrders.technician}>
                {order.technician
                  ? order.technician.name
                  : m.workOrders.noTechnician}
              </Field>
              <Field label={m.workOrders.scheduled}>
                {order.scheduled_at ? (
                  <>
                    <DateTime value={order.scheduled_at} style="sentence" />
                    {", "}
                    {m.workOrders.minutes(order.estimated_duration_minutes)}
                  </>
                ) : (
                  <>
                    {m.workOrders.notScheduled}
                    {", "}
                    {m.workOrders.minutes(order.estimated_duration_minutes)}
                  </>
                )}
              </Field>
              <Field label={m.workOrders.due}>
                {order.due_at ? (
                  <>
                    <DateTime value={order.due_at} style="sentence" />
                    {order.is_overdue ? (
                      <span className="ml-2 font-medium text-text-critical">
                        {m.workOrders.overdueBadge}
                      </span>
                    ) : null}
                  </>
                ) : (
                  m.workOrders.noDue
                )}
              </Field>
            </dl>
          </Card>

          <Card
            role="region"
            aria-labelledby="record-title"
            className="flex flex-col gap-3"
          >
            <CardTitle id="record-title">{m.workOrders.recordTitle}</CardTitle>
            <dl className="flex flex-col gap-3">
              <Field label={m.workOrders.created}>
                <DateTime value={order.created_at} style="sentence" /> ·{" "}
                {order.created_by.name}
              </Field>
              <Field label={m.workOrders.origin}>
                {order.source === "portal"
                  ? m.workOrders.originPortal
                  : m.workOrders.originStaff}
              </Field>
            </dl>
          </Card>
        </div>
      </div>

      {technician ? <FieldBar workflow={workflow} /> : null}
      <WorkflowDialogs workflow={workflow} />
    </div>
  );
}

function DetailSkeleton() {
  return (
    <LoadingRegion label={m.workOrders.loading}>
      <div className="flex flex-col gap-4">
        <Skeleton className="h-8 w-64" />
        <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
          <Skeleton className="h-48 w-full lg:col-span-2" />
          <Skeleton className="h-64 w-full" />
        </div>
      </div>
    </LoadingRegion>
  );
}

/** SCR-10 and the field variant (SCR-13, reading part): `/work-orders/[id]`. A 404 is the same screen for an order that does not exist and one that is not yours. */
export function WorkOrderDetailPage({ id }: { id: string }) {
  const { me } = useSession();
  const technician = me.membership.role_key === "technician";
  const query = useQuery({
    queryKey: ["work-orders", "detail", id],
    queryFn: () => getWorkOrder(id),
  });

  if (query.isPending) return <DetailSkeleton />;
  if (query.error) {
    const missing =
      query.error instanceof ApiError && query.error.kind === "not_found";
    return (
      <Alert
        tone="critical"
        title={missing ? m.workOrders.notFoundTitle : m.workOrders.loadFailed}
      >
        {missing ? m.workOrders.notFoundBody : errorMessage(query.error)}
        {missing ? (
          // An order that was taken from the Technician (reassigned) is the same 404 as one that never existed: the way out is his list (SCR-13)
          <div className="mt-2">
            <Button asChild size="sm">
              <Link href={technician ? "/my-work" : "/work-orders"}>
                {technician ? m.workOrders.backToMine : m.workOrders.back}
              </Link>
            </Button>
          </div>
        ) : (
          <div className="mt-2">
            <Button size="sm" onClick={() => void query.refetch()}>
              {m.common.retry}
            </Button>
          </div>
        )}
      </Alert>
    );
  }
  return <OrderDetail order={query.data} />;
}
