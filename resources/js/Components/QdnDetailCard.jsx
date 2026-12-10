import {
    AlertTriangle,
    ArrowUpRight,
    CheckCircle2,
    CheckSquare,
    Clock,
    RotateCcw,
    Settings,
    ShieldCheck,
    Stamp,
    Wrench,
} from "lucide-react";
import StatusRoadmap from "@/Components/StatusRoadmap";
import QdnPhotos from "@/Components/QdnPhotos";
import IssuedToProductionLine from "@/Components/IssuedToProductionLine";
import QdnIssuanceFields, { QdnValidationFields, isOthersQdn } from "@/Components/QdnIssuanceFields";
import { Timeline, TimelineItem } from "@/Components/Timeline";
import QdnDetailsEditable from "@/Components/QdnDetailsEditable";

/**
 * Read-only "everything about this QDN" card -- the base fields from
 * Create QDN, plus whichever of PE Validation / Containment / RCA / CAPA /
 * PE-EE-QA-Production Approval / QA Verification has been recorded so far.
 *
 * A QDN can be issued to several departments (qdn.issued_departments). RCA
 * and CAPA are shown per department. Containment is its own section right
 * after PE Validation. Dept Approval only appears on older QDNs that went
 * through that (now removed) step.
 * Shared by every workflow stage's Show page (Qdn/Rca/Show,
 * Qdn/Containment/Show, Qdn/Capa/Show,
 * Qdn/QaVerification/Show) and Qdn/Records/Show, so the full record only
 * has to be laid out once.
 *
 * `qdn` may or may not have `validation` loaded (QdnController@recordShow
 * loads it; the per-stage controllers don't, since they only need the
 * base + in-progress workflow fields).
 *
 * `showAll` (Qdn/Records/Show): render Containment, RCA, CAPA, PE / EE / QA /
 * Production Approval and QA Verification even before they happen, marked
 * "Not submitted yet" / "Pending", so the record view always lists every
 * stage. The PE / EE / QA / Production section needs
 * qdn.cross_approval_summary (QdnController@recordShow) and
 * qdn.cross_approvals for earlier rounds.
 */
export default function QdnDetailCard({ qdn, formLayout = false, showAll = false }) {
    const depts = departmentsOf(qdn);
    const anyRca = depts.some((d) => d.rca_causes.length > 0 || d.rca_submitted_at);
    const anyCapa = depts.some(
        (d) => d.capa_corrections.length > 0 || !!d.capa_corrective_what || !!d.capa_submitted_at,
    );
    const hasContainment =
        !!qdn.containment_answer || (qdn.capa_containment_lots?.length ?? 0) > 0;
    const returns = qdn.capa_returns ?? [];

    return (
        <>
            <StatusRoadmap status={qdn.status} />

            {formLayout ? (
                <section className="qdn-readonly-summary qdn-issuance-form">
                    <h2>Details of Issuance</h2>
                    <QdnIssuanceFields qdn={qdn} showIssuedDepartment />
                </section>
            ) : (
                <>
                <section className="qdn-readonly-summary">
                    <h2>Details of Issuance</h2>
                    <dl>
                        <dt>QDN No</dt>
                        <dd>{qdn.qdn_no}</dd>
                        <dt>Status</dt>
                        <dd>{qdn.status_label ?? qdn.status}</dd>
                        <dt>Customer</dt>
                        <dd>{qdn.customer_name}</dd>
                        <dt>Lot ID</dt>
                        <dd>{qdn.lot_id}</dd>
                        <dt>Lot Qty</dt>
                        <dd>{qdn.lot_qty}</dd>
                        <dt>Device Name</dt>
                        <dd>{qdn.device_name}</dd>
                        <dt>Package Type</dt>
                        <dd>{qdn.package_name}</dd>
                        <dt>Machine No</dt>
                        <dd>{qdn.machine_num}</dd>
                        <dt>Detection Area</dt>
                        <dd>{qdn.detection_area}</dd>
                        <dt>Date &amp; Time of Detection</dt>
                        <dd>
                            {qdn.detected_at
                                ? new Date(qdn.detected_at).toLocaleString()
                                : "—"}
                        </dd>
                        <dt>Type of Non-Conformity / Failure Mode</dt>
                        <dd>{qdn.nonconformity_name}</dd>
                        <dt>Classification</dt>
                        <dd>{qdn.classification}</dd>
                        <dt>Issued By</dt>
                        <dd>{qdn.issued_by}</dd>
                        {qdn.issuing_department && (
                            <>
                                <dt>Issuing Department</dt>
                                <dd>{qdn.issuing_department}</dd>
                            </>
                        )}
                        <dt>Issued Department</dt>
                        <dd>{issuedDepartmentNames(qdn) || "—"}</dd>
                        <IssuedToProductionLine qdnId={qdn.id} qdn={qdn} />
                    </dl>

                    <QdnDetailsEditable
                        qdn={qdn}
                        heading={<h3>Details of Non-Conformity / Failure Mode</h3>}
                    />
                </section>

                <QdnPhotos qdnId={qdn.id} />
                </>
            )}

            {(qdn.validation || qdn.pe_disposition || qdn.issued_departments?.length > 0) && (
                <section className="qdn-readonly-summary qdn-issuance-form">
                    <h2>{isOthersQdn(qdn) ? "Issued To" : "PE Validation"}</h2>
                    <QdnValidationFields qdn={qdn} />
                </section>
            )}

            {(hasContainment || (showAll && qdn.status !== "pending_pe")) && (
                <ContainmentSection qdn={qdn} />
            )}

            {(anyRca || showAll) && (
                <section className="qdn-readonly-summary">
                    <h2>Root Cause Analysis (RCA)</h2>
                    {depts.length === 0 && <PendingNote>RCA not submitted yet.</PendingNote>}
                    {depts.map((d) => (
                        <div key={d.id} className="qdn-dept-block">
                            {(depts.length > 1 || d.department) && (
                                <h3>{deptHeading(d)}</h3>
                            )}
                            <dl>
                                <dt>Submitted By</dt>
                                <dd>{d.rca_submitted_by ?? "—"}</dd>
                                <dt>Submitted At</dt>
                                <dd>
                                    {d.rca_submitted_at
                                        ? new Date(d.rca_submitted_at).toLocaleString()
                                        : "Not submitted yet"}
                                </dd>
                            </dl>
                            {d.rca_causes.length > 0 && (
                                <Timeline>
                                    <TimelineItem icon={AlertTriangle} title="Root Cause of Event">
                                        <RcaCauseTable rows={d.rca_causes} type="event" />
                                    </TimelineItem>
                                    <TimelineItem icon={ArrowUpRight} title="Root Cause of Escape">
                                        <RcaCauseTable rows={d.rca_causes} type="escape" />
                                    </TimelineItem>
                                    <TimelineItem icon={Settings} title="System Cause">
                                        <RcaCauseTable rows={d.rca_causes} type="system" />
                                    </TimelineItem>
                                </Timeline>
                            )}
                        </div>
                    ))}
                </section>
            )}

            {(anyCapa || showAll) && (
                <section className="qdn-readonly-summary">
                    <h2>Corrective &amp; Preventive Action (CAPA)</h2>
                    {depts.length === 0 && <PendingNote>CAPA not submitted yet.</PendingNote>}
                    <dl>
                        <dt>Current Round</dt>
                        <dd>{qdn.capa_round ?? 1}</dd>
                    </dl>

                    {qdn.capa_details && (
                        <>
                            <h3>CAPA Details</h3>
                            <div
                                className="qdn-rte-content qdn-readonly-html"
                                dangerouslySetInnerHTML={{ __html: qdn.capa_details }}
                            />
                        </>
                    )}

                    {depts.map((d) => (
                        <div key={d.id} className="qdn-dept-block">
                            {(depts.length > 1 || d.department) && (
                                <h3>{deptHeading(d)}</h3>
                            )}
                            <dl>
                                <dt>Submitted By</dt>
                                <dd>{d.capa_submitted_by ?? "—"}</dd>
                                <dt>Submitted At</dt>
                                <dd>
                                    {d.capa_submitted_at
                                        ? new Date(d.capa_submitted_at).toLocaleString()
                                        : "Not submitted yet"}
                                </dd>
                                <dt>Correction Action</dt>
                                <dd>{d.capa_correction_checked ? "Yes" : "No"}</dd>
                            </dl>

                            {/* Every round this department submitted, newest first. */}
                            <CapaRoundHistory
                                containmentLots={[]}
                                corrections={d.capa_corrections}
                                returns={[]}
                            />

                            <Timeline>
                                <TimelineItem icon={CheckSquare} title="Corrective Action (current)">
                                    <dl>
                                        <dt>What</dt>
                                        <dd style={{ whiteSpace: "pre-line" }}>{d.capa_corrective_what || "—"}</dd>
                                        <dt>Responsible</dt>
                                        <dd>{d.capa_corrective_responsible_name ?? "—"}</dd>
                                        <dt>When</dt>
                                        <dd>
                                            {d.capa_corrective_when
                                                ? new Date(d.capa_corrective_when).toLocaleDateString()
                                                : "—"}
                                        </dd>
                                        <dt>Status</dt>
                                        <dd>{d.capa_corrective_status ?? "—"}</dd>
                                    </dl>
                                </TimelineItem>
                            </Timeline>
                        </div>
                    ))}

                    <ReturnNotes returns={returns} />
                </section>
            )}

            {/* Dept Approval was removed from the workflow; older QDNs that
                went through it still show the decision. */}
            {qdn.capa_approval_status && (
                <section className="qdn-readonly-summary">
                    <h2>
                        <Stamp
                            size={18}
                            style={{
                                verticalAlign: "text-bottom",
                                marginRight: 6,
                            }}
                        />
                        Dept Approval (before this step was removed)
                    </h2>
                    <dl>
                        <dt>Decision</dt>
                        <dd>
                            {qdn.capa_approval_status === "correct"
                                ? "Correct"
                                : "Wrong (returned for update)"}
                        </dd>
                        <dt>By</dt>
                        <dd>{qdn.capa_approved_by ?? "—"}</dd>
                        <dt>At</dt>
                        <dd>
                            {qdn.capa_approved_at
                                ? new Date(qdn.capa_approved_at).toLocaleString()
                                : "—"}
                        </dd>
                        <dt>Remarks</dt>
                        <dd>{qdn.capa_approval_remarks || "—"}</dd>
                    </dl>
                </section>
            )}

            {showAll && qdn.cross_approval_summary && (
                <CrossApprovalSection
                    summary={qdn.cross_approval_summary}
                    history={qdn.cross_approvals ?? []}
                    round={qdn.capa_round ?? 1}
                />
            )}

            {(qdn.qa_capa_implemented || showAll) && (
                <section className="qdn-readonly-summary">
                    <h2>QA Verification</h2>
                    <dl>
                        <dt>Corrective Action Implemented?</dt>
                        <dd>
                            {!qdn.qa_capa_implemented
                                ? "Pending"
                                : qdn.qa_capa_implemented === "yes"
                                  ? "Yes"
                                  : "No (returned for CAPA rework)"}
                        </dd>
                        <dt>Verification of Effectiveness / Remarks</dt>
                        <dd>{qdn.qa_verification_remarks || "—"}</dd>
                        <dt>By</dt>
                        <dd>{qdn.qa_verified_by ?? "—"}</dd>
                        <dt>At</dt>
                        <dd>
                            {qdn.qa_verified_at
                                ? new Date(qdn.qa_verified_at).toLocaleString()
                                : "—"}
                        </dd>
                    </dl>
                </section>
            )}
        </>
    );
}

/** "Production, Equipment Engineering" -- every Issued To department. */
export function issuedDepartmentNames(qdn) {
    const names = [...new Set((qdn.issued_departments ?? []).map((d) => d.department).filter(Boolean))];
    return names.length ? names.join(", ") : qdn.issued_department ?? "";
}

function deptHeading(d) {
    return `${d.department ?? "Issued To department"}${d.issued_to_name ? ` — ${d.issued_to_name}` : ""}`;
}

/**
 * The QDN's Issued To departments with their RCA cause rows and CAPA
 * correction rows attached. Falls back to one department built from the
 * QDN's own columns for records that have no qdn_issued_departments rows.
 */
function departmentsOf(qdn) {
    const causes = qdn.rca_causes ?? [];
    const corrections = qdn.capa_corrections ?? [];
    const rows = qdn.issued_departments ?? [];

    if (rows.length > 0) {
        return rows.map((d) => ({
            ...d,
            rca_causes: d.rca_causes ?? causes.filter((c) => c.qdn_issued_department_id === d.id),
            capa_corrections: d.capa_corrections ?? corrections.filter((c) => c.qdn_issued_department_id === d.id),
        }));
    }

    if (!(causes.length || corrections.length || qdn.rca_submitted_at || qdn.capa_submitted_at || qdn.capa_corrective_what)) {
        return [];
    }

    return [
        {
            id: "legacy",
            department: qdn.issued_department,
            issued_to_name: qdn.validation?.issued_to_name,
            rca_causes: causes,
            rca_submitted_by: qdn.rca_submitted_by,
            rca_submitted_at: qdn.rca_submitted_at,
            capa_corrections: corrections,
            capa_correction_checked: qdn.capa_correction_checked,
            capa_corrective_what: qdn.capa_corrective_what,
            capa_corrective_responsible_name: qdn.capa_corrective_responsible_name,
            capa_corrective_when: qdn.capa_corrective_when,
            capa_corrective_status: qdn.capa_corrective_status,
            capa_submitted_by: qdn.capa_submitted_by,
            capa_submitted_at: qdn.capa_submitted_at,
        },
    ];
}

/**
 * Containment -- answered once, right after PE Validation: Yes (lots) or
 * No (remarks). Older QDNs recorded containment lots inside CAPA; those
 * lots are shown here too.
 */
function ContainmentSection({ qdn }) {
    const lots = qdn.capa_containment_lots ?? [];
    const answer = qdn.containment_answer;

    return (
        <section className="qdn-readonly-summary">
            <h2>
                <ShieldCheck size={18} style={{ verticalAlign: "text-bottom", marginRight: 6 }} />
                Containment
            </h2>
            {!answer && lots.length === 0 && <PendingNote>Containment not submitted yet.</PendingNote>}
            {(answer || lots.length > 0) && (
                <dl>
                    <dt>Containment needed?</dt>
                    <dd>
                        {answer === "yes"
                            ? "Yes"
                            : answer === "no"
                              ? "No"
                              : "Yes (recorded with CAPA, before Containment became its own step)"}
                    </dd>
                    {answer && (
                        <>
                            <dt>By</dt>
                            <dd>{qdn.containment_submitted_by ?? "—"}</dd>
                            <dt>At</dt>
                            <dd>
                                {qdn.containment_submitted_at
                                    ? new Date(qdn.containment_submitted_at).toLocaleString()
                                    : "—"}
                            </dd>
                        </>
                    )}
                    {answer === "no" && (
                        <>
                            <dt>Remarks</dt>
                            <dd style={{ whiteSpace: "pre-line" }}>{qdn.containment_remarks || "—"}</dd>
                        </>
                    )}
                </dl>
            )}
            {lots.length > 0 && <ContainmentLotsTable lots={lots} />}
        </section>
    );
}

function ContainmentLotsTable({ lots }) {
    return (
        <table className="qdn-table">
            <thead>
                <tr>
                    <th>Date Processed</th>
                    <th>Lot ID</th>
                    <th>Part Name</th>
                    <th>Qty</th>
                    <th>Inspected By</th>
                    <th>Status</th>
                    <th>Remarks</th>
                    <th>Result of Inspection</th>
                </tr>
            </thead>
            <tbody>
                {lots.map((lot) => (
                    <tr key={lot.id}>
                        <td>{lot.date_processed ? new Date(lot.date_processed).toLocaleString() : "—"}</td>
                        <td>{lot.lot_id}</td>
                        <td>{lot.part_name}</td>
                        <td>{lot.qty}</td>
                        <td>{lot.inspected_by_name ?? lot.inspected_by_employee_id}</td>
                        <td>{lot.status}</td>
                        <td dangerouslySetInnerHTML={{ __html: lot.remarks || "" }} />
                        <td>{lot.result_of_inspection}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

/** Every time the QDN was sent back (QA "No", PE/EE/QA/Production disapproval, older Dept Approval "Wrong"). */
function ReturnNotes({ returns }) {
    if (!returns.length) return null;

    return (
        <div className="qdn-capa-history">
            <h3>Returned</h3>
            {returns.map((r) => (
                <p className="qdn-capa-return-note" key={r.id}>
                    <RotateCcw size={14} style={{ verticalAlign: "text-bottom", marginRight: 4 }} />
                    Round {r.round ?? 1}: returned by <strong>{r.returned_by ?? "—"}</strong>
                    {r.stage === "qa"
                        ? " (QA Verification, CAPA reopened)"
                        : r.stage === "cross_approval"
                          ? " (PE / EE / QA / Production Disapproved, returned to RCA)"
                          : " (Dept Approval)"}
                    {r.returned_at ? ` on ${new Date(r.returned_at).toLocaleString()}` : ""}
                    {r.remarks ? `: "${r.remarks}"` : ""}
                </p>
            ))}
        </div>
    );
}

function PendingNote({ children }) {
    return (
        <p style={{ color: "#6b7280", fontStyle: "italic", margin: "0 0 12px" }}>
            {children}
        </p>
    );
}

/**
 * PE / EE / QA / Production (+ Issuing Dept for Customer: Others) approval:
 * one card per required department for the current CAPA round, then any
 * sign-offs from earlier rounds (a CAPA sent back needs fresh approvals).
 * summary comes from QdnController@recordShow, history is qdn.cross_approvals.
 */
function CrossApprovalSection({ summary, history, round }) {
    const earlier = history
        .filter((a) => (a.round ?? 1) !== round)
        .sort((a, b) => (b.round ?? 1) - (a.round ?? 1));

    return (
        <section className="qdn-readonly-summary">
            <h2>PE / EE / QA / Production Approval</h2>
            <div className="qdn-cross-grid">
                {Object.entries(summary).map(([key, a]) => (
                    <div
                        key={key}
                        className={`qdn-cross-card ${a.approved ? "is-approved" : "is-pending"}`}
                    >
                        <div className="qdn-cross-card-head">
                            {a.approved ? <CheckCircle2 size={18} /> : <Clock size={18} />}
                            <strong>{a.label}</strong>
                        </div>
                        {a.approved ? (
                            <>
                                <div className="qdn-cross-status">Approved</div>
                                <div className="qdn-cross-meta">
                                    {a.approved_by}
                                    {a.approved_by_title ? `, ${a.approved_by_title}` : ""}
                                </div>
                                <div className="qdn-cross-meta">
                                    {a.approved_at ? new Date(a.approved_at).toLocaleString() : ""}
                                </div>
                                {a.remarks && <div className="qdn-cross-remarks">“{a.remarks}”</div>}
                            </>
                        ) : (
                            <div className="qdn-cross-status">Pending</div>
                        )}
                    </div>
                ))}
            </div>

            {earlier.length > 0 && (
                <>
                    <h3>Earlier rounds</h3>
                    <table className="qdn-table">
                        <thead>
                            <tr>
                                <th>Round</th>
                                <th>Department</th>
                                <th>Approved By</th>
                                <th>Title</th>
                                <th>Approved At</th>
                                <th>Remarks</th>
                            </tr>
                        </thead>
                        <tbody>
                            {earlier.map((a) => (
                                <tr key={a.id}>
                                    <td>{a.round ?? 1}</td>
                                    <td>{a.department_name ?? a.department_key}</td>
                                    <td>{a.approved_by_name ?? "—"}</td>
                                    <td>{a.approved_by_title ?? "—"}</td>
                                    <td>
                                        {a.approved_at
                                            ? new Date(a.approved_at).toLocaleString()
                                            : "—"}
                                    </td>
                                    <td>{a.remarks || "—"}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </>
            )}
        </section>
    );
}

/**
 * Every CAPA round ever submitted for this QDN, newest first, each with
 * its Containment/Correction rows plus the return note (who sent it back
 * and why) if that round was rejected. containmentLots/corrections/
 * returns all carry a `round` number -- see QdnWorkflowController@capaStore/
 * approvalStore/qaStore and the 2026_08_25_000002 migration.
 */
function CapaRoundHistory({ containmentLots, corrections, returns }) {
    const rounds = Array.from(
        new Set([
            ...containmentLots.map((l) => l.round ?? 1),
            ...corrections.map((c) => c.round ?? 1),
        ]),
    ).sort((a, b) => b - a);

    if (rounds.length === 0) {
        return null;
    }

    return (
        <div className="qdn-capa-history">
            {rounds.map((round) => {
                const roundReturns = returns.filter((r) => r.round === round);
                const roundContainment = containmentLots.filter(
                    (l) => (l.round ?? 1) === round,
                );
                const roundCorrections = corrections.filter(
                    (c) => (c.round ?? 1) === round,
                );

                return (
                    <div className="qdn-capa-round" key={round}>
                        <h3>Round {round}</h3>

                        {roundContainment.length > 0 && (
                            <>
                                <h4>Containment Action</h4>
                                <table className="qdn-table">
                                    <thead>
                                        <tr>
                                            <th>Date Processed</th>
                                            <th>Lot ID</th>
                                            <th>Part Name</th>
                                            <th>Qty</th>
                                            <th>Inspected By</th>
                                            <th>Status</th>
                                            <th>Remarks</th>
                                            <th>Result of Inspection</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {roundContainment.map((lot) => (
                                            <tr key={lot.id}>
                                                <td>
                                                    {lot.date_processed
                                                        ? new Date(
                                                              lot.date_processed,
                                                          ).toLocaleString()
                                                        : "—"}
                                                </td>
                                                <td>{lot.lot_id}</td>
                                                <td>{lot.part_name}</td>
                                                <td>{lot.qty}</td>
                                                <td>
                                                    {lot.inspected_by_name ??
                                                        lot.inspected_by_employee_id}
                                                </td>
                                                <td>{lot.status}</td>
                                                <td
                                                    dangerouslySetInnerHTML={{
                                                        __html:
                                                            lot.remarks || "",
                                                    }}
                                                />
                                                <td>
                                                    {lot.result_of_inspection}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </>
                        )}

                        {roundCorrections.length > 0 && (
                            <>
                                <h4>Correction Action</h4>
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
                                        {roundCorrections.map((c) => (
                                            <tr key={c.id}>
                                                <td>{c.activity}</td>
                                                <td>{c.qty_in}</td>
                                                <td>{c.qty_out}</td>
                                                <td>
                                                    {c.operator_employee_name ??
                                                        c.operator_employee_id}
                                                </td>
                                                <td>
                                                    {c.supervisor_employee_name ??
                                                        c.supervisor_employee_id}
                                                </td>
                                                <td>{c.machine_num}</td>
                                                <td>
                                                    {c.work_date
                                                        ? new Date(
                                                              c.work_date,
                                                          ).toLocaleDateString()
                                                        : "—"}
                                                </td>
                                                <td
                                                    dangerouslySetInnerHTML={{
                                                        __html: c.remarks || "",
                                                    }}
                                                />
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </>
                        )}

                        {roundReturns.map((r) => (
                            <p
                                className="qdn-capa-return-note"
                                key={`${round}-${r.id}`}
                            >
                                <RotateCcw
                                    size={14}
                                    style={{
                                        verticalAlign: "text-bottom",
                                        marginRight: 4,
                                    }}
                                />
                                Returned by{" "}
                                <strong>{r.returned_by ?? "—"}</strong>
                                {r.stage === "qa"
                                    ? " (QA Verification)"
                                    : r.stage === "cross_approval"
                                    ? " (PE / EE / QA / Production Disapproved, returned to RCA)"
                                    : " (Dept Approval)"}
                                {r.returned_at
                                    ? ` on ${new Date(r.returned_at).toLocaleString()}`
                                    : ""}
                                {r.remarks ? `: "${r.remarks}"` : ""}
                            </p>
                        ))}
                    </div>
                );
            })}
        </div>
    );
}

function RcaCauseTable({ rows, type }) {
    const filtered = (rows ?? []).filter((r) => r.cause_type === type);

    return (
        <>
            {filtered.length === 0 ? (
                <p>None recorded.</p>
            ) : (
                <table className="qdn-table qdn-rca-cause-table">
                    <thead>
                        <tr>
                            <th>Select Cause</th>
                            <th>Cause</th>
                            <th>Source of Defect</th>
                            <th>Responsible</th>
                        </tr>
                    </thead>
                    <tbody>
                        {filtered.map((r) => (
                            <tr key={r.id}>
                                <td>{r.reason_root_cause_name ?? "—"}</td>
                                <td className="qdn-rca-cause-text">{r.cause ?? "—"}</td>
                                <td>{r.defect_source_name ?? "—"}</td>
                                <td>{r.responsible_employee_name ?? "—"}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            )}

            {/* "Issued To" list -- a JSON column on the row (issued_to),
                only ever non-empty on rows whose Source of Defect was
                "Man" (see App\Models\Defect::isMan() /
                QdnWorkflowController::syncRcaCauses()). */}
            {filtered
                .filter((r) => r.issued_to?.length > 0)
                .map((r) => (
                    <div key={`issued-to-${r.id}`} className="qdn-nested-table">
                        <h4>
                            Issued To — {r.defect_source_name ?? "Man"} (
                            {r.reason_root_cause_name ??
                                r.cause ??
                                `row ${r.id}`}
                            )
                        </h4>
                        <table className="qdn-table">
                            <thead>
                                <tr>
                                    <th>Emp No</th>
                                    <th>Name</th>
                                    <th>Department</th>
                                    <th>Station</th>
                                    <th>Productline</th>
                                </tr>
                            </thead>
                            <tbody>
                                {r.issued_to.map((e, i) => (
                                    <tr key={`${r.id}-${e.employee_id ?? i}`}>
                                        <td>{e.employee_id}</td>
                                        <td>{e.employee_name ?? "—"}</td>
                                        <td>{e.department ?? "—"}</td>
                                        <td>{e.station ?? "—"}</td>
                                        <td>{e.prodline ?? "—"}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ))}
        </>
    );
}
