import { Link } from '@inertiajs/react';
import { CheckCircle2, Clock } from 'lucide-react';

/**
 * Every Issued To department on a QDN and whether it has submitted RCA and
 * CAPA yet. Shown on the RCA and CAPA pages, since a QDN can be issued to
 * several departments. The QDN moves to CAPA once every department has
 * submitted RCA, and to PE / EE / QA / Production approval once every
 * department has submitted CAPA.
 *
 * departments: [{ id, department, issued_to_name, rca_done, capa_done, current }]
 */
export default function DepartmentProgress({ departments = [], current = null }) {
    if (departments.length === 0) return null;

    const mark = (done) =>
        done ? (
            <span style={{ color: '#15803d' }}>
                <CheckCircle2 size={14} style={{ verticalAlign: 'text-bottom' }} /> Submitted
            </span>
        ) : (
            <span style={{ color: '#b45309' }}>
                <Clock size={14} style={{ verticalAlign: 'text-bottom' }} /> Open
            </span>
        );

    return (
        <section className="qdn-readonly-summary">
            <h2>Issued To Departments</h2>
            <table className="qdn-table">
                <thead>
                    <tr>
                        <th>Department</th>
                        <th>Issued To</th>
                        <th>RCA</th>
                        <th>CAPA</th>
                    </tr>
                </thead>
                <tbody>
                    {departments.map((d) => (
                        <tr key={d.id} style={d.id === current?.id ? { fontWeight: 600 } : undefined}>
                            <td>
                                {d.department ?? '—'}
                                {d.id === current?.id ? ' (this form)' : ''}
                            </td>
                            <td>{d.issued_to_name ?? '—'}</td>
                            <td>{mark(d.rca_done)}</td>
                            <td>{mark(d.capa_done)}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </section>
    );
}
