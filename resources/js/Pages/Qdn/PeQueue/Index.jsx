import { Head, Link } from '@inertiajs/react';
import { ClipboardCheck } from 'lucide-react';
import BackLink from '@/Components/BackLink';
import { ListToolbar, SortableTh, emptyMessage, useClientList } from '@/Components/ListControls';

// Icon per row `stage` (set by PeQueueController@index). The only stage is
// PE Validation and Assigning -- there is no PE RCA Validation step.
const STAGE_ICONS = {
    validation: ClipboardCheck,
};

/**
 * Department: PE's queue -- everything currently waiting on PE Validation
 * and Assigning. Search, filters (Customer, Classification, Stage,
 * Submitted date range) and sortable headings come from
 * Components/ListControls. Props (from PeQueueController@index): qdns (each
 * row tagged with stage/stage_label/action_label/action_href)
 */
export default function PeQueueIndex({ qdns }) {
    const list = useClientList(qdns, {
        searchKeys: ['qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'stage_label'],
        filters: [
            { key: 'customer_name', label: 'Customer' },
            { key: 'classification', label: 'Classification' },
            { key: 'stage_label', label: 'Stage' },
        ],
        dateKey: 'created_at',
        dateLabel: 'Submitted',
        defaultSort: { field: 'created_at', direction: 'asc' },
    });
    const th = (field, label) => <SortableTh field={field} label={label} sort={list.sort} onSort={list.sortBy} />;

    return (
        <div className="qdn-page">
            <Head title="PE Validation Queue" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>PE Validation Queue</h1>

            <ListToolbar list={list} noun="QDN" searchPlaceholder="QDN No, lot ID, customer, device…" />

            <div className="qdn-table-scroll">
                <table className="qdn-table">
                    <thead>
                        <tr>
                            {th('qdn_no', 'QDN No')}
                            {th('lot_id', 'Lot ID')}
                            {th('customer_name', 'Customer')}
                            {th('device_name', 'Device')}
                            {th('classification', 'Classification')}
                            {th('stage_label', 'Stage')}
                            {th('created_at', 'Submitted')}
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {list.rows.length === 0 && (
                            <tr>
                                <td colSpan={8}>{emptyMessage(list, 'Nothing currently waiting on PE.')}</td>
                            </tr>
                        )}
                        {list.rows.map((q) => {
                            const ActionIcon = STAGE_ICONS[q.stage] ?? ClipboardCheck;
                            return (
                                <tr key={`${q.stage}-${q.id}`}>
                                    <td>{q.qdn_no}</td>
                                    <td>{q.lot_id || '—'}</td>
                                    <td>{q.customer_name}</td>
                                    <td>{q.device_name}</td>
                                    <td>{q.classification}</td>
                                    <td>{q.stage_label}</td>
                                    <td>{q.created_at ? new Date(q.created_at).toLocaleString() : '—'}</td>
                                    <td>
                                        <Link
                                            href={q.action_href}
                                            className="qdn-icon-link"
                                            title={q.action_label}
                                            aria-label={q.action_label}
                                        >
                                            <ActionIcon size={16} />
                                        </Link>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
