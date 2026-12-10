import { useForm, Head } from "@inertiajs/react";
import { CheckSquare, Wrench } from "lucide-react";
import QdnDetailCard from "@/Components/QdnDetailCard";
import RichTextEditor from "@/Components/RichTextEditor";
import EmployeeSearchSelect from "@/Components/EmployeeSearchSelect";
import { Timeline, TimelineItem } from "@/Components/Timeline";
import BackLink from "@/Components/BackLink";
import DepartmentProgress from "@/Components/DepartmentProgress";

// Answers CAPA can't take (same list as QdnWorkflowController::NOT_APPLICABLE_PATTERN).
const NOT_APPLICABLE = /^\s*(n\s*\/\s*a|n\.?\s*a\.?|not\s+applicable|none|nil|-+)\s*$/i;
const stripHtml = (v) => (v ?? "").replace(/<[^>]*>/g, "").replace(/&nbsp;/g, " ").trim();
const isNotApplicable = (v) => { const t = stripHtml(v); return t !== "" && NOT_APPLICABLE.test(t); };

const EMPTY_CORRECTION_ROW = {
    activity: "",
    qty_in: "",
    qty_out: "",
    operator_employee_id: "",
    operator_employee_name: "",
    supervisor_employee_id: "",
    supervisor_employee_name: "",
    machine_id: "",
    work_date: "",
    remarks: "",
};

// Select Operator/FVI/OQA: FVI Inspector 1/2, QA Inspector 1/2, or *Operator*
const OPERATOR_TITLES = [
    "FVI Inspector 1",
    "FVI Inspector 2",
    "QA Inspector 1",
    "QA Inspector 2",
];
const OPERATOR_LIKE = ["%Operator%"];
// Select Supervisor: *Supervisor*
const SUPERVISOR_LIKE = ["%Supervisor%"];

/**
 * Corrective & Preventive Action for ONE Issued To department (`dept`).
 * A QDN issued to several departments gets one CAPA from each; CAPA opens
 * once every department has submitted RCA. Containment is no longer part of CAPA: it is its
 * own step right after PE Validation (see Qdn/Containment/Show.jsx) and is
 * shown read-only in QdnDetailCard.
 *
 *   Correction Action ("Rework Traveller") -- optional repeatable rows.
 *   Corrective Action -- What / Responsible / When / Status, all required.
 *
 * N/A is not accepted as an answer anywhere in CAPA (checked here and in
 * QdnWorkflowController@capaStore).
 *
 * Props (from QdnWorkflowController@capaShow): qdn, dept, departments,
 * canSubmit, submitBlockedReason, lastReturn, correctionChecked,
 * correction, correctiveAction, machines
 */
export default function CapaShow({
    qdn,
    dept,
    departments = [],
    canSubmit,
    submitBlockedReason,
    lastReturn,
    correctionChecked,
    correction,
    correctiveAction,
    machines,
}) {
    const { data, setData, post, processing, errors } = useForm({
        correction_checked: correctionChecked,
        correction,
        corrective: {
            what: correctiveAction.what || "",
            responsible_employee_id:
                correctiveAction.responsible_employee_id || "",
            responsible_employee_name:
                correctiveAction.responsible_employee_name || "",
            when: correctiveAction.when || "",
            status: correctiveAction.status || "",
        },
    });

    function toggleCorrection(e) {
        const checked = e.target.checked;
        setData("correction_checked", checked);
        if (checked && data.correction.length === 0) {
            setData("correction", [{ ...EMPTY_CORRECTION_ROW }]);
        }
    }

    function updateCorrectionRow(index, field, value) {
        const rows = data.correction.slice();
        rows[index] = { ...rows[index], [field]: value };
        setData("correction", rows);
    }

    function updateCorrectionOperator(index, employee) {
        const rows = data.correction.slice();
        rows[index] = {
            ...rows[index],
            operator_employee_id: employee?.EMPLOYID ?? "",
            operator_employee_name: employee?.EMPLOYNAME ?? "",
        };
        setData("correction", rows);
    }

    function updateCorrectionSupervisor(index, employee) {
        const rows = data.correction.slice();
        rows[index] = {
            ...rows[index],
            supervisor_employee_id: employee?.EMPLOYID ?? "",
            supervisor_employee_name: employee?.EMPLOYNAME ?? "",
        };
        setData("correction", rows);
    }

    function addCorrectionRow() {
        setData("correction", [
            ...data.correction,
            { ...EMPTY_CORRECTION_ROW },
        ]);
    }

    function removeCorrectionRow(index) {
        const rows = data.correction.slice();
        rows.splice(index, 1);
        setData("correction", rows);
    }

    function updateCorrective(field, value) {
        setData("corrective", { ...data.corrective, [field]: value });
    }

    function updateCorrectiveResponsible(employee) {
        setData("corrective", {
            ...data.corrective,
            responsible_employee_id: employee?.EMPLOYID ?? "",
            responsible_employee_name: employee?.EMPLOYNAME ?? "",
        });
    }

    // Client-side copy of the server rules, so the Submit button explains
    // what's missing instead of failing after a round trip.
    const naFields = [
        data.corrective.what,
        ...(data.correction_checked
            ? data.correction.flatMap((r) => [r.activity, r.remarks])
            : []),
    ];
    const submitHint = naFields.some(isNotApplicable)
        ? "N/A is not allowed in CAPA. Enter the actual answer."
        : !data.corrective.what.trim() ||
            !data.corrective.responsible_employee_id ||
            !data.corrective.when ||
            !data.corrective.status
          ? "Fill in every Corrective Action field (What, Responsible, When, Status)."
          : null;

    function handleSubmit(e) {
        e.preventDefault();
        post(`/qdn/capa/${qdn.id}?dept=${dept.id}`);
    }

    const correctiveResponsibleValue = data.corrective.responsible_employee_id
        ? {
              EMPLOYID: data.corrective.responsible_employee_id,
              EMPLOYNAME: data.corrective.responsible_employee_name,
          }
        : null;

    return (
        <div className="qdn-page" style={{ maxWidth: 1200 }}>
            <Head title={`CAPA — ${qdn.qdn_no}`} />
            <BackLink href="/qdn/capa" label="Back to Dept CAPA queue" />
            <h1>Corrective &amp; Preventive Actions (CAPA) — {qdn.qdn_no} ({dept.department})</h1>

            <QdnDetailCard qdn={qdn} formLayout />

            <DepartmentProgress departments={departments} current={dept} />

            {lastReturn && (
                <div className="qdn-return-banner">
                    <strong>Returned for update</strong> by{" "}
                    {lastReturn.returned_by ?? "—"}
                    {lastReturn.stage === "qa"
                        ? " (QA Verification)"
                        : lastReturn.stage === "cross_approval"
                        ? " (PE / EE / QA / Production Disapproved, returned to RCA)"
                        : " (Dept Approval, before that step was removed)"}
                    {lastReturn.returned_at
                        ? ` on ${new Date(lastReturn.returned_at).toLocaleString()}`
                        : ""}
                    {lastReturn.remarks ? `: "${lastReturn.remarks}"` : ""}
                    <br />
                    Update and resubmit below — this becomes round{" "}
                    {qdn.capa_round}. Round {lastReturn.round} stays visible in
                    this QDN's CAPA history once you submit.
                </div>
            )}

            <form onSubmit={handleSubmit}>
                <Timeline>
                    <TimelineItem icon={Wrench} title="Correction Action">
                        <label className="qdn-checkbox">
                            <input
                                type="checkbox"
                                checked={data.correction_checked}
                                onChange={toggleCorrection}
                            />
                            Rework Traveller
                        </label>

                        {data.correction_checked && (
                            <>
                                <table
                                    className="qdn-table"
                                    style={{ marginTop: 12 }}
                                >
                                    <thead>
                                        <tr>
                                            <th>Activity</th>
                                            <th>Qty In</th>
                                            <th>Qty Out</th>
                                            <th style={{ minWidth: 200 }}>
                                                Select Operator/FVI/OQA
                                            </th>
                                            <th style={{ minWidth: 200 }}>
                                                Select Supervisor
                                            </th>
                                            <th>Machine No</th>
                                            <th>Date</th>
                                            <th style={{ minWidth: 220 }}>
                                                Remarks
                                            </th>
                                            <th></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.correction.map((row, index) => (
                                            <tr key={index}>
                                                <td>
                                                    <input
                                                        type="text"
                                                        value={
                                                            row.activity ?? ""
                                                        }
                                                        onChange={(e) =>
                                                            updateCorrectionRow(
                                                                index,
                                                                "activity",
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        style={{ width: 80 }}
                                                        value={row.qty_in ?? ""}
                                                        onChange={(e) =>
                                                            updateCorrectionRow(
                                                                index,
                                                                "qty_in",
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        style={{ width: 80 }}
                                                        value={
                                                            row.qty_out ?? ""
                                                        }
                                                        onChange={(e) =>
                                                            updateCorrectionRow(
                                                                index,
                                                                "qty_out",
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <EmployeeSearchSelect
                                                        compact
                                                        value={
                                                            row.operator_employee_id
                                                                ? {
                                                                      EMPLOYID:
                                                                          row.operator_employee_id,
                                                                      EMPLOYNAME:
                                                                          row.operator_employee_name,
                                                                  }
                                                                : null
                                                        }
                                                        titles={OPERATOR_TITLES}
                                                        like={OPERATOR_LIKE}
                                                        placeholder="Operator/FVI/OQA…"
                                                        onChange={(employee) =>
                                                            updateCorrectionOperator(
                                                                index,
                                                                employee,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <EmployeeSearchSelect
                                                        compact
                                                        value={
                                                            row.supervisor_employee_id
                                                                ? {
                                                                      EMPLOYID:
                                                                          row.supervisor_employee_id,
                                                                      EMPLOYNAME:
                                                                          row.supervisor_employee_name,
                                                                  }
                                                                : null
                                                        }
                                                        like={SUPERVISOR_LIKE}
                                                        placeholder="Supervisor…"
                                                        onChange={(employee) =>
                                                            updateCorrectionSupervisor(
                                                                index,
                                                                employee,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <select
                                                        value={
                                                            row.machine_id ?? ""
                                                        }
                                                        onChange={(e) =>
                                                            updateCorrectionRow(
                                                                index,
                                                                "machine_id",
                                                                e.target.value,
                                                            )
                                                        }
                                                    >
                                                        <option value="">
                                                            -- Machine --
                                                        </option>
                                                        {machines.map((m) => (
                                                            <option
                                                                key={m.id}
                                                                value={m.id}
                                                            >
                                                                {m.machine_num}
                                                            </option>
                                                        ))}
                                                    </select>
                                                </td>
                                                <td>
                                                    <input
                                                        type="date"
                                                        value={
                                                            row.work_date ?? ""
                                                        }
                                                        onChange={(e) =>
                                                            updateCorrectionRow(
                                                                index,
                                                                "work_date",
                                                                e.target.value,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <RichTextEditor
                                                        value={row.remarks}
                                                        onChange={(html) =>
                                                            updateCorrectionRow(
                                                                index,
                                                                "remarks",
                                                                html,
                                                            )
                                                        }
                                                    />
                                                </td>
                                                <td>
                                                    <button
                                                        type="button"
                                                        className="qdn-btn qdn-btn-secondary"
                                                        onClick={() =>
                                                            removeCorrectionRow(
                                                                index,
                                                            )
                                                        }
                                                    >
                                                        Remove
                                                    </button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                                {errors.correction && (
                                    <p className="qdn-field-error">
                                        {errors.correction}
                                    </p>
                                )}
                                <button
                                    type="button"
                                    className="qdn-btn"
                                    onClick={addCorrectionRow}
                                >
                                    + add row
                                </button>

                                <h3 style={{ marginTop: 20 }}>
                                    Summary of Work Traveller
                                </h3>
                                <table className="qdn-table">
                                    <thead>
                                        <tr>
                                            <th>Activity</th>
                                            <th>Qty In</th>
                                            <th>Qty Out</th>
                                            <th>Operator/FVI/OQA</th>
                                            <th>Supervisor</th>
                                            <th>Machine No</th>
                                            <th>Date</th>
                                            <th>Remarks</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {data.correction.length === 0 && (
                                            <tr>
                                                <td colSpan={8}>
                                                    No correction rows added
                                                    yet.
                                                </td>
                                            </tr>
                                        )}
                                        {data.correction.map((row, index) => {
                                            const machine = machines.find(
                                                (m) =>
                                                    String(m.id) ===
                                                    String(row.machine_id),
                                            );
                                            return (
                                                <tr key={index}>
                                                    <td>
                                                        {row.activity || "—"}
                                                    </td>
                                                    <td>{row.qty_in || "—"}</td>
                                                    <td>
                                                        {row.qty_out || "—"}
                                                    </td>
                                                    <td>
                                                        {row.operator_employee_name ||
                                                            "—"}
                                                    </td>
                                                    <td>
                                                        {row.supervisor_employee_name ||
                                                            "—"}
                                                    </td>
                                                    <td>
                                                        {machine?.machine_num ??
                                                            "—"}
                                                    </td>
                                                    <td>
                                                        {row.work_date || "—"}
                                                    </td>
                                                    <td
                                                        dangerouslySetInnerHTML={{
                                                            __html:
                                                                row.remarks ||
                                                                "—",
                                                        }}
                                                    />
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </>
                        )}
                    </TimelineItem>

                    <TimelineItem icon={CheckSquare} title="Corrective Action">
                        <div className="qdn-form">
                            <div className="qdn-field qdn-field-wide">
                                <label htmlFor="corrective_what">What *</label>
                                <textarea
                                    id="corrective_what"
                                    rows={3}
                                    value={data.corrective.what}
                                    onChange={(e) =>
                                        updateCorrective("what", e.target.value)
                                    }
                                />
                                {errors["corrective.what"] && (
                                    <p className="qdn-field-error">{errors["corrective.what"]}</p>
                                )}
                            </div>
                            <div className="qdn-field">
                                <label htmlFor="corrective_responsible">
                                    Responsible *
                                </label>
                                <EmployeeSearchSelect
                                    value={correctiveResponsibleValue}
                                    onChange={updateCorrectiveResponsible}
                                />
                                {errors["corrective.responsible_employee_id"] && (
                                    <p className="qdn-field-error">{errors["corrective.responsible_employee_id"]}</p>
                                )}
                            </div>
                            <div className="qdn-field">
                                <label htmlFor="corrective_when">When *</label>
                                <input
                                    id="corrective_when"
                                    type="date"
                                    value={data.corrective.when}
                                    onChange={(e) =>
                                        updateCorrective("when", e.target.value)
                                    }
                                />
                                {errors["corrective.when"] && (
                                    <p className="qdn-field-error">{errors["corrective.when"]}</p>
                                )}
                            </div>
                            <div className="qdn-field">
                                <label htmlFor="corrective_status">
                                    Status *
                                </label>
                                <select
                                    id="corrective_status"
                                    value={data.corrective.status}
                                    onChange={(e) =>
                                        updateCorrective(
                                            "status",
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">--</option>
                                    <option value="open">Open</option>
                                    <option value="done">Done</option>
                                </select>
                                {errors["corrective.status"] && (
                                    <p className="qdn-field-error">{errors["corrective.status"]}</p>
                                )}
                            </div>
                            <p className="qdn-field-hint qdn-field-wide">
                                Every Corrective Action field is required. N/A is not accepted.
                            </p>
                        </div>
                    </TimelineItem>
                </Timeline>

                {!canSubmit && (
                    <p className="qdn-restricted-notice">
                        Only a Supervisor, Section Head, Engineer or Manager of the
                        Issued To department, or the Issued To employee's approver, can submit CAPA. You can still fill this out, but submitting
                        requires someone at that level to sign in and click
                        Submit.
                        {submitBlockedReason && <><br />{submitBlockedReason}</>}
                    </p>
                )}

                <div className="qdn-dashboard-section">
                    <button
                        type="submit"
                        className="qdn-btn"
                        disabled={processing || !canSubmit || !!submitHint}
                    >
                        Submit
                    </button>
                    {submitHint && canSubmit && (
                        <p className="qdn-field-hint">{submitHint}</p>
                    )}
                    {Object.keys(errors)
                        .filter((k) => k.startsWith("correction"))
                        .map((k) => (
                            <p key={k} className="qdn-field-error">{errors[k]}</p>
                        ))}
                </div>
            </form>
        </div>
    );
}
