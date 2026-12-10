import { Head, Link } from '@inertiajs/react';
import { UserCog } from 'lucide-react';
import BackLink from '@/Components/BackLink';
import { ListToolbar, SortableTh, emptyMessage, useClientList } from '@/Components/ListControls';

const splitDepartments = (q) =>
    String(q.issued_department ?? '')
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);

/**
 * Department: PE's queue of every QDN currently owned by a department
 * -- i.e. every QDN whose "Issued To" can still meaningfully be corrected.
 * Not scoped to one department, since PE oversees all of them. Search,
 * filters (Customer, Classification, Status, Issued Department, Submitted
 * date range) and sortable headings come from Components/ListControls.
 * Props (from QdnReassignController@index): qdns
 */
export default function ReassignIndex({ qdns }) {
    const list = useClientList(qdns, {
        searchKeys: ['qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'status_label', 'issued_department'],
        filters: [
            { key: 'customer_name', label: 'Customer' },
            { key: 'classification', label: 'Classification' },
            { key: 'status_label', label: 'Status' },
            { key: 'issued_department', label: 'Issued Department', value: splitDepartments },
        ],
        dateKey: 'created_at',
        dateLabel: 'Submitted',
        defaultSort: { field: 'created_at', direction: 'asc' },
    });
    const th = (field, label) => <SortableTh field={field} label={label} sort={list.sort} onSort={list.sortBy} />;

    return (
        <div className="qdn-page">
            <Head title="Reassign QDN Issuance" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>Reassign QDN Issuance</h1>
            <p className="qdn-page-subtitle">
                Correct which department or employee a QDN was issued to. Each
                correction is logged -- the original assignment is kept, not
                overwritten.
            </p>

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
                            {th('status_label', 'Status')}
                            {th('issued_department', 'Issued Department')}
                            {th('created_at', 'QDN Submitted')}
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {list.rows.length === 0 && (
                            <tr>
                                <td colSpan={9}>{emptyMessage(list, 'No QDNs are currently in a reassignable state.')}</td>
                            </tr>
                        )}
                        {list.rows.map((q) => (
                            <tr key={q.id}>
                                <td>{q.qdn_no}</td>
                                <td>{q.lot_id || '—'}</td>
                                <td>{q.customer_name}</td>
                                <td>{q.device_name}</td>
                                <td>{q.classification}</td>
                                <td>{q.status_label}</td>
                                <td>{q.issued_department ?? '—'}</td>
                                <td>{q.created_at ? new Date(q.created_at).toLocaleString() : '—'}</td>
                                <td>
                                    <Link
                                        href={`/pe/reassign/${q.id}`}
                                        className="qdn-icon-link"
                                        title="Reassign"
                                        aria-label="Reassign"
                                    >
                                        <UserCog size={16} />
                                    </Link>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
