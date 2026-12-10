import { Head } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import QdnListTable from '@/Components/QdnListTable';
import BackLink from '@/Components/BackLink';

/**
 * Department's RCA queue -- QDNs at For Dept RCA where one of the
 * employee's Issued To departments hasn't submitted RCA yet. A QDN can be
 * issued to several departments, so there is one row per department.
 * Each Issued To department submits its own RCA.
 * Props (from QdnWorkflowController@rcaIndex): department, qdns
 */
export default function RcaIndex({ department, qdns }) {
    return (
        <div className="qdn-page">
            <Head title="For Dept RCA" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>For Dept RCA — {department ?? '—'}</h1>
            <p className="qdn-field-hint">
                Each Issued To department submits its own RCA. CAPA opens once every department has submitted RCA.
            </p>

            <QdnListTable
                storageKey="rca"
                qdns={qdns}
                dateLabel="QDN Submitted"
                actionLabel="Update RCA"
                actionIcon={FlaskConical}
                actionHref={(q) => `/qdn/rca/${q.id}?dept=${q.dept_id}`}
                emptyLabel="No QDNs currently awaiting RCA from your department."
                showDepartment
            />
        </div>
    );
}
