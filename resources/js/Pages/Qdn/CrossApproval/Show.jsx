import { useState } from "react";
import { Head, router } from "@inertiajs/react";
import { AlertTriangle, CheckCircle2, Clock, XCircle } from "lucide-react";
import QdnDetailCard from "@/Components/QdnDetailCard";
import BackLink from "@/Components/BackLink";

/**
 * One QDN's PE / EE / QA / Production approval. Shows each department's status; the
 * first Supervisor / Section Head / Engineer / Manager of a department to approve
 * counts, and the card then shows who approved and when.
 * A department that hasn't approved yet can Disapprove instead (reason
 * required): the QDN goes back to the Issued To department for RCA
 * (QdnCrossApprovalController@disapprove).
 * Props (QdnCrossApprovalController@show): qdn, approvals, myDepartmentKey, canApprove
 */
export default function CrossApprovalShow({
    qdn,
    approvals,
    myDepartmentKey,
    canApprove,
    canDisapprove,
    viewer,
}) {
    const [remarks, setRemarks] = useState("");
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState(null);
    const mine = myDepartmentKey ? approvals[myDepartmentKey] : null;
    const [disapproving, setDisapproving] = useState(false);
    const [reason, setReason] = useState("");
    const [reasonError, setReasonError] = useState(null);

    function disapprove(e) {
        e.preventDefault();
        if (!reason.trim()) {
            setReasonError("Please enter the reason for disapproving.");
            return;
        }
        setProcessing(true);
        setReasonError(null);
        router.post(
            `/qdn/cross-approval/${qdn.id}/disapprove`,
            { remarks: reason },
            {
                onError: (errs) =>
                    setReasonError(errs.remarks || "Something went wrong."),
                onFinish: () => setProcessing(false),
            },
        );
    }

    function approve(e) {
        e.preventDefault();
        setProcessing(true);
        setError(null);
        router.post(
            `/qdn/cross-approval/${qdn.id}`,
            { remarks },
            {
                onError: (errs) =>
                    setError(errs.remarks || "Something went wrong."),
                onFinish: () => setProcessing(false),
            },
        );
    }

    return (
        <div className="qdn-page">
            <Head
                title={`PE / EE / QA / Production Approval — ${qdn.qdn_no}`}
            />
            <BackLink
                href="/qdn/cross-approval"
                label="Back to PE / EE / QA / Production Approval"
            />
            <h1>PE / EE / QA / Production Approval — {qdn.qdn_no}</h1>

            <div className="qdn-cross-grid">
                {Object.entries(approvals).map(([key, a]) => (
                    <div
                        key={key}
                        className={`qdn-cross-card ${a.approved ? "is-approved" : "is-pending"}`}
                        // Your department, still to approve: warning colors.
                        style={
                            key === myDepartmentKey && !a.approved
                                ? {
                                      background: "#fef3c7",
                                      borderColor: "#f59e0b",
                                      color: "#92400e",
                                  }
                                : undefined
                        }
                    >
                        <div className="qdn-cross-card-head">
                            {a.approved ? (
                                <CheckCircle2 size={18} />
                            ) : key === myDepartmentKey ? (
                                <AlertTriangle size={18} />
                            ) : (
                                <Clock size={18} />
                            )}
                            <strong>{a.label}</strong>
                        </div>
                        {a.approved ? (
                            <>
                                <div className="qdn-cross-status">Approved</div>
                                <div className="qdn-cross-meta">
                                    {a.approved_by}
                                    {a.approved_by_title
                                        ? `, ${a.approved_by_title}`
                                        : ""}
                                </div>
                                <div className="qdn-cross-meta">
                                    {a.approved_at}
                                </div>
                                {a.remarks && (
                                    <div className="qdn-cross-remarks">
                                        “{a.remarks}”
                                    </div>
                                )}
                            </>
                        ) : (
                            <div className="qdn-cross-status">
                                Waiting for approval
                            </div>
                        )}
                    </div>
                ))}
            </div>

            <QdnDetailCard qdn={qdn} />

            <form onSubmit={approve} className="qdn-dashboard-section">
                <h2>Your approval</h2>

                {!myDepartmentKey && (
                    <p className="qdn-restricted-notice">
                        Only a Supervisor, Section Head, Engineer or Manager of
                        Process Engineering, Equipment Engineering, QA,
                        Production (or, for Customer: Others, the issuing
                        department) can approve. You can view this QDN.
                        <br />
                        Signed in as: {viewer?.department || "no department"}
                        {" / "}
                        {viewer?.titles?.length
                            ? viewer.titles.join(", ")
                            : "no job title"}
                    </p>
                )}
                {mine?.approved && (
                    <p className="qdn-restricted-notice">
                        {mine.label} already approved this QDN (
                        {mine.approved_by}, {mine.approved_at}). No further
                        approval is needed from your department.
                    </p>
                )}

                {canApprove && (
                    <>
                        <div className="qdn-field qdn-field-wide">
                            <label htmlFor="remarks">Remarks (optional)</label>
                            <textarea
                                id="remarks"
                                rows={3}
                                value={remarks}
                                onChange={(e) => setRemarks(e.target.value)}
                            />
                        </div>
                        {error && <p className="qdn-field-error">{error}</p>}
                        <div
                            style={{
                                display: "flex",
                                gap: 8,
                                flexWrap: "wrap",
                            }}
                        >
                            <button
                                type="submit"
                                className="qdn-btn"
                                disabled={processing || disapproving}
                            >
                                Approve for {mine?.label}
                            </button>
                            {canDisapprove && !disapproving && (
                                <button
                                    type="button"
                                    className="qdn-btn"
                                    style={{
                                        background: "#dc2626",
                                        borderColor: "#dc2626",
                                        color: "#fff",
                                    }}
                                    disabled={processing}
                                    onClick={() => setDisapproving(true)}
                                >
                                    <XCircle
                                        size={16}
                                        style={{
                                            verticalAlign: "text-bottom",
                                            marginRight: 4,
                                        }}
                                    />
                                    Disapprove
                                </button>
                            )}
                        </div>
                    </>
                )}
            </form>

            {canDisapprove && disapproving && (
                <form
                    onSubmit={disapprove}
                    className="qdn-dashboard-section"
                    style={{ borderColor: "#fca5a5", background: "#fef2f2" }}
                >
                    <h2>Disapprove</h2>
                    <p>
                        This returns QDN {qdn.qdn_no} to{" "}
                        {qdn.issued_department || "the Issued To department"}{" "}
                        for RCA. After they resubmit RCA and CAPA, it goes
                        through Dept Approval and PE / EE / QA / Production
                        approval again.
                    </p>
                    <div className="qdn-field qdn-field-wide">
                        <label htmlFor="disapprove-reason">
                            Reason for disapproving (required)
                        </label>
                        <textarea
                            id="disapprove-reason"
                            rows={3}
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                            autoFocus
                        />
                    </div>
                    {reasonError && (
                        <p className="qdn-field-error">{reasonError}</p>
                    )}
                    <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                        <button
                            type="submit"
                            className="qdn-btn"
                            style={{
                                background: "#dc2626",
                                borderColor: "#dc2626",
                                color: "#fff",
                            }}
                            disabled={processing}
                        >
                            Disapprove and return to RCA
                        </button>
                        <button
                            type="button"
                            className="qdn-btn qdn-btn-secondary"
                            disabled={processing}
                            onClick={() => {
                                setDisapproving(false);
                                setReasonError(null);
                            }}
                        >
                            Cancel
                        </button>
                    </div>
                </form>
            )}
        </div>
    );
}
