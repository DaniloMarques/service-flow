"use client";

import * as React from "react";
import {
  keepPreviousData,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";

import { ForbiddenPage } from "@/features/shell";
import { m } from "@/shared/i18n";
import { formatMoney } from "@/shared/lib/format";
import {
  ConfirmDialog,
  DataTable,
  ListCard,
  PageHeader,
  Pagination,
  SearchField,
  useListState,
  type Column,
  type ListConfig,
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

import {
  archiveCategory,
  archiveService,
  listCategories,
  listServices,
  type Service,
  type ServiceCategory,
  updateCategory,
  updateService,
} from "./api";
import { CategoryDialog } from "./category-dialog";
import { RowMenu } from "./row-menu";
import { ServiceDialog } from "./service-dialog";

const CONFIG: ListConfig = {
  filters: ["search", "category_id", "include_inactive"],
  sorts: ["name", "estimated_duration_minutes", "created_at"],
  defaultSort: "name",
};

type Dialog =
  | { kind: "service"; service: Service | null }
  | { kind: "category"; category: ServiceCategory | null }
  | { kind: "archive-service"; service: Service }
  | { kind: "archive-category"; category: ServiceCategory }
  | null;

/** The panel of the categories, on the side of the list (SCR-17): name, how many services, and the menu of each one. */
function CategoriesPanel({
  categories,
  loading,
  failed,
  canManage,
  onAdd,
  onEdit,
  onToggle,
  onArchive,
  onRetry,
}: {
  categories: readonly ServiceCategory[] | undefined;
  loading: boolean;
  failed: boolean;
  canManage: boolean;
  onAdd: () => void;
  onEdit: (category: ServiceCategory) => void;
  onToggle: (category: ServiceCategory) => void;
  onArchive: (category: ServiceCategory) => void;
  onRetry: () => void;
}) {
  return (
    <Card aria-labelledby="categories-title" role="region">
      <CardTitle id="categories-title">{m.catalog.categories}</CardTitle>
      <div className="mt-3">
        {loading ? (
          <div
            role="status"
            aria-label={m.catalog.categoriesLoading}
            className="flex flex-col gap-3"
          >
            <Skeleton className="h-4 w-40" />
            <Skeleton className="h-4 w-32" />
          </div>
        ) : failed ? (
          <Alert tone="critical" role="alert">
            {m.catalog.categoriesFailed}
            <div className="mt-2">
              <Button size="sm" onClick={onRetry}>
                {m.common.retry}
              </Button>
            </div>
          </Alert>
        ) : categories && categories.length > 0 ? (
          <ul className="divide-y divide-border-default">
            {categories.map((category) => (
              <li
                key={category.id}
                className="flex items-center justify-between gap-2 py-2 first:pt-0"
              >
                <div className="min-w-0">
                  <p className="flex flex-wrap items-center gap-2 type-body-md">
                    <span className="truncate">{category.name}</span>
                    {category.is_active ? null : (
                      <Badge tone="neutral">{m.catalog.inactiveCategory}</Badge>
                    )}
                  </p>
                  <p className="type-body-sm text-text-secondary">
                    {m.catalog.servicesCount(category.services_count)}
                  </p>
                </div>
                {canManage ? (
                  <RowMenu
                    label={m.catalog.moreActionsOf(category.name)}
                    actions={[
                      {
                        key: "edit",
                        label: m.catalog.edit,
                        onSelect: () => onEdit(category),
                      },
                      {
                        key: "toggle",
                        label: category.is_active
                          ? m.catalog.deactivate
                          : m.catalog.reactivate,
                        onSelect: () => onToggle(category),
                      },
                      {
                        key: "archive",
                        label: m.catalog.archive,
                        destructive: true,
                        onSelect: () => onArchive(category),
                      },
                    ]}
                  />
                ) : null}
              </li>
            ))}
          </ul>
        ) : (
          <p className="type-body-md text-text-secondary">
            {m.catalog.categoriesEmpty}
          </p>
        )}
      </div>
      {canManage ? (
        <Button variant="plain" className="mt-3" onClick={onAdd}>
          {m.catalog.addCategory}
        </Button>
      ) : null}
    </Card>
  );
}

/**
 * SCR-17 (US-SVC-01 to 05): the services of the catalog, with the categories on the side. Everybody who has `services.view` reads;
 * `services.manage` (Owner, Administrator) adds, edits, inactivates and archives. The price column and field exist only for
 * `finance.view` (BR-SVC-07); the API omits the price for the others anyway.
 */
function CatalogScreen() {
  const { can } = useSession();
  const toast = useToast();
  const queryClient = useQueryClient();
  const list = useListState(CONFIG);
  const [dialog, setDialog] = React.useState<Dialog>(null);
  const canManage = can("services.manage");
  const canSeePrice = can("finance.view");

  const servicesQuery = useQuery({
    queryKey: ["catalog", "services", list.apiQuery],
    queryFn: () => listServices(list.apiQuery),
    placeholderData: keepPreviousData,
  });
  const categoriesQuery = useQuery({
    queryKey: ["catalog", "categories"],
    queryFn: listCategories,
  });
  const categories = categoriesQuery.data?.items;
  const refresh = () =>
    queryClient.invalidateQueries({ queryKey: ["catalog"] });

  async function toggleService(service: Service) {
    try {
      await updateService(service.id, { is_active: !service.is_active });
      toast.show(
        service.is_active ? m.catalog.deactivated : m.catalog.reactivated,
      );
    } catch (error) {
      toast.show(
        error instanceof Error &&
          "code" in error &&
          error.code === "service_category_archived"
          ? m.catalog.categoryArchivedConflict
          : m.failure.unexpected,
      );
    }
    await refresh();
  }

  async function toggleCategory(category: ServiceCategory) {
    try {
      await updateCategory(category.id, { is_active: !category.is_active });
      toast.show(
        category.is_active
          ? m.catalog.categoryDeactivated
          : m.catalog.categoryReactivated,
      );
    } catch {
      toast.show(m.failure.unexpected);
    }
    await refresh();
  }

  const rowActions = (service: Service): MenuAction[] =>
    canManage
      ? [
          {
            key: "edit",
            label: m.catalog.edit,
            onSelect: () => setDialog({ kind: "service", service }),
          },
          {
            key: "toggle",
            label: service.is_active
              ? m.catalog.deactivate
              : m.catalog.reactivate,
            onSelect: () => void toggleService(service),
          },
          {
            key: "archive",
            label: m.catalog.archive,
            destructive: true,
            onSelect: () => setDialog({ kind: "archive-service", service }),
          },
        ]
      : [];

  const columns: Column<Service>[] = [
    {
      key: "name",
      header: m.catalog.colService,
      sortField: "name",
      cell: (service) => (
        <span className="flex flex-wrap items-center gap-2">
          <span className="font-medium">{service.name}</span>
          {service.is_active ? null : (
            <Badge tone="neutral">{m.catalog.inactiveBadge}</Badge>
          )}
        </span>
      ),
    },
    {
      key: "category",
      header: m.catalog.colCategory,
      cell: (service) => service.category.name,
    },
    {
      key: "duration",
      header: m.catalog.colDuration,
      sortField: "estimated_duration_minutes",
      cell: (service) => m.catalog.minutes(service.estimated_duration_minutes),
    },
    ...(canSeePrice
      ? [
          {
            key: "price",
            header: m.catalog.colPrice,
            className: "text-right",
            cell: (service: Service) =>
              service.reference_price
                ? formatMoney(service.reference_price)
                : "-",
          },
        ]
      : []),
    ...(canManage
      ? [
          {
            key: "actions",
            header: m.catalog.colActions,
            className: "w-12 text-right",
            cell: (service: Service) => (
              <RowMenu
                label={m.catalog.moreActionsOf(service.name)}
                actions={rowActions(service)}
              />
            ),
          },
        ]
      : []),
  ];

  const usableCategories = (categories ?? []).filter(
    (category) => category.archived_at === null,
  );
  const total = servicesQuery.data?.meta.total ?? null;
  const newService = canManage ? (
    <Button
      variant="primary"
      onClick={() =>
        categories && categories.length === 0
          ? setDialog({ kind: "category", category: null })
          : setDialog({ kind: "service", service: null })
      }
    >
      {m.catalog.newService}
    </Button>
  ) : null;

  return (
    <>
      <PageHeader title={m.catalog.title}>{newService}</PageHeader>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <ListCard className="max-lg:order-2">
          <div className="flex flex-wrap items-center gap-2 p-3">
            <SearchField
              label={m.catalog.searchLabel}
              placeholder={m.catalog.search}
              value={list.state.filters.search ?? ""}
              onSearch={(value) => list.update({ filters: { search: value } })}
            />
            <div className="w-48 max-md:w-full">
              <Select
                aria-label={m.catalog.filterCategory}
                value={list.state.filters.category_id ?? ""}
                className="h-(--size-control-sm) max-md:h-(--size-control-lg)"
                onChange={(event) =>
                  list.update({ filters: { category_id: event.target.value } })
                }
              >
                <option value="">{m.catalog.categoryAll}</option>
                {usableCategories.map((category) => (
                  <option key={category.id} value={category.id}>
                    {category.name}
                  </option>
                ))}
              </Select>
            </div>
            <label className="flex items-center gap-2 type-body-md max-md:min-h-11">
              <input
                type="checkbox"
                className="size-4"
                checked={list.state.filters.include_inactive === "true"}
                onChange={(event) =>
                  list.update({
                    filters: {
                      include_inactive: event.target.checked ? "true" : null,
                    },
                  })
                }
              />
              {m.catalog.showInactive}
            </label>
          </div>
          {total !== null ? (
            <p
              className="border-t border-border-default px-3 py-2 type-body-sm text-text-secondary"
              aria-live="polite"
            >
              {m.catalog.total(total)}
            </p>
          ) : null}
          <DataTable
            caption={m.catalog.title}
            noun={m.catalog.noun}
            nounPlural={m.catalog.nounPlural}
            columns={columns}
            rows={servicesQuery.data?.items}
            rowKey={(service) => service.id}
            loading={servicesQuery.isPending}
            refreshing={servicesQuery.isFetching && !servicesQuery.isPending}
            error={servicesQuery.error}
            onRetry={() => void servicesQuery.refetch()}
            sort={list.state.sort}
            onSortChange={(sort) => list.update({ sort })}
            filtersActive={list.hasFilters}
            onClearFilters={list.clearFilters}
            empty={{
              title: m.catalog.emptyTitle,
              body: canManage
                ? m.catalog.emptyBodyManage
                : m.catalog.emptyBodyView,
              action: newService ?? undefined,
            }}
            mobileItem={(service) => (
              <div className="flex flex-col gap-1">
                <div className="flex items-start justify-between gap-2">
                  <span className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{service.name}</span>
                    {service.is_active ? null : (
                      <Badge tone="neutral">{m.catalog.inactiveBadge}</Badge>
                    )}
                  </span>
                  {canManage ? (
                    <RowMenu
                      label={m.catalog.moreActionsOf(service.name)}
                      actions={rowActions(service)}
                    />
                  ) : null}
                </div>
                <p className="type-body-sm text-text-secondary">
                  {[
                    service.category.name,
                    m.catalog.minutes(service.estimated_duration_minutes),
                    canSeePrice && service.reference_price
                      ? formatMoney(service.reference_price)
                      : null,
                  ]
                    .filter(Boolean)
                    .join(" · ")}
                </p>
              </div>
            )}
          />
          {servicesQuery.data ? (
            <Pagination
              meta={servicesQuery.data.meta}
              onPageChange={(page) => list.update({ page })}
              onPerPageChange={(perPage) => list.update({ perPage })}
            />
          ) : null}
        </ListCard>

        <div className="max-lg:order-1">
          <CategoriesPanel
            categories={categories}
            loading={categoriesQuery.isPending}
            failed={categoriesQuery.isError}
            canManage={canManage}
            onAdd={() => setDialog({ kind: "category", category: null })}
            onEdit={(category) => setDialog({ kind: "category", category })}
            onToggle={(category) => void toggleCategory(category)}
            onArchive={(category) =>
              setDialog({ kind: "archive-category", category })
            }
            onRetry={() => void categoriesQuery.refetch()}
          />
        </div>
      </div>

      <ServiceDialog
        open={dialog?.kind === "service"}
        onOpenChange={(open) => !open && setDialog(null)}
        service={dialog?.kind === "service" ? dialog.service : null}
        categories={usableCategories}
        defaultCategoryId={list.state.filters.category_id ?? ""}
        canSeePrice={canSeePrice}
      />
      <CategoryDialog
        open={dialog?.kind === "category"}
        onOpenChange={(open) => !open && setDialog(null)}
        category={dialog?.kind === "category" ? dialog.category : null}
      />
      <ConfirmDialog
        open={dialog?.kind === "archive-service"}
        onOpenChange={(open) => !open && setDialog(null)}
        title={
          dialog?.kind === "archive-service"
            ? m.catalog.archiveServiceTitle(dialog.service.name)
            : ""
        }
        description={m.catalog.archiveServiceBody}
        confirmLabel={m.catalog.archiveServiceConfirm}
        destructive
        onConfirm={async () => {
          if (dialog?.kind !== "archive-service") return;
          await archiveService(dialog.service.id);
          toast.show(m.catalog.serviceArchived);
          await refresh();
        }}
        onReload={() => void refresh()}
      />
      <ConfirmDialog
        open={dialog?.kind === "archive-category"}
        onOpenChange={(open) => !open && setDialog(null)}
        title={
          dialog?.kind === "archive-category"
            ? m.catalog.archiveCategoryTitle(dialog.category.name)
            : ""
        }
        description={m.catalog.archiveCategoryBody}
        confirmLabel={m.catalog.archiveCategoryConfirm}
        destructive
        onConfirm={async () => {
          if (dialog?.kind !== "archive-category") return;
          await archiveCategory(dialog.category.id);
          toast.show(m.catalog.categoryArchived);
          await refresh();
        }}
        onReload={() => void refresh()}
      />
    </>
  );
}

/** Every role of the company reads the catalog (`services.view`); the Customer role has no access (SCR-24). */
export function CatalogPage() {
  const { can } = useSession();
  return can("services.view") ? <CatalogScreen /> : <ForbiddenPage />;
}
