import { useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Camera,
    Download,
    Eye,
    ImageOff,
    Search,
} from "lucide-react";
import BackLink from "@/Components/BackLink";
import { ClassificationBadge, StatusBadge } from "@/Components/Badges";

// Open / Closed / Invalid -- same buckets as the Dashboard and QDN Records
// (FviOqaController::STATES). Open is the default.
const STATE_TABS = [
    { value: "open", label: "Open" },
    { value: "closed", label: "Closed" },
    { value: "invalid", label: "Invalid" },
];

const TABS = [
    { value: "", label: "All", countKey: "all" },
    { value: "fvi", label: "Final Visual Inspection", countKey: "fvi" },
    { value: "oqa", label: "OQA", countKey: "oqa" },
];

// Sortable headings: field = FviOqaController::SORTABLE key (null = not sortable).
// Same size for the three filter-panel buttons (<button> and <a> otherwise
// get different default font sizes, so Export looked bigger).
const PANEL_BTN = {
    fontSize: "0.875rem",
    lineHeight: 1.25,
    padding: "9px 18px",
    whiteSpace: "nowrap",
};

const COLUMNS = [
    { field: "photos_count", label: "Photo" },
    { field: "qdn_no", label: "QDN No" },
    { field: "detection_area", label: "Detection Area" },
    { field: "customer_name", label: "Customer" },
    { field: "device_name", label: "Device" },
    { field: "lot_id", label: "Lot ID" },
    { field: "nonconformity_name", label: "Non-Conformity" },
    { field: "classification", label: "Classification" },
    { field: "status", label: "Status" },
    { field: "created_at", label: "Date Issued" },
    { field: null, label: "Action" },
];

/**
 * QDNs detected at Final Visual Inspection or OQA, with their photos.
 * Props from FviOqaController@index: qdns (paginator), counts, filters,
 * statusOptions. Search, status, tab and sort all live in the query string;
 * Export Excel sends the same query to FviOqaController@export (all pages).
 */
export default function FviOqaIndex({
    qdns,
    counts,
    stateCounts = {},
    filters,
    statusOptions = [],
}) {
    const [form, setForm] = useState({
        q: filters.q ?? "",
        date_from: filters.date_from ?? "",
        date_to: filters.date_to ?? "",
        status: filters.status ?? "",
    });

    // Keep the current sort when filtering / switching tabs (back to page 1).
    function apply(overrides = {}) {
        const params = Object.fromEntries(
            Object.entries({
                ...form,
                state: filters.state,
                area: filters.area,
                sort: filters.sort,
                direction: filters.direction,
                ...overrides,
            }).filter(([, v]) => v),
        );
        router.get(route("qdn.fvi-oqa.index"), params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }

    function reset() {
        setForm({ q: "", date_from: "", date_to: "", status: "" });
        router.get(
            route("qdn.fvi-oqa.index"),
            Object.fromEntries(
                Object.entries({
                    state: filters.state,
                    area: filters.area,
                }).filter(([, v]) => v),
            ),
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }

    // Statuses differ per tab, so switching tabs clears the Status filter.
    function setState(value) {
        setForm((f) => ({ ...f, status: "" }));
        apply({ state: value, status: "" });
    }

    // Click a heading: ascending first, click again for descending.
    function sortBy(field) {
        const direction =
            filters.sort === field && filters.direction === "asc"
                ? "desc"
                : "asc";
        apply({ sort: field, direction });
    }

    // Applied filters (not unsaved form edits) + tab + sort, all pages.
    function exportUrl() {
        const params = Object.fromEntries(
            Object.entries({
                q: filters.q,
                date_from: filters.date_from,
                date_to: filters.date_to,
                status: filters.status,
                state: filters.state,
                area: filters.area,
                sort: filters.sort,
                direction: filters.direction,
            }).filter(([, v]) => v),
        );
        return route("qdn.fvi-oqa.export", params);
    }

    const total = qdns.total ?? qdns.data.length;

    return (
        <div className="qdn-page" style={{ maxWidth: 1400 }}>
            <Head title="FVI / OQA QDNs" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>FVI / OQA QDNs</h1>
            <p className="qdn-fvi-subtitle">
                QDNs detected at Final Visual Inspection or OQA, with their
                photos.
            </p>

            <div className="qdn-checkbox-row qdn-checkbox-row-wrap qdn-dashboard-section">
                {STATE_TABS.map((tab) => (
                    <button
                        key={tab.value}
                        type="button"
                        className={`qdn-btn qdn-tab${(filters.state ?? "open") === tab.value ? " is-active" : ""}`}
                        onClick={() => setState(tab.value)}
                    >
                        {tab.label}{" "}
                        <span className="qdn-fvi-count">
                            {stateCounts[tab.value] ?? 0}
                        </span>
                    </button>
                ))}
            </div>

            <div className="qdn-checkbox-row qdn-checkbox-row-wrap qdn-dashboard-section">
                {TABS.map((tab) => (
                    <button
                        key={tab.value || "all"}
                        type="button"
                        className={`qdn-btn qdn-tab${(filters.area ?? "") === tab.value ? " is-active" : ""}`}
                        onClick={() => apply({ area: tab.value })}
                    >
                        {tab.label}{" "}
                        <span className="qdn-fvi-count">
                            {counts[tab.countKey] ?? 0}
                        </span>
                    </button>
                ))}
            </div>

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    apply();
                }}
                className="qdn-records-filters"
            >
                <div className="qdn-field">
                    <label htmlFor="q">Search</label>
                    <div className="qdn-emp-search-input-wrap">
                        <Search size={14} className="qdn-emp-search-icon" />
                        <input
                            id="q"
                            type="text"
                            placeholder="QDN No, customer, device, lot…"
                            value={form.q}
                            onChange={(e) =>
                                setForm({ ...form, q: e.target.value })
                            }
                        />
                    </div>
                </div>
                <div className="qdn-field">
                    <label htmlFor="status">Status</label>
                    <select
                        id="status"
                        value={form.status}
                        onChange={(e) =>
                            setForm({ ...form, status: e.target.value })
                        }
                    >
                        <option value="">
                            All{" "}
                            {STATE_TABS.find(
                                (t) => t.value === (filters.state ?? "open"),
                            )?.label.toLowerCase()}{" "}
                            statuses
                        </option>
                        {statusOptions.map((s) => (
                            <option key={s.value} value={s.value}>
                                {s.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="qdn-field">
                    <label htmlFor="date_from">Date From</label>
                    <input
                        id="date_from"
                        type="date"
                        value={form.date_from}
                        onChange={(e) =>
                            setForm({ ...form, date_from: e.target.value })
                        }
                    />
                </div>
                <div className="qdn-field">
                    <label htmlFor="date_to">Date To</label>
                    <input
                        id="date_to"
                        type="date"
                        value={form.date_to}
                        onChange={(e) =>
                            setForm({ ...form, date_to: e.target.value })
                        }
                    />
                </div>
                {/* Buttons get their own full-width row so all three always fit
                    inside the panel (a single 180px grid cell overflowed). */}
                <div className="qdn-field" style={{ gridColumn: "1 / -1" }}>
                    <div
                        style={{
                            display: "flex",
                            flexWrap: "wrap",
                            gap: 8,
                            alignItems: "center",
                            justifyContent: "flex-end",
                        }}
                    >
                        <button
                            type="submit"
                            className="qdn-btn"
                            style={{
                                ...PANEL_BTN,
                                border: "1px solid #1d4ed8",
                            }}
                        >
                            Apply Filters
                        </button>
                        <button
                            type="button"
                            className="qdn-btn qdn-btn-secondary"
                            style={PANEL_BTN}
                            onClick={reset}
                        >
                            Reset
                        </button>
                        {/* Plain <a> (not Inertia Link) so the browser downloads the file. */}
                        <a
                            className="qdn-btn qdn-tab"
                            style={{
                                ...PANEL_BTN,
                                ...(total === 0
                                    ? { opacity: 0.5, pointerEvents: "none" }
                                    : {}),
                            }}
                            href={total === 0 ? undefined : exportUrl()}
                            aria-disabled={total === 0}
                            title="Download every row matching the applied filters"
                        >
                            <Download
                                size={14}
                                style={{
                                    display: "inline",
                                    marginRight: 6,
                                    verticalAlign: "-2px",
                                }}
                            />
                            Export Excel
                        </a>
                    </div>
                </div>
            </form>

            <div className="qdn-table-scroll">
                <table className="qdn-table">
                    <thead>
                        <tr>
                            {COLUMNS.map((col) => (
                                <SortableHeader
                                    key={col.label}
                                    col={col}
                                    filters={filters}
                                    onSort={sortBy}
                                />
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {qdns.data.length === 0 && (
                            <tr>
                                <td colSpan={11}>
                                    No FVI or OQA QDNs match these filters.
                                </td>
                            </tr>
                        )}
                        {qdns.data.map((q) => (
                            <tr key={q.id}>
                                <td>
                                    <Link
                                        href={route("qdn.records.show", q.id)}
                                        className="qdn-fvi-thumb"
                                        title="View photos"
                                    >
                                        {q.thumbnail ? (
                                            <>
                                                <img
                                                    src={q.thumbnail}
                                                    alt=""
                                                    loading="lazy"
                                                />
                                                {q.photos_count > 1 && (
                                                    <span className="qdn-fvi-thumb-count">
                                                        <Camera size={11} />{" "}
                                                        {q.photos_count}
                                                    </span>
                                                )}
                                            </>
                                        ) : (
                                            <span
                                                className="qdn-fvi-thumb-empty"
                                                title="No photos"
                                            >
                                                <ImageOff size={16} />
                                            </span>
                                        )}
                                    </Link>
                                </td>
                                <td
                                    style={{
                                        whiteSpace: "nowrap",
                                        fontWeight: 600,
                                    }}
                                >
                                    {q.qdn_no}
                                </td>
                                <td>
                                    <span
                                        className={`qdn-fvi-area qdn-fvi-area-${q.area ?? "other"}`}
                                    >
                                        {q.area === "oqa"
                                            ? "OQA"
                                            : q.area === "fvi"
                                              ? "FVI"
                                              : ""}
                                    </span>{" "}
                                    {q.detection_area}
                                </td>
                                <td>{q.customer_name || "—"}</td>
                                <td>{q.device_name || "—"}</td>
                                <td>{q.lot_id || "—"}</td>
                                <td>{q.nonconformity || "—"}</td>
                                <td>
                                    <ClassificationBadge
                                        classification={q.classification}
                                    />
                                </td>
                                <td>
                                    <StatusBadge
                                        status={q.status}
                                        label={q.status_label}
                                    />
                                </td>
                                <td style={{ whiteSpace: "nowrap" }}>
                                    {q.date_issued || "—"}
                                </td>
                                <td>
                                    <Link
                                        href={route("qdn.records.show", q.id)}
                                        className="qdn-icon-link"
                                        title="View"
                                        aria-label="View"
                                    >
                                        <Eye size={16} />
                                    </Link>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {qdns.last_page > 1 && (
                <div className="qdn-pagination">
                    <span className="qdn-pagination-summary">
                        Showing {qdns.from ?? 0}–{qdns.to ?? 0} of {qdns.total}
                    </span>
                    <div className="qdn-pagination-links">
                        {qdns.links.map((link, i) =>
                            link.url ? (
                                <Link
                                    key={i}
                                    href={link.url}
                                    preserveState
                                    preserveScroll
                                    className={`qdn-pagination-link${link.active ? " is-active" : ""}`}
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ) : (
                                <span
                                    key={i}
                                    className="qdn-pagination-link is-disabled"
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ),
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

function SortableHeader({ col, filters, onSort }) {
    if (!col.field) {
        return <th>{col.label}</th>;
    }
    const isActive = filters.sort === col.field;
    const Icon = isActive
        ? filters.direction === "asc"
            ? ArrowUp
            : ArrowDown
        : ArrowUpDown;

    return (
        <th
            aria-sort={
                isActive
                    ? filters.direction === "asc"
                        ? "ascending"
                        : "descending"
                    : "none"
            }
        >
            <button
                type="button"
                className="qdn-sort-btn"
                onClick={() => onSort(col.field)}
            >
                {col.label}
                <Icon size={13} />
            </button>
        </th>
    );
}
