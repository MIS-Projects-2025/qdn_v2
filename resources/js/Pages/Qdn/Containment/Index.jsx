import { Head } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import QdnListTable from '@/Components/QdnListTable';
import BackLink from '@/Components/BackLink';

/**
 * Containment queue -- QDNs right after PE Validation (status
 * for_containment) issued to one of the employee's departments.
 * Containment is answered once per QDN: Yes (first 3 lots) or No (remarks).
 * Props (from QdnWorkflowController@containmentIndex): department, qdns
 */
export default function ContainmentIndex({ department, qdns }) {
    return (
        <div className="qdn-page">
            <Head title="For Containment" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>For Containment — {department ?? '—'}</h1>

            <QdnListTable
                storageKey="containment"
                qdns={qdns}
                dateLabel="QDN Submitted"
                actionLabel="Update Containment"
                actionIcon={ShieldCheck}
                actionHref={(q) => `/qdn/containment/${q.id}`}
                emptyLabel="No QDNs currently awaiting Containment."
                showDepartment
            />
        </div>
    );
}
