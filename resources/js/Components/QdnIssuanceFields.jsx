import { SplitLotList } from "@/Components/SplitLotModal";
import QdnPhotos from "@/Components/QdnPhotos";
import IssuedToProductionLine from "@/Components/IssuedToProductionLine";
import QdnDetailsEditable from "@/Components/QdnDetailsEditable";

const CLASSIFICATIONS = ["Minor", "Major", "Critical"];

export function ReadOnly({ label, value }) {
    return (
        <div className="qdn-field">
            <label>{label}</label>
            <input type="text" value={value ?? ""} disabled readOnly />
        </div>
    );
}

/**
 * The QDN's "Details of Issuance", laid out exactly like the Create QDN
 * form (two columns of read-only fields, Photos under Detection Area,
 * Classification checkboxes, Details box). Used by PE Validation, RCA
 * and CAPA so each stage shows the QDN the way it was filed.
 */
export default function QdnIssuanceFields({ qdn, showIssuedDepartment = false }) {
    const detectedAt = qdn.detected_at ? new Date(qdn.detected_at).toLocaleString() : "";

    return (
        <div className="qdn-form qdn-form-readonly">
            <ReadOnly label="QDN No" value={qdn.qdn_no} />
            <ReadOnly label="Customer" value={qdn.customer_name} />
            <ReadOnly label="Lot ID" value={qdn.lot_id} />
            <ReadOnly label="Lot Qty" value={qdn.lot_qty} />
            <ReadOnly label="Device Name" value={qdn.device_name} />
            <ReadOnly label="Package Type" value={qdn.package_name} />
            <ReadOnly label="Machine No" value={qdn.machine_num} />
            <ReadOnly label="Detection Area" value={qdn.detection_area} />

            <QdnPhotos qdnId={qdn.id} asField />

            <ReadOnly label="Date & Time of Detection" value={detectedAt} />
            <ReadOnly label="Type of Non-Conformity / Failure Mode" value={qdn.nonconformity_name} />

            <div className="qdn-field">
                <label>Classification</label>
                <div className="qdn-checkbox-row">
                    {CLASSIFICATIONS.map((c) => (
                        <label key={c} className="qdn-checkbox">
                            <input type="checkbox" checked={qdn.classification === c} disabled readOnly />
                            {c}
                        </label>
                    ))}
                </div>
            </div>

            <div className="qdn-field qdn-field-wide">
                <QdnDetailsEditable
                    qdn={qdn}
                    heading={<label>Details of Non-Conformity / Failure Mode</label>}
                />
            </div>

            <ReadOnly label="Issued By" value={qdn.issued_by} />
            {showIssuedDepartment && (
                <ReadOnly
                    label={(qdn.issued_departments?.length ?? 0) > 1 ? "Issued Departments" : "Issued Department"}
                    value={
                        qdn.issued_departments?.length
                            ? [...new Set(qdn.issued_departments.map((d) => d.department).filter(Boolean))].join(", ")
                            : qdn.issued_department
                    }
                />
            )}
            <IssuedToProductionLine qdnId={qdn.id} qdn={qdn} asField />
        </div>
    );
}

// Mirrors App\Models\Qdn::DISPOSITIONS / DISPOSITION_LABELS.
export const DISPOSITIONS = [
    { value: "rework", label: "Rework" },
    { value: "split_lot", label: "Split Lot" },
    { value: "shutdown", label: "Shutdown" },
    { value: "shipback", label: "Shipback" },
    { value: "use_as_is", label: "Use As Is" },
    { value: "invalid", label: "Invalid" },
];

/**
 * Customer: Others QDNs skip PE Validation (the issuer picks Issued To on
 * Create QDN), so they never get a PE disposition. Same case-insensitive,
 * trimmed match as QdnController::customerIsOthers().
 */
export function isOthersQdn(qdn) {
    return (qdn?.customer_name ?? "").trim().toLowerCase() === "others";
}

/**
 * PE Validation result in the same read-only form layout, with the
 * Disposition shown as the same checkbox row PE ticks on PE Validation.
 * A QDN can be issued to several departments (qdn.issued_departments), so
 * Issued To is a table with one row per department when those are loaded,
 * otherwise the single latest qdn.validation.
 */
export function QdnValidationFields({ qdn }) {
    const v = qdn.validation ?? {};
    const by = v.validated_by ?? qdn.pe_disposition_by;
    const at = v.validated_at ?? qdn.pe_disposition_at;
    const others = isOthersQdn(qdn);
    const depts = qdn.issued_departments ?? [];
    return (
        <div className="qdn-form qdn-form-readonly">
            {!others && (
            <div className="qdn-field qdn-field-wide">
                <label>Disposition</label>
                <div className="qdn-checkbox-row qdn-checkbox-row-wrap">
                    {DISPOSITIONS.map((d) => (
                        <label key={d.value} className="qdn-checkbox">
                            <input type="checkbox" checked={qdn.pe_disposition === d.value} disabled readOnly />
                            {d.label}
                        </label>
                    ))}
                </div>
            </div>
            )}
            {!others && qdn.pe_disposition === "split_lot" && qdn.split_lots?.length > 0 && (
                <div className="qdn-field qdn-field-wide">
                    <label>Split Lot — New Lots</label>
                    <SplitLotList rows={qdn.split_lots} />
                </div>
            )}
            {depts.length > 0 ? (
                <div className="qdn-field qdn-field-wide">
                    <label>Issued To</label>
                    <table className="qdn-table">
                        <thead>
                            <tr>
                                <th>Emp No</th>
                                <th>Issued To</th>
                                <th>Department</th>
                                <th>Station</th>
                                <th>Product Line</th>
                                <th>Team Responsible</th>
                            </tr>
                        </thead>
                        <tbody>
                            {depts.map((d) => (
                                <tr key={d.id}>
                                    <td>{d.issued_to_employee_id ?? "—"}</td>
                                    <td>{d.issued_to_name ?? "—"}</td>
                                    <td>{d.department ?? "—"}</td>
                                    <td>{d.station ?? "—"}</td>
                                    <td>{d.prodline ?? "—"}</td>
                                    <td>{d.team ?? "—"}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            ) : (
                <>
                    <ReadOnly label="Issued To" value={v.issued_to_name} />
                    <ReadOnly label="Department" value={v.department ?? qdn.issued_department} />
                    <ReadOnly label="Station" value={v.station} />
                    <ReadOnly label="Product Line" value={v.prodline} />
                    <ReadOnly label="Team Responsible" value={v.team} />
                </>
            )}
            <ReadOnly label={others ? "Issued By" : "Validated By"} value={by} />
            <ReadOnly label={others ? "Issued At" : "Validated At"} value={at ? new Date(at).toLocaleString() : ""} />
            <div className="qdn-field qdn-field-wide">
                <label>Remarks</label>
                <textarea value={v.remarks ?? qdn.pe_disposition_remarks ?? ""} disabled readOnly />
            </div>
        </div>
    );
}
