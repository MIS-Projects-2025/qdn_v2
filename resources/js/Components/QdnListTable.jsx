import { Link } from '@inertiajs/react';
import { ListToolbar, SortableTh, emptyMessage, useClientList } from '@/Components/ListControls';

// "QA, Production" -> ['QA', 'Production'] so the Department filter lists
// each department once and matches a QDN issued to several of them.
const splitDepartments = (q) =>
    String(q.issued_department ?? '')
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);

/**
 * Shared table for every workflow stage's Index page (Qdn/Containment/Index,
 * Qdn/Rca/Index, Qdn/Capa/Index, Qdn/QaVerification/Index).
 * `showDepartment` adds an "Issued To Department" column (a QDN can be
 * issued to several departments; the RCA / CAPA queues list one row per
 * department, keyed by `row_key`). `showStatus` adds a Status column.
 *
 * Search, filters and sortable headings come from Components/ListControls
 * (client-side: every row of a queue is already on the page). Search
 * matches QDN No, Lot ID, customer, device, classification, department,
 * issued-to name and status. Filters: Customer, Classification, Issued To
 * Department (with showDepartment), Status (with showStatus), and a
 * date range on `dateField`. Every column heading sorts; default is oldest
 * waiting first. `storageKey` remembers search / filters / sort per page.
 *
 * `actionIcon` (a lucide-react icon component) renders the action link as
 * an icon instead of plain text -- `actionLabel` still becomes the
 * link's title/aria-label either way. Each caller's icon matches that
 * stage's icon in StatusRoadmap.jsx.
 */
export default function QdnListTable({
    qdns,
    dateLabel = 'Date',
    dateField = 'created_at',
    actionLabel,
    actionHref,
    actionIcon: ActionIcon,
    emptyLabel = 'No records found.',
    showStatus = false,
    showDepartment = false,
    storageKey,
}) {
    const list = useClientList(qdns, {
        searchKeys: ['qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'issued_department', 'issued_to_name', 'status_label',
            (q) => (q[dateField] ? new Date(q[dateField]).toLocaleDateString() : '')],
        filters: [
            { key: 'customer_name', label: 'Customer' },
            { key: 'classification', label: 'Classification' },
            ...(showDepartment ? [{ key: 'issued_department', label: 'Issued To Department', value: splitDepartments }] : []),
            ...(showStatus ? [{ key: 'status_label', label: 'Status', value: (q) => q.status_label ?? q.status }] : []),
        ],
        dateKey: dateField,
        dateLabel,
        defaultSort: { field: dateField, direction: 'asc' }, // oldest waiting first
        storageKey,
        sortValue: (q, field) => (field === 'status_label' ? q.status_label ?? q.status : q[field]),
    });

    const columnCount = 6 + (showStatus ? 1 : 0) + (showDepartment ? 1 : 0) + (actionLabel ? 1 : 0);
    const th = (field, label) => <SortableTh field={field} label={label} sort={list.sort} onSort={list.sortBy} />;

    return (
        <>
            <ListToolbar list={list} noun="QDN" searchPlaceholder="QDN No, lot ID, customer, device, department…" />

            <div className="qdn-table-scroll">
                <table className="qdn-table">
                    <thead>
                        <tr>
                            {th('qdn_no', 'QDN No')}
                            {th('lot_id', 'Lot ID')}
                            {th('customer_name', 'Customer')}
                            {th('device_name', 'Device')}
                            {th('classification', 'Classification')}
                            {showDepartment && th('issued_department', 'Issued To Department')}
                            {showStatus && th('status_label', 'Status')}
                            {th(dateField, dateLabel)}
                            {actionLabel && <th>Action</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {list.rows.length === 0 && (
                            <tr>
                                <td colSpan={columnCount}>{emptyMessage(list, emptyLabel)}</td>
                            </tr>
                        )}
                        {list.rows.map((q) => (
                            <tr key={q.row_key ?? q.id}>
                                <td>{q.qdn_no}</td>
                                <td>{q.lot_id || '—'}</td>
                                <td>{q.customer_name}</td>
                                <td>{q.device_name}</td>
                                <td>{q.classification}</td>
                                {showDepartment && (
                                    <td>
                                        {q.issued_department || '—'}
                                        {q.issued_to_name ? ` (${q.issued_to_name})` : ''}
                                    </td>
                                )}
                                {showStatus && <td>{q.status_label ?? q.status}</td>}
                                <td>{q[dateField] ? new Date(q[dateField]).toLocaleString() : '—'}</td>
                                {actionLabel && (
                                    <td>
                                        <Link
                                            href={actionHref(q)}
                                            className={ActionIcon ? 'qdn-icon-link' : undefined}
                                            title={actionLabel}
                                            aria-label={actionLabel}
                                        >
                                            {ActionIcon ? <ActionIcon size={16} /> : actionLabel}
                                        </Link>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}
