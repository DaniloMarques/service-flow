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
import { Badge } from "@/shared/ui/badge";
import { Button } from "@/shared/ui/button";
import { Select } from "@/shared/ui/select";

import { listCustomers, searchByDocument, type CustomerSummary } from "./api";
import { documentKind, carriesLongNumber } from "./document";

const CONFIG: ListConfig = {
  filters: ["search", "type", "include_archived"],
  sorts: ["name", "created_at"],
  defaultSort: "name",
};

/** Phone and e-mail of a row, in one line: "(11) 90000-0119 · bruno@exemplo.com". */
function contactOf(customer: CustomerSummary): string {
  return [customer.phone ? formatPhone(customer.phone) : null, customer.email]
    .filter(Boolean)
    .join(" · ");
}

function NameCell({ customer }: { customer: CustomerSummary }) {
  return (
    <span className="flex flex-wrap items-center gap-2">
      <Link
        href={`/customers/${customer.id}`}
        className="font-medium text-text-link hover:underline"
      >
        {customer.name}
      </Link>
      {customer.archived_at ? (
        <Badge tone="neutral">{m.customers.archivedBadge}</Badge>
      ) : null}
    </span>
  );
}

const typeBadge = (type: CustomerSummary["type"]) =>
  type === "company"
    ? m.customers.typeBadgeCompany
    : m.customers.typeBadgeIndividual;

/**
 * SCR-14 (US-CUS-08): the customers of the company with search, type, archived and page in the URL. A term that is a valid CPF or
 * CNPJ is not sent to the list: it goes to the exact search by document, in the body of a POST, and it is kept out of the
 * address of the page (BR-CUS-04). The route is for `customers.view` (Owner, Administrator, Dispatcher).
 */
function CustomersScreen() {
  const { can } = useSession();
  const list = useListState(CONFIG);
  // The document being searched: in memory only, never in the URL
  const [document, setDocument] = React.useState<string | null>(null);

  // A search with seven digits or more (a phone, a document that is not complete yet, "cpf 123..."): sent to the list, but kept in
  // memory, never in the address of the page, the history of the browser or the log of the server
  const [numericTerm, setNumericTerm] = React.useState<string | null>(null);
  const apiQuery = React.useMemo(
    () =>
      numericTerm === null
        ? list.apiQuery
        : { ...list.apiQuery, search: numericTerm },
    [list.apiQuery, numericTerm],
  );

  const listQuery = useQuery({
    queryKey: ["customers", apiQuery],
    queryFn: () => listCustomers(apiQuery),
    placeholderData: keepPreviousData,
    enabled: document === null,
  });
  const documentQuery = useQuery({
    queryKey: ["customers", "document", document],
    queryFn: () => searchByDocument(document as string),
    enabled: document !== null,
  });

  const byDocument = document !== null;
  const rows = byDocument ? documentQuery.data : listQuery.data?.items;
  const active = byDocument ? documentQuery : listQuery;
  const filtersActive = byDocument || numericTerm !== null || list.hasFilters;

  const clearSearch = () => {
    setDocument(null);
    setNumericTerm(null);
    list.clearFilters();
  };

  const onSearch = (value: string) => {
    if (documentKind(value) !== null) {
      setDocument(value);
      setNumericTerm(null);
      list.update({ filters: { search: null } });
      return;
    }
    setDocument(null);
    if (carriesLongNumber(value)) {
      setNumericTerm(value);
      list.update({ filters: { search: null } });
      return;
    }
    setNumericTerm(null);
    list.update({ filters: { search: value } });
  };

  const columns: Column<CustomerSummary>[] = [
    {
      key: "name",
      header: m.customers.colName,
      sortField: "name",
      cell: (customer) => <NameCell customer={customer} />,
    },
    {
      key: "type",
      header: m.customers.colType,
      cell: (customer) => typeBadge(customer.type),
    },
    {
      key: "contact",
      header: m.customers.colContact,
      cell: contactOf,
    },
    {
      key: "city",
      header: m.customers.colCity,
      cell: (customer) => customer.primary_city ?? "-",
    },
    {
      key: "orders",
      header: m.customers.colActiveOrders,
      className: "text-right",
      cell: (customer) => customer.active_orders_count,
    },
  ];

  const total = byDocument
    ? (rows?.length ?? 0)
    : (listQuery.data?.meta.total ?? null);

  return (
    <>
      <PageHeader title={m.customers.title}>
        {can("customers.create") ? (
          <Button asChild variant="primary">
            <Link href="/customers/new">{m.customers.newCustomer}</Link>
          </Button>
        ) : null}
      </PageHeader>

      <ListCard>
        <div className="flex flex-wrap items-center gap-2 p-3">
          <SearchField
            label={m.customers.searchLabel}
            placeholder={m.customers.search}
            value={
              byDocument ? "" : (numericTerm ?? list.state.filters.search ?? "")
            }
            onSearch={onSearch}
          />
          <div className="w-44 max-md:w-full">
            <Select
              aria-label={m.customers.filterType}
              value={list.state.filters.type ?? ""}
              className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
              onChange={(event) =>
                list.update({ filters: { type: event.target.value } })
              }
            >
              <option value="">{m.customers.typeAll}</option>
              <option value="individual">{m.customers.typeIndividual}</option>
              <option value="company">{m.customers.typeCompany}</option>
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
            {m.customers.showArchived}
          </label>
        </div>
        {byDocument ? (
          <div className="flex items-center gap-2 border-t border-border-default px-3 py-2 type-body-sm">
            <Badge tone="info">{m.customers.documentSearch}</Badge>
            <span className="text-text-secondary">
              {m.customers.documentSearchHint}
            </span>
            <Button variant="plain" size="sm" onClick={clearSearch}>
              {m.customers.clearDocument}
            </Button>
          </div>
        ) : null}
        {total !== null ? (
          <p
            className="border-t border-border-default px-3 py-2 type-body-sm text-text-secondary"
            aria-live="polite"
          >
            {m.customers.total(total)}
          </p>
        ) : null}
        <DataTable
          caption={m.customers.title}
          noun={m.customers.noun}
          nounPlural={m.customers.nounPlural}
          columns={columns}
          rows={rows}
          rowKey={(customer) => customer.id}
          loading={active.isPending}
          refreshing={active.isFetching && !active.isPending}
          error={active.error}
          onRetry={() => void active.refetch()}
          sort={list.state.sort}
          onSortChange={(sort) => list.update({ sort })}
          filtersActive={filtersActive}
          onClearFilters={clearSearch}
          empty={{
            title: m.customers.emptyTitle,
            body: m.customers.emptyBody,
            action: can("customers.create") ? (
              <Button asChild variant="primary">
                <Link href="/customers/new">{m.customers.newCustomer}</Link>
              </Button>
            ) : undefined,
          }}
          mobileItem={(customer) => (
            <div className="flex flex-col gap-1">
              <div className="flex items-start justify-between gap-2">
                <NameCell customer={customer} />
                <Badge tone="neutral">{typeBadge(customer.type)}</Badge>
              </div>
              <p className="type-body-sm text-text-secondary">
                {contactOf(customer) || "-"}
              </p>
            </div>
          )}
        />
        {!byDocument && listQuery.data ? (
          <Pagination
            meta={listQuery.data.meta}
            onPageChange={(page) => list.update({ page })}
            onPerPageChange={(perPage) => list.update({ perPage })}
          />
        ) : null}
      </ListCard>
    </>
  );
}

/** The Technician and the Customer hold no `customers.view`: they see SCR-24. The API refuses them anyway (BR-PER-06). */
export function CustomersPage() {
  const { can } = useSession();
  return can("customers.view") ? <CustomersScreen /> : <ForbiddenPage />;
}
