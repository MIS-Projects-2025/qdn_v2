import { useState } from "react";
import { useForm, Head } from "@inertiajs/react";
import EmployeeSearchSelect from "@/Components/EmployeeSearchSelect";
import BackLink from "@/Components/BackLink";
import QdnIssuanceFields, { DISPOSITIONS } from "@/Components/QdnIssuanceFields";
import SplitLotModal, { SplitLotList } from "@/Components/SplitLotModal";

const norm = (v) => (v ?? "").trim().toLowerCase();

/**
 * Step 2 — Validate by Department: PE.
 *
 * PE ticks one Disposition and, unless it's Invalid, adds one Issued To
 * employee per department. The QDN keeps one QDN No; every department
 * listed answers its own RCA, then its own CAPA, after Containment.
 *
 * Split Lot opens SplitLotModal for the new lot ID(s) and quantity.
 *
 * Posts { disposition, issued_to: [{ employee_id }], split_lots, remarks } to
 * PeValidationController@store.
 * Props (from PeValidationController@show): qdn
 */
export default function Validate({ qdn }) {
    const { data, setData, post, processing, errors, transform } = useForm({
        disposition: "", // one of DISPOSITIONS
        split_lots: [], // [{ lot_id, quantity }] -- only for Split Lot
        issued_to: [], // [{ employee_id, employee_name, department, station, prodline, team }]
        remarks: "",
    });
    const [pickError, setPickError] = useState(null);

    // Each pick adds a row; the same department can't be added twice
    // (each department answers its own RCA / CAPA).
    function addEmployee(employee) {
        if (!employee?.EMPLOYID) return;
        if (data.issued_to.some((r) => r.employee_id === employee.EMPLOYID)) {
            setPickError(`${employee.EMPLOYNAME} is already listed.`);
            return;
        }
        if (!norm(employee.DEPARTMENT)) {
            setPickError(`${employee.EMPLOYNAME} has no department in the masterlist.`);
            return;
        }
        if (data.issued_to.some((r) => norm(r.department) === norm(employee.DEPARTMENT))) {
            setPickError(
                `${employee.DEPARTMENT} is already listed. Pick one Issued To per department.`,
            );
            return;
        }
        setPickError(null);
        setData("issued_to", [
            ...data.issued_to,
            {
                employee_id: employee.EMPLOYID,
                employee_name: employee.EMPLOYNAME,
                department: employee.DEPARTMENT ?? "",
                station: employee.STATION ?? "",
                prodline: employee.PRODLINE ?? "",
                team: employee.TEAM ?? "",
            },
        ]);
    }

    function removeEmployee(index) {
        const rows = data.issued_to.slice();
        rows.splice(index, 1);
        setData("issued_to", rows);
    }

    // Split Lot opens a modal for the new lot ID(s) and quantity.
    const [showSplitLot, setShowSplitLot] = useState(false);

    // Exactly one disposition; clicking the checked one again clears it.
    function setDisposition(value) {
        const next = data.disposition === value ? "" : value;
        setData("disposition", next);
        if (next === "split_lot") setShowSplitLot(true);
    }

    function saveSplitLots(rows) {
        setData((prev) => ({ ...prev, split_lots: rows }));
        setShowSplitLot(false);
    }

    // Closing the modal without saving any lot leaves Split Lot unticked.
    function cancelSplitLots() {
        setShowSplitLot(false);
        setData((prev) =>
            prev.disposition === "split_lot" && prev.split_lots.length === 0
                ? { ...prev, disposition: "" }
                : prev,
        );
    }

    const isInvalid = data.disposition === "invalid";
    const isSplitLot = data.disposition === "split_lot";
    const splitLotMissing = isSplitLot && data.split_lots.length === 0;
    const splitLotErrors = Object.entries(errors)
        .filter(([k]) => k.startsWith("split_lots"))
        .map(([, v]) => v);

    const submitHint = !data.disposition
        ? "Tick a Disposition above to enable Submit."
        : splitLotMissing
          ? "Enter the new lot ID and quantity for Split Lot to enable Submit."
          : !isInvalid && data.issued_to.length === 0
            ? "Search and add at least one Issued To employee to enable Submit."
            : null;

    function handleSubmit(e) {
        e.preventDefault();
        transform((d) => ({
            disposition: d.disposition,
            remarks: d.remarks,
            split_lots: d.disposition === "split_lot" ? d.split_lots : [],
            issued_to: d.disposition === "invalid"
                ? []
                : d.issued_to.map((r) => ({ employee_id: r.employee_id })),
        }));
        post(`/pe/qdn/${qdn.id}/validate`);
    }

    const rowErrors = Object.entries(errors)
        .filter(([k]) => k.startsWith("issued_to"))
        .map(([, v]) => v);

    return (
        <div className="qdn-page">
            <Head title={`Validate ${qdn.qdn_no}`} />
            <BackLink href={route("pe.queue.index")} label="Back to PE Queue" />
            <h1>PE Validation — {qdn.qdn_no}</h1>

            <QdnIssuanceFields qdn={qdn} />

            <form onSubmit={handleSubmit} className="qdn-form">
                <div className="qdn-field qdn-field-wide">
                    <h2 className="qdn-form-heading">PE Validation</h2>
                </div>

                <div className="qdn-field qdn-field-wide">
                    <label>Disposition</label>
                    <div className="qdn-checkbox-row qdn-checkbox-row-wrap">
                        {DISPOSITIONS.map((d) => (
                            <label key={d.value} className="qdn-checkbox">
                                <input
                                    type="checkbox"
                                    checked={data.disposition === d.value}
                                    onChange={() => setDisposition(d.value)}
                                />
                                {d.label}
                            </label>
                        ))}
                    </div>
                    <p className="qdn-field-hint">
                        Invalid closes the QDN. Any other disposition sends it
                        to Containment, then every Issued To department answers
                        its own RCA, then its own CAPA.
                    </p>
                    {errors.disposition && (
                        <p className="qdn-field-error">{errors.disposition}</p>
                    )}
                </div>

                {isSplitLot && (
                    <div className="qdn-field qdn-field-wide">
                        <label>Split Lot — New Lots</label>
                        {data.split_lots.length > 0 ? (
                            <SplitLotList rows={data.split_lots} />
                        ) : (
                            <p className="qdn-field-hint">No new lot entered yet.</p>
                        )}
                        <div>
                            <button
                                type="button"
                                className="btn btn-sm btn-outline"
                                style={{ marginTop: 8 }}
                                onClick={() => setShowSplitLot(true)}
                            >
                                {data.split_lots.length > 0
                                    ? "Edit new lots"
                                    : "Add new lot"}
                            </button>
                        </div>
                        {splitLotErrors.map((m, i) => (
                            <p key={i} className="qdn-field-error">{m}</p>
                        ))}
                    </div>
                )}

                {data.disposition && !isInvalid && (
                    <div className="qdn-field qdn-field-wide">
                        <label htmlFor="issued_to_employee_id">
                            Issued To (one employee per department)
                        </label>
                        <EmployeeSearchSelect
                            value={null}
                            onChange={addEmployee}
                            placeholder="Search an employee to add…"
                        />
                        <p className="qdn-field-hint">
                            Add more than one to issue this QDN to several
                            departments under the same QDN No. Each one answers
                            its own RCA and CAPA.
                        </p>
                        {pickError && <p className="qdn-field-error">{pickError}</p>}
                        {rowErrors.map((msg, i) => (
                            <p key={i} className="qdn-field-error">{msg}</p>
                        ))}

                        <table className="qdn-table" style={{ marginTop: 8 }}>
                            <thead>
                                <tr>
                                    <th>Emp No</th>
                                    <th>Issued To</th>
                                    <th>Department</th>
                                    <th>Station</th>
                                    <th>Product Line</th>
                                    <th>Team Responsible</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                {data.issued_to.length === 0 && (
                                    <tr>
                                        <td colSpan={7}>No Issued To added yet.</td>
                                    </tr>
                                )}
                                {data.issued_to.map((r, i) => (
                                    <tr key={r.employee_id}>
                                        <td>{r.employee_id}</td>
                                        <td>{r.employee_name}</td>
                                        <td>{r.department || "—"}</td>
                                        <td>{r.station || "—"}</td>
                                        <td>{r.prodline || "—"}</td>
                                        <td>{r.team || "—"}</td>
                                        <td>
                                            <button
                                                type="button"
                                                className="qdn-btn qdn-btn-secondary"
                                                onClick={() => removeEmployee(i)}
                                            >
                                                Remove
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <div className="qdn-field qdn-field-wide">
                    <label htmlFor="remarks">Remarks</label>
                    <textarea
                        id="remarks"
                        value={data.remarks}
                        onChange={(e) => setData("remarks", e.target.value)}
                    />
                </div>

                <button
                    type="submit"
                    disabled={
                        processing ||
                        !data.disposition ||
                        splitLotMissing ||
                        (!isInvalid && data.issued_to.length === 0)
                    }
                >
                    Submit
                </button>
                {submitHint && !processing && (
                    <p className="qdn-field-hint qdn-field-wide">{submitHint}</p>
                )}
            </form>

            <SplitLotModal
                show={showSplitLot}
                originalLotId={qdn.lot_id}
                originalQty={qdn.lot_qty}
                initialRows={data.split_lots}
                onSave={saveSplitLots}
                onCancel={cancelSplitLots}
            />
        </div>
    );
}
