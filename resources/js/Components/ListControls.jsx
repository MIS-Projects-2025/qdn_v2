import { useEffect, useMemo, useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ArrowUpDown, RotateCcw, Search } from 'lucide-react';

/**
 * Shared sort / filter / search for every list page.
 *
 * Two modes, same look:
 *
 * 1. Client-side (useClientList) -- for queues whose rows are all on the
 *    page already (Containment, RCA, CAPA, QA Verification, PE Queue,
 *    Cross Approval, Issued, Reassign, Maintenance lists, Breakdown list).
 *    Search, filters and sort update as you type; no request is made.
 *
 * 2. Server-side (useServerList) -- for paginated pages (Compliance,
 *    Corrective Action Tracker, Effectiveness Verification, Legacy
 *    Records, TELFORD Calendar). The toolbar is a form: Apply sends
 *    ?q / filters / ?date_from / ?date_to, and clicking a heading sends
 *    ?sort / ?direction, read on the server by App\Support\ListQuery.
 *
 * QDN Records and FVI / OQA already had their own server-side sort,
 * filters and search with the same .qdn-sort-btn / .qdn-records-filters
 * look, so they are left as they are.
 *
 * Styling reuses existing classes from qdn.css (.qdn-records-filters,
 * .qdn-field, .qdn-emp-search-input-wrap, .qdn-sort-btn,
 * .qdn-table-count), so no CSS file has to change.
 */

// -- Sortable heading ---------------------------------------------------------

/**
 * <th> with a sort button. `sort` = { field, direction }. Pass field={null}
 * (or leave it out) for a plain, non-sortable heading.
 */
export function SortableTh({ field, label, sort, onSort, style, className }) {
    if (!field || !onSort) {
        return (
            <th style={style} className={className}>
                {label}
            </th>
        );
    }
    const active = sort?.field === field;
    const Icon = active ? (sort.direction === 'asc' ? ArrowUp : ArrowDown) : ArrowUpDown;

    return (
        <th
            style={style}
            className={className}
            aria-sort={active ? (sort.direction === 'asc' ? 'ascending' : 'descending') : 'none'}
        >
            <button type="button" className="qdn-sort-btn" onClick={() => onSort(field)} title={`Sort by ${label}`}>
                {label}
                <Icon size={13} style={active ? undefined : { opacity: 0.45 }} />
            </button>
        </th>
    );
}

// -- Helpers ------------------------------------------------------------------

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

function isBlank(v) {
    return v === null || v === undefined || v === '';
}

function compareValues(a, b) {
    if (isBlank(a) && isBlank(b)) return 0;
    if (isBlank(a)) return 1; // blanks always last
    if (isBlank(b)) return -1;
    if (typeof a === 'number' && typeof b === 'number') return a - b;
    if (typeof a === 'boolean' || typeof b === 'boolean') return Number(a) - Number(b);
    return collator.compare(String(a), String(b));
}

// Local YYYY-MM-DD of a date-ish value (ISO string, Date, "2026-12-10 08:00").
function localDay(value) {
    if (isBlank(value)) return null;
    const d = value instanceof Date ? value : new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return null;
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

function textOf(value) {
    if (isBlank(value)) return '';
    if (Array.isArray(value)) return value.map(textOf).join(' ');
    if (typeof value === 'object') return Object.values(value).map(textOf).join(' ');
    return String(value);
}

// -- Client-side lists --------------------------------------------------------

/**
 * Search / filter / sort an array that is already on the page.
 *
 * options:
 *   searchKeys  fields (or (row) => value functions) the search box matches.
 *   filters     [{ key, label, value?: (row) => string, options?: [{value,label}] | string[],
 *                  allLabel? }]
 *               A select per filter. Options default to the distinct values in rows.
 *   dateKey     field (or function) for the Date From / Date To filter; leave out for none.
 *   dateLabel   label shown next to the date inputs (default "Date").
 *   defaultSort { field, direction } -- the order the page shows before any click.
 *   sortValue   optional (row, field) => value, for columns whose display value
 *               isn't row[field] (e.g. a nested object).
 *   storageKey  optional: remember search / filters / sort for this browser tab
 *               (sessionStorage), so they are still there after you open a QDN,
 *               submit it and come back to the list.
 */
function readSaved(storageKey) {
    if (!storageKey || typeof window === 'undefined') return {};
    try {
        return JSON.parse(window.sessionStorage.getItem(`qdn-list:${storageKey}`) || '{}') || {};
    } catch {
        return {};
    }
}

export function useClientList(rows, { searchKeys = [], filters = [], dateKey, dateLabel = 'Date', defaultSort, sortValue, storageKey } = {}) {
    const list = Array.isArray(rows) ? rows : [];
    const [saved] = useState(() => readSaved(storageKey));
    const [query, setQuery] = useState(saved.query ?? '');
    const [filterValues, setFilterValues] = useState(saved.filterValues ?? {});
    const [dateFrom, setDateFrom] = useState(saved.dateFrom ?? '');
    const [dateTo, setDateTo] = useState(saved.dateTo ?? '');
    const [sort, setSort] = useState(saved.sort?.field ? saved.sort : defaultSort ?? { field: null, direction: 'asc' });

    useEffect(() => {
        if (!storageKey || typeof window === 'undefined') return;
        try {
            window.sessionStorage.setItem(`qdn-list:${storageKey}`, JSON.stringify({ query, filterValues, dateFrom, dateTo, sort }));
        } catch {
            // Storage full or blocked: the list still works, it just won't remember.
        }
    }, [storageKey, query, filterValues, dateFrom, dateTo, sort]);

    const read = (row, key) => (typeof key === 'function' ? key(row) : row?.[key]);

    // Filter select options: given ones, or every distinct value in the rows.
    const filterDefs = useMemo(
        () =>
            filters.map((f) => {
                const getter = f.value ?? ((row) => row?.[f.key]);
                let options = f.options;
                if (!options) {
                    const seen = new Map();
                    list.forEach((row) => {
                        const raw = getter(row);
                        (Array.isArray(raw) ? raw : [raw]).forEach((v) => {
                            if (!isBlank(v) && !seen.has(String(v))) seen.set(String(v), String(v));
                        });
                    });
                    options = [...seen.values()].sort(collator.compare);
                }
                options = options.map((o) => (typeof o === 'object' ? { value: String(o.value), label: o.label } : { value: String(o), label: String(o) }));
                return { ...f, getter, options };
            }),
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [list, filters.map((f) => f.key).join('|')],
    );

    const visible = useMemo(() => {
        const term = query.trim().toLowerCase();
        const words = term ? term.split(/\s+/) : [];

        let out = list.filter((row) => {
            if (words.length) {
                const haystack = searchKeys.map((k) => textOf(read(row, k))).join(' ').toLowerCase();
                if (!words.every((w) => haystack.includes(w))) return false;
            }
            for (const f of filterDefs) {
                const selected = filterValues[f.key];
                if (isBlank(selected)) continue;
                const raw = f.getter(row);
                const values = (Array.isArray(raw) ? raw : [raw]).map((v) => (isBlank(v) ? '' : String(v)));
                if (!values.includes(selected)) return false;
            }
            if (dateKey && (dateFrom || dateTo)) {
                const day = localDay(read(row, dateKey));
                if (!day) return false;
                if (dateFrom && day < dateFrom) return false;
                if (dateTo && day > dateTo) return false;
            }
            return true;
        });

        if (sort.field) {
            const get = (row) => (sortValue ? sortValue(row, sort.field) : row?.[sort.field]);
            const dir = sort.direction === 'desc' ? -1 : 1;
            out = out
                .map((row, i) => ({ row, i }))
                .sort((a, b) => {
                    const av = get(a.row);
                    const bv = get(b.row);
                    // Blanks stay last whichever way you sort.
                    if (isBlank(av) !== isBlank(bv)) return isBlank(av) ? 1 : -1;
                    return compareValues(av, bv) * dir || a.i - b.i;
                })
                .map(({ row }) => row);
        }
        return out;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [list, query, filterValues, dateFrom, dateTo, sort, filterDefs]);

    function sortBy(field) {
        setSort((s) => (s.field === field ? { field, direction: s.direction === 'asc' ? 'desc' : 'asc' } : { field, direction: 'asc' }));
    }

    function setFilter(key, value) {
        setFilterValues((v) => ({ ...v, [key]: value }));
    }

    function reset() {
        setQuery('');
        setFilterValues({});
        setDateFrom('');
        setDateTo('');
        setSort(defaultSort ?? { field: null, direction: 'asc' });
    }

    const isFiltered = query.trim() !== '' || dateFrom !== '' || dateTo !== '' || Object.values(filterValues).some((v) => !isBlank(v));

    return {
        mode: 'client',
        rows: visible,
        total: list.length,
        query,
        setQuery,
        filters: filterDefs.map((f) => ({ ...f, selected: filterValues[f.key] ?? '' })),
        setFilter,
        hasDates: !!dateKey,
        dateLabel,
        dateFrom,
        setDateFrom,
        dateTo,
        setDateTo,
        sort,
        sortBy,
        reset,
        isFiltered,
    };
}

// -- Server-side lists --------------------------------------------------------

/**
 * Toolbar state for a paginated page whose filtering happens in the
 * controller (see App\Support\ListQuery).
 *
 *   url      the page's own URL, e.g. '/qdn/compliance'
 *   filters  the page's `filters` prop (current query string, incl. sort/direction)
 *   options:
 *     filters    [{ key, label, options: [{value,label}] | string[], allLabel? }]
 *     hasDates   show Date From / Date To (sent as date_from / date_to)
 *     dateLabel  label for the date inputs
 *     keep       query keys that Reset keeps (e.g. a tab)
 */
export function useServerList(url, current = {}, { filters = [], hasDates = false, dateLabel = 'Date', keep = [] } = {}) {
    const initial = () => ({
        q: current.q ?? '',
        date_from: current.date_from ?? '',
        date_to: current.date_to ?? '',
        ...Object.fromEntries(filters.map((f) => [f.key, current[f.key] ?? ''])),
    });
    const [form, setForm] = useState(initial);

    function visit(params) {
        const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => !isBlank(v)));
        router.get(url, clean, { preserveState: true, preserveScroll: true, replace: true });
    }

    const kept = () => Object.fromEntries(keep.map((k) => [k, current[k]]));

    function apply(overrides = {}) {
        visit({ ...kept(), ...form, sort: current.sort, direction: current.direction, ...overrides });
    }

    function sortBy(field) {
        const direction = current.sort === field && current.direction === 'asc' ? 'desc' : 'asc';
        // Sort keeps the filters already applied (not unsaved edits in the form).
        const applied = Object.fromEntries(['q', 'date_from', 'date_to', ...filters.map((f) => f.key), ...keep].map((k) => [k, current[k]]));
        visit({ ...applied, sort: field, direction });
    }

    function reset() {
        setForm({ q: '', date_from: '', date_to: '', ...Object.fromEntries(filters.map((f) => [f.key, ''])) });
        visit(kept());
    }

    const isFiltered = ['q', 'date_from', 'date_to', ...filters.map((f) => f.key)].some((k) => !isBlank(current[k]));

    return {
        mode: 'server',
        query: form.q,
        setQuery: (v) => setForm((f) => ({ ...f, q: v })),
        filters: filters.map((f) => ({
            ...f,
            options: (f.options ?? []).map((o) => (typeof o === 'object' ? { value: String(o.value), label: o.label } : { value: String(o), label: String(o) })),
            selected: form[f.key] ?? '',
        })),
        setFilter: (key, value) => setForm((f) => ({ ...f, [key]: value })),
        hasDates,
        dateLabel,
        dateFrom: form.date_from,
        setDateFrom: (v) => setForm((f) => ({ ...f, date_from: v })),
        dateTo: form.date_to,
        setDateTo: (v) => setForm((f) => ({ ...f, date_to: v })),
        sort: { field: current.sort ?? null, direction: current.direction ?? 'desc' },
        sortBy,
        apply,
        reset,
        isFiltered,
    };
}

// -- Toolbar ------------------------------------------------------------------

/**
 * Search box + one select per filter + optional date range + count + Reset.
 * Works with either hook above. In client mode everything applies as you
 * type; in server mode the Apply button (or Enter) sends the query.
 *
 * Props: list (from useClientList / useServerList), searchPlaceholder,
 * count (server mode: the paginator's total), noun ("QDN", "item"...),
 * children (extra buttons, e.g. Export, shown at the end of the row).
 */
export function ListToolbar({ list, searchPlaceholder = 'Search…', count, noun = 'row', children }) {
    const isServer = list.mode === 'server';
    const shown = isServer ? count : list.rows.length;
    const plural = (n) => `${n.toLocaleString()} ${noun}${n === 1 ? '' : 's'}`;

    function onSubmit(e) {
        e.preventDefault();
        if (isServer) list.apply();
    }

    return (
        <form onSubmit={onSubmit} className="qdn-records-filters qdn-list-toolbar" role="search">
            <div className="qdn-field" style={{ gridColumn: 'span 2', minWidth: 0 }}>
                <label>Search</label>
                <div className="qdn-emp-search-input-wrap">
                    <Search size={14} className="qdn-emp-search-icon" />
                    <input
                        type="search"
                        placeholder={searchPlaceholder}
                        value={list.query}
                        aria-label="Search"
                        onChange={(e) => list.setQuery(e.target.value)}
                    />
                </div>
            </div>

            {list.filters.map((f) => (
                <div className="qdn-field" key={f.key}>
                    <label>{f.label}</label>
                    <select
                        value={f.selected}
                        aria-label={f.label}
                        onChange={(e) => {
                            list.setFilter(f.key, e.target.value);
                            if (isServer) list.apply({ [f.key]: e.target.value });
                        }}
                    >
                        <option value="">{f.allLabel ?? `All`}</option>
                        {f.options.map((o) => (
                            <option key={o.value} value={o.value}>
                                {o.label}
                            </option>
                        ))}
                    </select>
                </div>
            ))}

            {list.hasDates && (
                <>
                    <div className="qdn-field">
                        <label>{list.dateLabel} From</label>
                        <input type="date" value={list.dateFrom} max={list.dateTo || undefined} onChange={(e) => list.setDateFrom(e.target.value)} />
                    </div>
                    <div className="qdn-field">
                        <label>{list.dateLabel} To</label>
                        <input type="date" value={list.dateTo} min={list.dateFrom || undefined} onChange={(e) => list.setDateTo(e.target.value)} />
                    </div>
                </>
            )}

            <div className="qdn-field" style={{ gridColumn: '1 / -1' }}>
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center', justifyContent: 'space-between' }}>
                    <span className="qdn-table-count">
                        {isServer
                            ? `${plural(shown ?? 0)}${list.isFiltered ? ' found' : ''}`
                            : list.isFiltered
                              ? `${shown.toLocaleString()} of ${plural(list.total)}`
                              : plural(list.total)}
                    </span>
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: 8, alignItems: 'center' }}>
                        {isServer && (
                            <button type="submit" className="qdn-btn">
                                Apply
                            </button>
                        )}
                        <button
                            type="button"
                            className="qdn-btn qdn-btn-secondary"
                            onClick={list.reset}
                            disabled={!isServer && !list.isFiltered && !list.sort?.field}
                            title="Clear search, filters and sort"
                        >
                            <RotateCcw size={14} style={{ display: 'inline', marginRight: 6, verticalAlign: '-2px' }} />
                            Reset
                        </button>
                        {children}
                    </div>
                </div>
            </div>
        </form>
    );
}

/** Empty-table message: tells "nothing here" apart from "nothing matches". */
export function emptyMessage(list, emptyLabel) {
    if (list.mode === 'client') {
        return list.total === 0 ? emptyLabel : 'No rows match your search or filters.';
    }
    return list.isFiltered ? 'No rows match your search or filters.' : emptyLabel;
}
