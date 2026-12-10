import { Fragment, useEffect, useState } from "react";
import axios from "axios";

/**
 * Production line of each "Issued To" employee, read live from the
 * employee masterlist via GET /qdn/{id}/issued-to-production-lines
 * (QdnIssuedToProductionLineController). Renders nothing until the QDN
 * has an Issued To employee (e.g. before PE Validation).
 *
 * asField: read-only form fields (Details of Issuance in form layout).
 * Otherwise: <dt>/<dd> pairs for the <dl> layout.
 */
/**
 * Issued To employees already on the page (qdn.issued_departments, else
 * qdn.validation), shown straight away so Issued To never disappears even
 * if the live masterlist lookup fails.
 */
function fromQdn(qdn) {
    if (!qdn) return [];
    const rows = qdn.issued_departments?.length
        ? qdn.issued_departments
        : qdn.validation
            ? [qdn.validation]
            : [];
    const seen = new Set();
    return rows
        .filter((r) => r?.issued_to_employee_id || r?.issued_to_name)
        .filter((r) => {
            const k = String(r.issued_to_employee_id ?? r.issued_to_name);
            if (seen.has(k)) return false;
            seen.add(k);
            return true;
        })
        .map((r) => ({
            employee_id: String(r.issued_to_employee_id ?? r.issued_to_name),
            name: r.issued_to_name,
            department: r.department,
            production_line: r.prodline,
        }));
}

export function useIssuedToProductionLines(qdnId, qdn = null) {
    const initial = fromQdn(qdn);
    const [live, setLive] = useState(null);

    useEffect(() => {
        if (!qdnId) return;
        let alive = true;
        let url;
        try {
            url = route("qdn.issued-to-prodlines", qdnId);
        } catch {
            return; // route not registered: keep what the page already has
        }
        axios
            .get(url)
            .then((r) => alive && setLive(r.data?.employees ?? null))
            .catch(() => {});
        return () => {
            alive = false;
        };
    }, [qdnId]);

    return live?.length ? live : initial;
}

export default function IssuedToProductionLine({ qdnId, qdn = null, asField = false }) {
    const employees = useIssuedToProductionLines(qdnId ?? qdn?.id, qdn);
    if (!employees.length) return null;

    const multi = employees.length > 1;
    const label = (base, e) => (multi && e.department ? `${base} (${e.department})` : base);

    if (asField) {
        return employees.map((e) => (
            <Fragment key={e.employee_id}>
                <div className="qdn-field">
                    <label>{label("Issued To", e)}</label>
                    <input type="text" value={e.name ?? ""} disabled readOnly />
                </div>
                <div className="qdn-field">
                    <label>{label("Production Line", e)}</label>
                    <input type="text" value={e.production_line ?? "—"} disabled readOnly />
                </div>
            </Fragment>
        ));
    }

    return employees.map((e) => (
        <Fragment key={e.employee_id}>
            <dt>{label("Issued To", e)}</dt>
            <dd>{e.name ?? "—"}</dd>
            <dt>{label("Production Line", e)}</dt>
            <dd>{e.production_line ?? "—"}</dd>
        </Fragment>
    ));
}
