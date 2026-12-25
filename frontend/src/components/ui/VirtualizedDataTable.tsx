import { useEffect, useMemo, useRef, useState, type ReactNode } from "react";
import { ArrowDown, ArrowUp, ArrowUpDown, Search } from "lucide-react";
import {
  flexRender,
  getCoreRowModel,
  getFilteredRowModel,
  getSortedRowModel,
  useReactTable,
  type ColumnDef,
  type SortingState,
} from "@tanstack/react-table";
import { useVirtualizer } from "@tanstack/react-virtual";
import { useInRouterContext, useSearchParams } from "react-router-dom";

export interface VirtualColumnDescriptor<TRow extends Record<string, any> = Record<string, any>> {
  key: string;
  label: string;
  sortable?: boolean;
  sortValue?: (row: TRow) => string | number | null | undefined;
  render?: (row: TRow) => ReactNode;
  width?: string;
}

export interface VirtualizedDataTableProps<TRow extends Record<string, any> = Record<string, any>> {
  caption: string;
  columns: VirtualColumnDescriptor<TRow>[];
  rows: TRow[];
  rowKey?: string | ((row: TRow, index: number) => string);
  rowClassName?: (row: TRow) => string | undefined;
  empty?: ReactNode;
  urlSyncKey?: string;
  searchable?: boolean;
  searchPlaceholder?: string;
  estimateRowHeight?: number;
  maxHeight?: number;
}

function parseUrlSorting(raw: string | null): SortingState {
  if (!raw || !raw.includes(":")) return [];
  const [id, dir] = raw.split(":");
  if (!id) return [];
  return [{ id, desc: dir === "desc" }];
}

function serializeSorting(sorting: SortingState): string {
  if (!sorting.length) return "";
  return `${sorting[0].id}:${sorting[0].desc ? "desc" : "asc"}`;
}

export function VirtualizedDataTable<TRow extends Record<string, any> = Record<string, any>>({
  caption,
  columns,
  rows,
  rowKey = "id",
  rowClassName,
  empty,
  urlSyncKey,
  searchable = false,
  searchPlaceholder = "Filter rows...",
  estimateRowHeight = 52,
  maxHeight = 520,
}: VirtualizedDataTableProps<TRow>) {
  const inRouter = useInRouterContext();
  if (inRouter && urlSyncKey) {
    return (
      <RouterSyncedVirtualTable
        caption={caption}
        columns={columns}
        empty={empty}
        estimateRowHeight={estimateRowHeight}
        maxHeight={maxHeight}
        rowClassName={rowClassName}
        rowKey={rowKey}
        rows={rows}
        searchPlaceholder={searchPlaceholder}
        searchable={searchable}
        urlSyncKey={urlSyncKey}
      />
    );
  }

  return (
    <CoreVirtualTable
      caption={caption}
      columns={columns}
      empty={empty}
      estimateRowHeight={estimateRowHeight}
      maxHeight={maxHeight}
      rowClassName={rowClassName}
      rowKey={rowKey}
      rows={rows}
      searchPlaceholder={searchPlaceholder}
      searchable={searchable}
    />
  );
}

function RouterSyncedVirtualTable<TRow extends Record<string, any>>(
  props: VirtualizedDataTableProps<TRow> & { urlSyncKey: string },
) {
  const [searchParams, setSearchParams] = useSearchParams();
  const sortParam = `${props.urlSyncKey}Sort`;
  const filterParam = `${props.urlSyncKey}Filter`;

  const sorting = useMemo(() => parseUrlSorting(searchParams.get(sortParam)), [searchParams, sortParam]);
  const urlFilter = searchParams.get(filterParam) ?? "";
  // Keep filter input fully local while debouncing URL persistence so rapid typing never drops characters.
  const [globalFilter, setGlobalFilter] = useState(urlFilter);
  const lastSyncedRef = useRef(urlFilter);

  useEffect(() => {
    if (globalFilter === lastSyncedRef.current) return undefined;
    const timer = window.setTimeout(() => {
      lastSyncedRef.current = globalFilter;
      setSearchParams(
        (prev) => {
          const updated = new URLSearchParams(prev);
          if (globalFilter.trim()) updated.set(filterParam, globalFilter);
          else updated.delete(filterParam);
          return updated;
        },
        { replace: true },
      );
    }, 180);
    return () => window.clearTimeout(timer);
  }, [filterParam, globalFilter, setSearchParams]);

  function updateSorting(next: SortingState) {
    setSearchParams(
      (prev) => {
        const updated = new URLSearchParams(prev);
        const serialized = serializeSorting(next);
        if (serialized) updated.set(sortParam, serialized);
        else updated.delete(sortParam);
        return updated;
      },
      { replace: true },
    );
  }

  function updateGlobalFilter(next: string) {
    setGlobalFilter(next);
  }

  return (
    <CoreVirtualTable
      {...props}
      controlledGlobalFilter={globalFilter}
      controlledSorting={sorting}
      onGlobalFilterChange={updateGlobalFilter}
      onSortingChange={updateSorting}
    />
  );
}

interface CoreVirtualTableProps<TRow extends Record<string, any>> extends VirtualizedDataTableProps<TRow> {
  controlledSorting?: SortingState;
  onSortingChange?: (next: SortingState) => void;
  controlledGlobalFilter?: string;
  onGlobalFilterChange?: (next: string) => void;
}

function CoreVirtualTable<TRow extends Record<string, any>>({
  caption,
  columns,
  rows,
  rowKey = "id",
  rowClassName,
  empty,
  searchable = false,
  searchPlaceholder = "Filter rows...",
  estimateRowHeight = 52,
  maxHeight = 520,
  controlledSorting,
  onSortingChange,
  controlledGlobalFilter,
  onGlobalFilterChange,
}: CoreVirtualTableProps<TRow>) {
  "use no memo";
  const [localSorting, setLocalSorting] = useState<SortingState>([]);
  const [localFilter, setLocalFilter] = useState("");
  const scrollContainerRef = useRef<HTMLDivElement | null>(null);

  const sorting = controlledSorting ?? localSorting;
  const globalFilter = controlledGlobalFilter ?? localFilter;

  const columnDefs = useMemo<ColumnDef<TRow>[]>(
    () =>
      columns.map((col) => {
        const canSort = col.sortable ?? col.key !== "actions";
        return {
          id: col.key,
          header: col.label,
          enableSorting: canSort,
          accessorFn: (row) => {
            if (col.sortValue) return col.sortValue(row) ?? "";
            const val = row[col.key];
            if (val != null && typeof val === "object") {
              return JSON.stringify(val);
            }
            return val ?? "";
          },
          cell: (info) => {
            const row = info.row.original;
            return col.render ? col.render(row) : (row[col.key] ?? "—");
          },
          meta: { label: col.label, width: col.width },
        };
      }),
    [columns],
  );

  // TanStack Table returns unstable function identities. "use no memo" opts this component out of React Compiler memoization.
  // eslint-disable-next-line react-hooks/incompatible-library -- useReactTable is incompatible with automatic memoization
  const table = useReactTable({
    data: rows,
    columns: columnDefs,
    state: {
      sorting,
      globalFilter,
    },
    onSortingChange: (updater) => {
      const next = typeof updater === "function" ? updater(sorting) : updater;
      if (onSortingChange) onSortingChange(next);
      else setLocalSorting(next);
    },
    onGlobalFilterChange: (updater) => {
      const next = typeof updater === "function" ? updater(globalFilter) : updater;
      const val = String(next ?? "");
      if (onGlobalFilterChange) onGlobalFilterChange(val);
      else setLocalFilter(val);
    },
    getCoreRowModel: getCoreRowModel(),
    getSortedRowModel: getSortedRowModel(),
    getFilteredRowModel: getFilteredRowModel(),
  });

  const tableRows = table.getRowModel().rows;

  const virtualizer = useVirtualizer({
    count: tableRows.length,
    getScrollElement: () => scrollContainerRef.current,
    estimateSize: () => estimateRowHeight,
    overscan: 12,
    initialRect: { width: 960, height: maxHeight },
  });

  const virtualItems = virtualizer.getVirtualItems();
  const paddingTop = virtualItems.length > 0 ? virtualItems[0].start : 0;
  const paddingBottom =
    virtualItems.length > 0
      ? Math.max(0, virtualizer.getTotalSize() - virtualItems[virtualItems.length - 1].end)
      : 0;

  if (!rows.length && !globalFilter) {
    return <>{empty ?? null}</>;
  }

  const viewportHeight = Math.min(maxHeight, Math.max(180, tableRows.length * estimateRowHeight + 48));

  return (
    <div className="ui-vtable">
      {searchable ? (
        <div className="ui-vtable__controls">
          <label className="ui-vtable__search">
            <Search size={14} aria-hidden="true" />
            <input
              aria-label={`Filter ${caption}`}
              onChange={(event) => table.setGlobalFilter(event.target.value)}
              placeholder={searchPlaceholder}
              type="search"
              value={globalFilter}
            />
          </label>
          <span className="ui-vtable__count">
            {tableRows.length.toLocaleString()} row{tableRows.length === 1 ? "" : "s"}
          </span>
        </div>
      ) : null}

      {tableRows.length === 0 ? (
        empty ?? (
          <div className="ui-empty">
            <span>
              <strong>No matching rows</strong>
              Adjust your search or sort filter.
            </span>
          </div>
        )
      ) : (
        <div
          className="ui-vtable__scroller"
          ref={scrollContainerRef}
          style={{ maxHeight: `${viewportHeight}px` }}
        >
          <table className="ui-table ui-table--virtual">
            <caption className="sr-only">{caption}</caption>
            <thead>
              {table.getHeaderGroups().map((headerGroup) => (
                <tr key={headerGroup.id}>
                  {headerGroup.headers.map((header) => {
                    const sorted = header.column.getIsSorted();
                    const canSort = header.column.getCanSort();
                    return (
                      <th
                        key={header.id}
                        style={
                          (header.column.columnDef.meta as { width?: string } | undefined)?.width
                            ? { width: (header.column.columnDef.meta as { width?: string }).width }
                            : undefined
                        }
                      >
                        {canSort ? (
                          <button
                            className={`ui-sort-btn${sorted ? " is-sorted" : ""}`}
                            onClick={header.column.getToggleSortingHandler()}
                            type="button"
                          >
                            <span>{flexRender(header.column.columnDef.header, header.getContext())}</span>
                            {sorted === "asc" ? (
                              <ArrowUp size={12} aria-hidden="true" />
                            ) : sorted === "desc" ? (
                              <ArrowDown size={12} aria-hidden="true" />
                            ) : (
                              <ArrowUpDown size={12} aria-hidden="true" />
                            )}
                          </button>
                        ) : (
                          flexRender(header.column.columnDef.header, header.getContext())
                        )}
                      </th>
                    );
                  })}
                </tr>
              ))}
            </thead>
            <tbody>
              {paddingTop > 0 ? (
                <tr aria-hidden="true" className="ui-vtable__spacer">
                  <td colSpan={columns.length} style={{ height: `${paddingTop}px`, padding: 0, border: 0 }} />
                </tr>
              ) : null}

              {virtualItems.map((virtualRow) => {
                const row = tableRows[virtualRow.index];
                const original = row.original;
                const key =
                  typeof rowKey === "function"
                    ? rowKey(original, virtualRow.index)
                    : String(original[rowKey] ?? virtualRow.index);

                return (
                  <tr
                    className={rowClassName ? rowClassName(original) : undefined}
                    data-index={virtualRow.index}
                    key={key}
                    ref={(node) => {
                      if (node) virtualizer.measureElement(node);
                    }}
                  >
                    {row.getVisibleCells().map((cell) => {
                      const label = String((cell.column.columnDef.meta as { label?: string } | undefined)?.label ?? "");
                      return (
                        <td data-label={label} key={cell.id}>
                          {flexRender(cell.column.columnDef.cell, cell.getContext())}
                        </td>
                      );
                    })}
                  </tr>
                );
              })}

              {paddingBottom > 0 ? (
                <tr aria-hidden="true" className="ui-vtable__spacer">
                  <td colSpan={columns.length} style={{ height: `${paddingBottom}px`, padding: 0, border: 0 }} />
                </tr>
              ) : null}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
