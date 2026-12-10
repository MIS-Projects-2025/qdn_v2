import { useForm, Head } from "@inertiajs/react";
import QdnDetailCard from "@/Components/QdnDetailCard";
import RichTextEditor from "@/Components/RichTextEditor";
import EmployeeSearchSelect from "@/Components/EmployeeSearchSelect";
import BackLink from "@/Components/BackLink";

const EMPTY_LOT = {
    date_processed: "",
    lot_id: "",
    part_name: "",
    qty: "",
    inspected_by_employee_id: "",
    inspected_by_name: "",
    status: "",
    remarks: "",
    result_of_inspection: "",
};

// Answers Containment can't take (same list as QdnWorkflowController::NOT_APPLICABLE_PATTERN).
const NOT_APPLICABLE = /^\s*(n\s*\/\s*a|n\.?\s*a\.?|not\s+applicable|none|nil|-+)\s*$/i;
const plain = (v) => String(v ?? "").replace(/<[^>]*>/g, " ").replace(/&nbsp;/g, " ").trim();

// Every lot field is required; the server checks the same list.
const LOT_FIELDS = [
    ["date_processed", "Date Processed"],
    ["lot_id", "Lot ID"],
    ["part_name", "Part Name"],
    ["qty", "Qty"],
    ["inspected_by_employee_id", "Inspected By"],
    ["status", "Status"],
    ["remarks", "Remarks"],
    ["result_of_inspection", "Result of Inspection"],
];

/** "Enter Lot ID." / "N/A is not allowed..." / null */
function fieldProblem(value, label) {
    const t = plain(value);
    if (t === "") return `Enter ${label}.`;
    if (NOT_APPLICABLE.test(t)) return `N/A is not allowed in ${label}.`;
    return null;
}

// Inspected By: FVI Inspector 1/2 (same as the old CAPA containment table)
const INSPECTOR_TITLES = ["FVI Inspector 1", "FVI Inspector 2"];

/**
 * Containment -- the step right after PE Validation, answered once per QDN
 * by any of its Issued To departments:
 *   Yes -> the first 3 lots open. Every field of every row is required
 *          (Remove rows you don't need, "+ add lot" for more).
 *   No  -> Remarks (required).
 * N/A, NA, None, Nil or "-" is not accepted anywhere (checked here and on
 * the server).
 * Saving opens RCA for every Issued To department (CAPA follows RCA).
 *
 * Props (from QdnWorkflowController@containmentShow): qdn, departments,
 * canSubmit, submitBlockedReason
 */
export default function ContainmentShow({ qdn, departments, canSubmit, submitBlockedReason }) {
    const { data, setData, post, processing, errors } = useForm({
        answer: "",
        remarks: "",
        lots: [],
    });

    function chooseAnswer(answer) {
        setData((prev) => ({
            ...prev,
            answer,
            lots:
                answer === "yes" && prev.lots.length === 0
                    ? [{ ...EMPTY_LOT }, { ...EMPTY_LOT }, { ...EMPTY_LOT }]
                    : prev.lots,
        }));
    }

    function updateLot(index, field, value) {
        const rows = data.lots.slice();
        rows[index] = { ...rows[index], [field]: value };
        setData("lots", rows);
    }

    function updateInspector(index, employee) {
        const rows = data.lots.slice();
        rows[index] = {
            ...rows[index],
            inspected_by_employee_id: employee?.EMPLOYID ?? "",
            inspected_by_name: employee?.EMPLOYNAME ?? "",
        };
        setData("lots", rows);
    }

    function addLot() {
        setData("lots", [...data.lots, { ...EMPTY_LOT }]);
    }

    function removeLot(index) {
        const rows = data.lots.slice();
        rows.splice(index, 1);
        setData("lots", rows);
    }

    function handleSubmit(e) {
        e.preventDefault();
        post(`/qdn/containment/${qdn.id}`);
    }

    // Client-side check, shown under each field; the server repeats it.
    const lotProblems = data.lots.map((row) =>
        Object.fromEntries(
            LOT_FIELDS.map(([field, label]) => [field, fieldProblem(row[field], label)]).filter(([, p]) => p),
        ),
    );
    const lotsIncomplete = lotProblems.some((p) => Object.keys(p).length > 0);
    const remarksProblem = fieldProblem(data.remarks, "Remarks");
    const hint = !data.answer
        ? "Select Yes or No."
        : data.answer === "yes" && data.lots.length === 0
          ? "Add at least one lot."
          : data.answer === "yes" && lotsIncomplete
            ? "Fill in every field of every lot (remove the rows you don't need). N/A is not accepted."
            : data.answer === "no" && remarksProblem
              ? remarksProblem
              : null;

    // Server error first, else the client-side problem once the user has typed something in the row.
    const lotError = (index, field) => {
        const server = errors[`lots.${index}.${field}`];
        if (server) return server;
        const row = data.lots[index];
        const touched = LOT_FIELDS.some(([f]) => plain(row[f]) !== "");
        return touched ? lotProblems[index]?.[field] : null;
    };
    const ErrorText = ({ index, field }) => {
        const msg = lotError(index, field);
        return msg ? <p className="qdn-field-error">{msg}</p> : null;
    };

    return (
        <div className="qdn-page" style={{ maxWidth: 1200 }}>
            <Head title={`Containment — ${qdn.qdn_no}`} />
            <BackLink href="/qdn/containment" label="Back to Containment queue" />
            <h1>Containment — {qdn.qdn_no}</h1>

            <QdnDetailCard qdn={qdn} formLayout />

            <form onSubmit={handleSubmit} className="qdn-readonly-summary">
                <h2>Containment Action</h2>
                <p className="qdn-field-hint">
                    Issued to {departments.map((d) => d.department).filter(Boolean).join(", ") || "—"}.
                    Once saved, RCA opens for every Issued To department. CAPA opens after every department submits RCA.
                </p>

                <div className="qdn-field">
                    <label>Containment needed?</label>
                    <div className="qdn-checkbox-row">
                        <label className="qdn-checkbox">
                            <input
                                type="radio"
                                name="answer"
                                checked={data.answer === "yes"}
                                onChange={() => chooseAnswer("yes")}
                            />
                            Yes
                        </label>
                        <label className="qdn-checkbox">
                            <input
                                type="radio"
                                name="answer"
                                checked={data.answer === "no"}
                                onChange={() => chooseAnswer("no")}
                            />
                            No
                        </label>
                    </div>
                    {errors.answer && <p className="qdn-field-error">{errors.answer}</p>}
                </div>

                {data.answer === "yes" && (
                    <>
                        <h3 style={{ marginTop: 16 }}>First 3 lots</h3>
                        <p className="qdn-field-hint">
                            Every field is required. Remove the rows you don't need. N/A is not accepted.
                        </p>
                        <table className="qdn-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th>Date Processed</th>
                                    <th>Lot ID</th>
                                    <th>Part Name</th>
                                    <th>Qty</th>
                                    <th style={{ minWidth: 200 }}>Inspected By</th>
                                    <th>Status</th>
                                    <th style={{ minWidth: 220 }}>Remarks</th>
                                    <th>Result of Inspection</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                {data.lots.map((row, index) => (
                                    <tr key={index}>
                                        <td>{index + 1}</td>
                                        <td>
                                            <input
                                                type="datetime-local"
                                                value={row.date_processed ?? ""}
                                                onChange={(e) => updateLot(index, "date_processed", e.target.value)}
                                            />
                                            <ErrorText index={index} field="date_processed" />
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                value={row.lot_id ?? ""}
                                                onChange={(e) => updateLot(index, "lot_id", e.target.value)}
                                            />
                                            <ErrorText index={index} field="lot_id" />
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                value={row.part_name ?? ""}
                                                onChange={(e) => updateLot(index, "part_name", e.target.value)}
                                            />
                                            <ErrorText index={index} field="part_name" />
                                        </td>
                                        <td>
                                            <input
                                                type="number"
                                                min="0"
                                                style={{ width: 80 }}
                                                value={row.qty ?? ""}
                                                onChange={(e) => updateLot(index, "qty", e.target.value)}
                                            />
                                            <ErrorText index={index} field="qty" />
                                        </td>
                                        <td>
                                            <EmployeeSearchSelect
                                                compact
                                                value={
                                                    row.inspected_by_employee_id
                                                        ? { EMPLOYID: row.inspected_by_employee_id, EMPLOYNAME: row.inspected_by_name }
                                                        : null
                                                }
                                                titles={INSPECTOR_TITLES}
                                                placeholder="Inspector…"
                                                onChange={(employee) => updateInspector(index, employee)}
                                            />
                                            <ErrorText index={index} field="inspected_by_employee_id" />
                                        </td>
                                        <td>
                                            <select
                                                value={row.status ?? ""}
                                                onChange={(e) => updateLot(index, "status", e.target.value)}
                                            >
                                                <option value="">--</option>
                                                <option value="open">Open</option>
                                                <option value="done">Done</option>
                                            </select>
                                            <ErrorText index={index} field="status" />
                                        </td>
                                        <td>
                                            <RichTextEditor
                                                value={row.remarks}
                                                onChange={(html) => updateLot(index, "remarks", html)}
                                            />
                                            <ErrorText index={index} field="remarks" />
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                value={row.result_of_inspection ?? ""}
                                                onChange={(e) => updateLot(index, "result_of_inspection", e.target.value)}
                                            />
                                            <ErrorText index={index} field="result_of_inspection" />
                                        </td>
                                        <td>
                                            {data.lots.length > 1 && (
                                                <button
                                                    type="button"
                                                    className="qdn-btn qdn-btn-secondary"
                                                    onClick={() => removeLot(index)}
                                                >
                                                    Remove
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {errors.lots && <p className="qdn-field-error">{errors.lots}</p>}
                        <button type="button" className="qdn-btn" onClick={addLot}>
                            + add lot
                        </button>
                    </>
                )}

                {data.answer === "no" && (
                    <div className="qdn-field qdn-field-wide" style={{ marginTop: 12 }}>
                        <label htmlFor="containment_remarks">Remarks (required, N/A not accepted)</label>
                        <textarea
                            id="containment_remarks"
                            rows={4}
                            value={data.remarks}
                            onChange={(e) => setData("remarks", e.target.value)}
                            placeholder="Why no containment is needed"
                        />
                        {(errors.remarks || (data.remarks && remarksProblem)) && (
                            <p className="qdn-field-error">{errors.remarks ?? remarksProblem}</p>
                        )}
                    </div>
                )}

                {!canSubmit && (
                    <p className="qdn-restricted-notice">
                        {submitBlockedReason ??
                            "Only a Supervisor, Section Head, Engineer or Manager of an Issued To department, or an Issued To employee's approver, can submit Containment."}
                    </p>
                )}
                <div className="qdn-dashboard-section">
                    <button type="submit" className="qdn-btn" disabled={processing || !canSubmit || !!hint}>
                        Submit
                    </button>
                    {hint && canSubmit && <p className="qdn-field-hint">{hint}</p>}
                </div>
            </form>
        </div>
    );
}
