"use client";

import * as React from "react";
import Link from "next/link";
import { keepPreviousData, useQuery } from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import { formatPhone } from "@/shared/lib/format";
import {
  DataTable,
  ListCard,
  PageHeader,
  Pagination,
  SearchField,
  useListState,
  type Column,
  type ListConfig,
} from "@/shared/patterns";
import { useSession } from "@/shared/session";
import { Alert } from "@/shared/ui/alert";
import { Badge } from "@/shared/ui/badge";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";

import { listEligibleUsers, listTechnicians, type Technician } from "./api";
import { TechnicianDialog } from "./technician-dialog";

const CONFIG: ListConfig = {
  filters: ["search", "status", "include_archived"],
  sorts: ["name", "created_at"],
  defaultSort: "name",
};

function StatusBadge({ technician }: { technician: Technician }) {
  if (technician.archived_at)
    return <Badge tone="neutral">{m.workforce.archivedBadge}</Badge>;
  return technician.is_active ? (
    <Badge tone="success">{m.workforce.active}</Badge>
  ) : (
    <Badge tone="neutral">{m.workforce.inactive}</Badge>
  );
}

/** "Maria Souza" or "Maria Souza e João Lima" or "Maria Souza, João Lima e Ana Reis". */
function joinNames(names: readonly string[]): string {
  if (names.length <= 1) return names.join("");
  return `${names.slice(0, -1).join(", ")} e ${names[names.length - 1]}`;
}

/**
 * SCR-18 (US-TEC-01, US-TEC-04): the technician profiles of the company, with the banner of the users that have the role and no
 * profile yet (UX-08), the new profile and the status filter. The Technician (scope `own`) gets his own profile only, so the list has
 * one row. The banner and the selector need `users.view`, which only Owner and Administrator have, as `technicians.manage` does.
 */
function TechniciansScreen() {
  const { can } = useSession();
  const list = useListState(CONFIG);
  const [dialog, setDialog] = React.useState(false);
  const canManage = can("technicians.manage");
  const canListUsers = canManage && can("users.view");

  const query = useQuery({
    queryKey: ["technicians", list.apiQuery],
    queryFn: () => listTechnicians(list.apiQuery),
    placeholderData: keepPreviousData,
  });
  const eligibleQuery = useQuery({
    queryKey: ["technicians", "eligible-users"],
    queryFn: listEligibleUsers,
    enabled: canListUsers,
  });
  const eligible = (eligibleQuery.data?.items ?? []).map((user) => ({
    id: user.id,
    name: user.name,
  }));

  const columns: Column<Technician>[] = [
    {
      key: "name",
      header: m.workforce.colName,
      sortField: "name",
      cell: (technician) => (
        <Link
          href={`/technicians/${technician.id}`}
          className="font-medium text-text-link hover:underline"
        >
          {technician.name}
        </Link>
      ),
    },
    {
      key: "phone",
      header: m.workforce.colPhone,
      cell: (technician) => formatPhone(technician.phone),
    },
    {
      key: "specialties",
      header: m.workforce.colSpecialties,
      cell: (technician) => technician.specialties.join(", ") || "-",
    },
    {
      key: "status",
      header: m.workforce.colStatus,
      cell: (technician) => <StatusBadge technician={technician} />,
    },
    {
      key: "orders",
      header: m.workforce.colOrders,
      className: "text-right",
      cell: (technician) => technician.active_orders_count,
    },
  ];

  const newTechnician = canManage ? (
    <Button variant="primary" onClick={() => setDialog(true)}>
      {m.workforce.newTechnician}
    </Button>
  ) : null;
  const total = query.data?.meta.total ?? null;

  return (
    <>
      <PageHeader title={m.workforce.title}>{newTechnician}</PageHeader>

      {canListUsers && eligible.length > 0 ? (
        <Alert
          tone="info"
          className="mb-4"
          title={m.workforce.pendingTitle(eligible.length)}
        >
          {eligible.length === 1
            ? m.workforce.pendingBody(
                joinNames(eligible.map((user) => user.name)),
              )
            : m.workforce.pendingBodyMany(
                joinNames(eligible.map((user) => user.name)),
              )}
          <div className="mt-2">
            <Button variant="plain" onClick={() => setDialog(true)}>
              {m.workforce.createProfile}
            </Button>
          </div>
        </Alert>
      ) : null}

      <ListCard>
        <div className="flex flex-wrap items-center gap-2 p-3">
          <SearchField
            label={m.workforce.searchLabel}
            placeholder={m.workforce.search}
            value={list.state.filters.search ?? ""}
            onSearch={(value) => list.update({ filters: { search: value } })}
          />
          <div className="w-48 max-md:w-full">
            <Select
              aria-label={m.workforce.statusFilter}
              value={list.state.filters.status ?? "active"}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) =>
                list.update({
                  filters: {
                    status:
                      event.target.value === "active"
                        ? null
                        : event.target.value,
                  },
                })
              }
            >
              <option value="active">{m.workforce.statusActive}</option>
              <option value="inactive">{m.workforce.statusInactive}</option>
              <option value="all">{m.workforce.statusAll}</option>
            </Select>
          </div>
          <label className="flex items-center gap-2 type-body-md max-md:min-h-11">
            <input
              type="checkbox"
              className="size-4"
              checked={list.state.filters.include_archived === "true"}
              onChange={(event) =>
                list.update({
                  filters: {
                    include_archived: event.target.checked ? "true" : null,
                  },
                })
              }
            />
            {m.workforce.showArchived}
          </label>
        </div>
        {total !== null ? (
          <p
            className="border-t border-border-default px-3 py-2 type-body-sm text-text-secondary"
            aria-live="polite"
          >
            {m.workforce.total(total)}
          </p>
        ) : null}
        <DataTable
          caption={m.workforce.title}
          noun={m.workforce.noun}
          nounPlural={m.workforce.nounPlural}
          columns={columns}
          rows={query.data?.items}
          rowKey={(technician) => technician.id}
          loading={query.isPending}
          refreshing={query.isFetching && !query.isPending}
          error={query.error}
          onRetry={() => void query.refetch()}
          sort={list.state.sort}
          onSortChange={(sort) => list.update({ sort })}
          filtersActive={list.hasFilters}
          onClearFilters={list.clearFilters}
          empty={{
            title: m.workforce.emptyTitle,
            body: canManage
              ? m.workforce.emptyBodyManage
              : m.workforce.emptyBodyView,
            action: canManage ? (
              <Button asChild variant="secondary">
                <Link href="/settings/users">{m.workforce.goToUsers}</Link>
              </Button>
            ) : undefined,
          }}
          mobileItem={(technician) => (
            <div className="flex flex-col gap-1">
              <div className="flex items-start justify-between gap-2">
                <Link
                  href={`/technicians/${technician.id}`}
                  className="font-medium text-text-link hover:underline"
                >
                  {technician.name}
                </Link>
                <StatusBadge technician={technician} />
              </div>
              <p className="type-body-sm text-text-secondary">
                {[
                  technician.phone ? formatPhone(technician.phone) : null,
                  technician.specialties.join(", ") || null,
                ]
                  .filter(Boolean)
                  .join(" · ") || "-"}
              </p>
            </div>
          )}
        />
        {query.data ? (
          <Pagination
            meta={query.data.meta}
            onPageChange={(page) => list.update({ page })}
            onPerPageChange={(perPage) => list.update({ perPage })}
          />
        ) : null}
      </ListCard>

      <TechnicianDialog
        open={dialog}
        onOpenChange={setDialog}
        technician={null}
        eligible={eligible}
      />
    </>
  );
}

/** Every role of the company that has `technicians.view` opens it (the Technician sees his own profile only); others get SCR-24. */
export function TechniciansPage() {
  const { can } = useSession();
  return can("technicians.view") ? <TechniciansScreen /> : <ForbiddenPage />;
}
