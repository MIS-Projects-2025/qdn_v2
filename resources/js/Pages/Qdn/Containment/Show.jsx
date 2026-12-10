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

// Inspected By: FVI Inspector 1/2 (same as the old CAPA containment table)
const INSPECTOR_TITLES = ["FVI Inspector 1", "FVI Inspector 2"];

/**
 * Containment -- the step right after PE Validation, answered once per QDN
 * by any of its Issued To departments:
 *   Yes -> the first 3 lots open (Lot ID required on each row you fill in,
 *          "+ add lot" for more).
 *   No  -> Remarks (required).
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

    const filledLots = data.lots.filter((l) => (l.lot_id ?? "").trim() !== "").length;
    const hint = !data.answer
        ? "Select Yes or No."
        : data.answer === "yes" && filledLots === 0
          ? "Enter at least one Lot ID."
          : data.answer === "no" && !data.remarks.trim()
            ? "Enter the remarks."
            : null;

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
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                value={row.lot_id ?? ""}
                                                onChange={(e) => updateLot(index, "lot_id", e.target.value)}
                                            />
                                            {errors[`lots.${index}.lot_id`] && (
                                                <p className="qdn-field-error">{errors[`lots.${index}.lot_id`]}</p>
                                            )}
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                value={row.part_name ?? ""}
                                                onChange={(e) => updateLot(index, "part_name", e.target.value)}
                                            />
                                        </td>
                                        <td>
                                            <input
                                                type="number"
                                                min="0"
                                                style={{ width: 80 }}
                                                value={row.qty ?? ""}
                                                onChange={(e) => updateLot(index, "qty", e.target.value)}
                                            />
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
                                        </td>
                                        <td>
                                            <RichTextEditor
                                                value={row.remarks}
                                                onChange={(html) => updateLot(index, "remarks", html)}
                                            />
                                        </td>
                                        <td>
                                            <input
                                                type="text"
                                                value={row.result_of_inspection ?? ""}
                                                onChange={(e) => updateLot(index, "result_of_inspection", e.target.value)}
                                            />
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
                        <label htmlFor="containment_remarks">Remarks</label>
                        <textarea
                            id="containment_remarks"
                            rows={4}
                            value={data.remarks}
                            onChange={(e) => setData("remarks", e.target.value)}
                            placeholder="Why no containment is needed"
                        />
                        {errors.remarks && <p className="qdn-field-error">{errors.remarks}</p>}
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
