import { Head } from '@inertiajs/react';
import { Wrench } from 'lucide-react';
import QdnListTable from '@/Components/QdnListTable';
import BackLink from '@/Components/BackLink';

/**
 * Department's CAPA queue -- QDNs at For Dept CAPA where one of the
 * employee's Issued To departments hasn't submitted CAPA yet. A QDN can be
 * issued to several departments, so there is one row per department.
 * CAPA opens once every department has submitted RCA.
 * Props (from QdnWorkflowController@capaIndex): department, qdns
 */
export default function CapaIndex({ department, qdns }) {
    return (
        <div className="qdn-page">
            <Head title="For Department CAPA" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>For Department CAPA — {department ?? '—'}</h1>
            <p className="qdn-field-hint">
                CAPA opens once every Issued To department has submitted RCA. Each department submits its own CAPA.
            </p>

            <QdnListTable
                storageKey="capa"
                qdns={qdns}
                dateLabel="QDN Submitted"
                actionLabel="Update CAPA"
                actionIcon={Wrench}
                actionHref={(q) => `/qdn/capa/${q.id}?dept=${q.dept_id}`}
                emptyLabel="No QDNs currently awaiting CAPA from your department."
                showDepartment
            />
        </div>
    );
}
