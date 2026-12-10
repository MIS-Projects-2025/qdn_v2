import { useEffect, useState } from 'react';
import axios from 'axios';
import { Link } from '@inertiajs/react';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/Components/ui/dialog';

/**
 * QDN Dashboard -> Breakdown -> "View list". Lists the QDNs behind one
 * Breakdown row (e.g. one Failure Mode), fetched on open from
 * QdnController@breakdownList with the Dashboard's applied filters, so it
 * matches the row's numbers. Invalid QDNs are left out, same as the Pareto.
 *
 * Props: row ({label, count} or null -- null keeps it closed), groupBy,
 * groupByLabel, filters (the Dashboard's applied `filters` prop), onClose.
 */
export default function BreakdownListModal({ row, groupBy, groupByLabel, filters = {}, onClose }) {
    const [state, setState] = useState({ loading: false, error: null, total: 0, rows: [] });

    useEffect(() => {
        if (!row) return;
        let cancelled = false;
        setState({ loading: true, error: null, total: 0, rows: [] });
        const { group_by: _ignored, ...applied } = filters;
        axios
            .get('/qdn/dashboard/breakdown-list', { params: { ...applied, group_by: groupBy, label: row.label } })
            .then((res) => {
                if (cancelled) return;
                setState({ loading: false, error: null, total: res.data.total ?? 0, rows: res.data.rows ?? [] });
            })
            .catch(() => {
                if (cancelled) return;
                setState({ loading: false, error: 'Could not load the list. Please try again.', total: 0, rows: [] });
            });
        return () => {
            cancelled = true;
        };
    }, [row, groupBy, filters]);

    const { loading, error, total, rows } = state;

    return (
        <Dialog open={!!row} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-w-5xl max-h-[85vh] flex flex-col">
                <DialogHeader>
                    <DialogTitle>
                        {groupByLabel}: {row?.label}
                    </DialogTitle>
                    <DialogDescription>
                        {loading
                            ? 'Loading QDNs...'
                            : `${total.toLocaleString()} QDN${total === 1 ? '' : 's'} matching the current filters (invalid QDNs excluded).`}
                        {!loading && total > rows.length && ` Showing the ${rows.length.toLocaleString()} most recent.`}
                    </DialogDescription>
                </DialogHeader>

                <div className="qdn-table-scroll qdn-breakdown-list-scroll">
                    <table className="qdn-table">
                        <thead>
                            <tr>
                                <th>QDN No</th>
                                <th>Lot ID</th>
                                <th>Qty</th>
                                <th>Package Type</th>
                                <th>Non Conformity</th>
                            </tr>
                        </thead>
                        <tbody>
                            {loading && (
                                <tr>
                                    <td colSpan={5}>Loading...</td>
                                </tr>
                            )}
                            {!loading && error && (
                                <tr>
                                    <td colSpan={5}>{error}</td>
                                </tr>
                            )}
                            {!loading && !error && rows.length === 0 && (
                                <tr>
                                    <td colSpan={5}>No QDNs found.</td>
                                </tr>
                            )}
                            {!loading &&
                                rows.map((q) => (
                                    <tr key={q.id}>
                                        <td>
                                            <Link href={`/qdn/records/${q.id}`}>{q.qdn_no}</Link>
                                        </td>
                                        <td>{q.lot_id || '—'}</td>
                                        <td>{q.lot_qty != null ? Number(q.lot_qty).toLocaleString() : '—'}</td>
                                        <td>{q.package_name || '—'}</td>
                                        <td>{q.nonconformity_name || '—'}</td>
                                    </tr>
                                ))}
                        </tbody>
                    </table>
                </div>
            </DialogContent>
        </Dialog>
    );
}
