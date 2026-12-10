import { Head, Link } from "@inertiajs/react";
import { CheckCircle2, Clock, Users } from "lucide-react";
import BackLink from "@/Components/BackLink";
import { ClassificationBadge } from "@/Components/Badges";
import { ListToolbar, SortableTh, emptyMessage, useClientList } from "@/Components/ListControls";

const splitDepartments = (q) =>
    String(q.issued_department ?? "")
        .split(",")
        .map((s) => s.trim())
        .filter(Boolean);

// Approvals given so far (sorts the Approvals column; fewest first = furthest to go).
const approvedCount = (q) => Object.values(q.approvals ?? {}).filter((a) => a.approved).length;

// "My approval" filter: only meaningful for rows where I approve (q.my_key).
const myApproval = (q) =>
    !q.my_key ? "not_mine" : q.approvals?.[q.my_key]?.approved ? "done" : "waiting";

/**
 * PE / EE / QA / Production approval queue: QDNs whose Issued To departments all submitted RCA and CAPA, and now
 * need one approval each from Process Engineering, Equipment Engineering
 * and QA. Props (QdnCrossApprovalController@index): qdns, myDepartmentKey,
 * departments. Search, filters and sortable headings: Components/ListControls.
 */
export function ApprovalChips({ approvals }) {
    return (
        <div className="qdn-cross-chips">
            {Object.entries(approvals).map(([key, a]) => (
                <span
                    key={key}
                    className={`qdn-cross-chip ${a.approved ? "is-approved" : "is-pending"}`}
                    title={a.approved ? `Approved by ${a.approved_by} on ${a.approved_at}` : "Pending"}
                >
                    {a.approved ? <CheckCircle2 size={13} /> : <Clock size={13} />}
                    {a.label}
                </span>
            ))}
        </div>
    );
}

export default function CrossApprovalIndex({ qdns, myDepartmentKey, myIssuingDepartment, departments }) {
    const myLabel = myDepartmentKey ? departments[myDepartmentKey] : null;
    const list = useClientList(qdns, {
        searchKeys: [
            "qdn_no", "lot_id", "customer_name", "device_name", "classification", "issued_department",
            // approval chips: department names, and who approved
            (q) => Object.values(q.approvals ?? {}).map((a) => `${a.label} ${a.approved_by ?? ""}`),
        ],
        filters: [
            { key: "classification", label: "Classification" },
            { key: "issued_department", label: "Issued Department", value: splitDepartments },
            { key: "customer_name", label: "Customer" },
            {
                key: "my_approval",
                label: "My Approval",
                value: myApproval,
                options: [
                    { value: "waiting", label: "Waiting for my approval" },
                    { value: "done", label: "Already approved" },
                    { value: "not_mine", label: "Not mine to approve" },
                ],
            },
        ],
        dateKey: "created_at",
        dateLabel: "Submitted",
        defaultSort: { field: "created_at", direction: "asc" }, // oldest waiting first
        storageKey: "cross-approval",
        sortValue: (q, field) => (field === "approvals" ? approvedCount(q) : q[field]),
    });
    const th = (field, label) => <SortableTh field={field} label={label} sort={list.sort} onSort={list.sortBy} />;

    return (
        <div className="qdn-page">
            <Head title="PE / EE / QA / Production Approval" />
            <BackLink href="/qdn/dashboard" label="Back to QDN Dashboard" />
            <h1>PE / EE / QA / Production Approval</h1>
            <p className="qdn-page-subtitle">
                Once every Issued To department has submitted RCA and CAPA, one Supervisor, Section Head, Engineer or Manager from each of Process
                Engineering, Equipment Engineering, QA and Production approves. The first approver in each
                department counts for that department. For Customer: Others QDNs, the department that
                raised the QDN (Issuing Dept) must also approve.
                {myLabel
                    ? ` You approve for ${myLabel}.`
                    : myIssuingDepartment
                      ? ` You approve for ${myIssuingDepartment} on Customer: Others QDNs it raised.`
                      : " You can view this queue but not approve."}
            </p>

            <ListToolbar list={list} noun="QDN" searchPlaceholder="QDN No, lot ID, customer, device, department…" />

            <div className="qdn-table-scroll">
                <table className="qdn-table">
                    <thead>
                        <tr>
                            {th("qdn_no", "QDN No")}
                            {th("lot_id", "Lot ID")}
                            {th("issued_department", "Issued Department")}
                            {th("classification", "Classification")}
                            {th("approvals", "Approvals")}
                            {th("created_at", "Submitted")}
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        {list.rows.length === 0 ? (
                            <tr>
                                <td colSpan={7} className="qdn-empty">{emptyMessage(list, "No QDNs waiting for PE / EE / QA / Production approval.")}</td>
                            </tr>
                        ) : (
                            list.rows.map((q) => {
                                const mineDone = q.my_key && q.approvals[q.my_key]?.approved;
                                return (
                                    <tr key={q.id}>
                                        <td><strong>{q.qdn_no}</strong></td>
                                        <td>{q.lot_id || "—"}</td>
                                        <td>{q.issued_department ?? "—"}</td>
                                        <td><ClassificationBadge classification={q.classification} /></td>
                                        <td><ApprovalChips approvals={q.approvals} /></td>
                                        <td>{q.created_at ? new Date(q.created_at).toLocaleString() : "—"}</td>
                                        <td>
                                            <Link href={`/qdn/cross-approval/${q.id}`} className="qdn-icon-link" title="Open">
                                                <Users size={16} />
                                                <span style={{ marginLeft: 6 }}>
                                                    {q.my_key && !mineDone ? "Approve" : "View"}
                                                </span>
                                            </Link>
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
