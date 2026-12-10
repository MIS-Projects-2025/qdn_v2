import { useEffect, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import { Pencil } from "lucide-react";
import RichTextEditor from "@/Components/RichTextEditor";

/**
 * "Details of Non-Conformity / Failure Mode" with an Edit button while the
 * QDN is open (any status except Closed / Invalid / Invalid Disposition).
 * Whether you may edit (anyone signed in, QDN open) comes from
 * GET /qdn/{id}/details-edit (QdnDetailsController@show), so every QDN view
 * that uses QdnDetailCard / QdnIssuanceFields gets it without extra props.
 * Saving posts to /qdn/{id}/details and reloads the page, so the new text
 * shows wherever it appears. Each save is kept in an edit history.
 * If the permission check fails, a greyed-out Edit says why (hover or click).
 *
 * `heading`: the label or <h3> to show next to the Edit button.
 */
export default function QdnDetailsEditable({ qdn, heading }) {
    const [info, setInfo] = useState(null);
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState(qdn.details ?? "");
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState(null);
    const [showHistory, setShowHistory] = useState(false);
    const [showReason, setShowReason] = useState(false);

    const load = () => {
        let url;
        try {
            url = route("qdn.details.show", qdn.id);
        } catch {
            // Route list in the page is out of date (route cache / old build).
            setInfo({
                can_edit: false,
                open: true,
                reason: "Editing isn't set up yet on this server: run php artisan optimize:clear and npm run build, then reload.",
                history: [],
            });
            return;
        }
        axios
            .get(url)
            .then((r) => setInfo(r.data ?? null))
            .catch((e) =>
                setInfo({
                    can_edit: false,
                    open: true,
                    reason: `Couldn't check whether you can edit (error ${e?.response?.status ?? "network"}). Reload the page; if it keeps happening, run php artisan optimize:clear.`,
                    history: [],
                }),
            );
    };

    useEffect(() => {
        if (qdn?.id) load();
        // Status changes (e.g. QDN closed) should re-check permission.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [qdn?.id, qdn?.status, qdn?.details]);

    const startEdit = () => {
        setDraft(qdn.details ?? "");
        setError(null);
        setEditing(true);
    };

    const save = () => {
        setSaving(true);
        setError(null);
        router.post(
            route("qdn.details.update", qdn.id),
            { details: draft },
            {
                preserveScroll: true,
                // Keep anything typed elsewhere on the page (e.g. a Containment form).
                preserveState: true,
                onSuccess: () => setEditing(false),
                onError: (errs) =>
                    setError(errs.details ?? Object.values(errs)[0] ?? "Could not save."),
                onFinish: () => setSaving(false),
            },
        );
    };

    const history = info?.history ?? [];
    const last = history[0];

    return (
        <>
            <div style={{ display: "flex", alignItems: "center", gap: 12, flexWrap: "wrap" }}>
                {heading}
                {info?.can_edit && !editing && (
                    <button
                        type="button"
                        className="qdn-btn"
                        style={{ padding: "4px 12px", fontSize: "0.85rem", display: "inline-flex", alignItems: "center", gap: 6 }}
                        onClick={startEdit}
                    >
                        <Pencil size={14} /> Edit
                    </button>
                )}
                {/* Open QDN you can't edit: greyed-out Edit that says why, like the dashboard's grey pencil. */}
                {info && !info.can_edit && info.open !== false && (
                    <button
                        type="button"
                        className="qdn-btn"
                        aria-disabled="true"
                        title={`Can't edit: ${info.reason ?? ""}`}
                        style={{ padding: "4px 12px", fontSize: "0.85rem", display: "inline-flex", alignItems: "center", gap: 6, opacity: 0.45, cursor: "not-allowed" }}
                        onClick={() => setShowReason((v) => !v)}
                    >
                        <Pencil size={14} /> Edit
                    </button>
                )}
            </div>
            {showReason && info && !info.can_edit && (
                <p className="qdn-hint" style={{ marginTop: 4 }}>{info.reason}</p>
            )}

            {editing ? (
                <div>
                    <RichTextEditor value={draft} onChange={setDraft} error={error} />
                    {error && <div className="qdn-field-error">{error}</div>}
                    <div style={{ display: "flex", gap: 8, marginTop: 8 }}>
                        <button type="button" className="qdn-btn" onClick={save} disabled={saving}>
                            {saving ? "Saving..." : "Save"}
                        </button>
                        <button
                            type="button"
                            className="qdn-btn qdn-btn-secondary"
                            onClick={() => setEditing(false)}
                            disabled={saving}
                        >
                            Cancel
                        </button>
                    </div>
                </div>
            ) : (
                <div
                    className="qdn-rte-content qdn-readonly-html"
                    dangerouslySetInnerHTML={{ __html: qdn.details ?? "" }}
                />
            )}

            {last && (
                <p className="qdn-hint" style={{ marginTop: 6 }}>
                    Edited {history.length === 1 ? "once" : `${history.length} times`}, last by{" "}
                    {last.edited_by ?? "unknown"} on {new Date(last.created_at).toLocaleString()}.{" "}
                    <button
                        type="button"
                        onClick={() => setShowHistory((v) => !v)}
                        style={{ background: "none", border: "none", padding: 0, color: "#1d4ed8", cursor: "pointer", textDecoration: "underline" }}
                    >
                        {showHistory ? "Hide history" : "View history"}
                    </button>
                </p>
            )}

            {showHistory && history.length > 0 && (
                <ol style={{ listStyle: "none", padding: 0, margin: "8px 0 0" }}>
                    {history.map((h) => (
                        <li key={h.id} style={{ borderLeft: "3px solid #cbd5e1", padding: "4px 0 8px 12px", marginBottom: 8 }}>
                            <div className="qdn-hint">
                                {h.edited_by ?? "unknown"}, {new Date(h.created_at).toLocaleString()}. Before:
                            </div>
                            <div
                                className="qdn-rte-content qdn-readonly-html"
                                dangerouslySetInnerHTML={{ __html: h.old_details ?? "" }}
                            />
                        </li>
                    ))}
                </ol>
            )}
        </>
    );
}
