import { useEffect, useState } from "react";
import Modal from "@/Components/Modal";

const emptyRow = () => ({ lot_id: "", quantity: "" });

/**
 * Split Lot disposition: enter the new lot ID(s) and quantity for each lot
 * split off the QDN's original lot. Opens from Qdn/Validate when PE ticks
 * "Split Lot". Rows are only handed back through onSave; Cancel / ✕ / Esc
 * leaves whatever was saved before untouched.
 *
 * Props: show, originalLotId, originalQty, initialRows, onSave(rows), onCancel
 */
export default function SplitLotModal({
    show,
    originalLotId,
    originalQty,
    initialRows = [],
    onSave,
    onCancel,
}) {
    const [rows, setRows] = useState([emptyRow()]);
    const [error, setError] = useState("");

    // Start from the saved rows each time the modal opens.
    useEffect(() => {
        if (show) {
            setRows(
                initialRows.length > 0
                    ? initialRows.map((r) => ({ ...r }))
                    : [emptyRow()],
            );
            setError("");
        }
    }, [show]);

    function updateRow(i, field, value) {
        setRows((prev) =>
            prev.map((r, idx) => (idx === i ? { ...r, [field]: value } : r)),
        );
    }

    const total = rows.reduce((sum, r) => sum + (parseInt(r.quantity, 10) || 0), 0);
    const maxQty = Number(originalQty) > 0 ? Number(originalQty) : null;

    function validate() {
        const original = (originalLotId ?? "").trim().toLowerCase();
        const seen = new Set();
        for (const [i, r] of rows.entries()) {
            const lot = r.lot_id.trim();
            const qty = Number(r.quantity);
            if (!lot) return `Row ${i + 1}: enter the new lot ID.`;
            if (original && lot.toLowerCase() === original)
                return `Row ${i + 1}: the new lot ID must be different from the original lot ID.`;
            if (seen.has(lot.toLowerCase()))
                return `Row ${i + 1}: lot ID ${lot} is entered twice.`;
            seen.add(lot.toLowerCase());
            if (!Number.isInteger(qty) || qty < 1)
                return `Row ${i + 1}: enter a whole-number quantity of at least 1.`;
        }
        if (maxQty !== null && total > maxQty)
            return `The new quantities add up to ${total}, more than the original Lot Qty of ${maxQty}.`;
        return "";
    }

    function handleSave() {
        const message = validate();
        if (message) {
            setError(message);
            return;
        }
        onSave(
            rows.map((r) => ({
                lot_id: r.lot_id.trim(),
                quantity: Number(r.quantity),
            })),
        );
    }

    return (
        <Modal
            id="split-lot-modal"
            title="Split Lot — New Lot and Quantity"
            show={show}
            onClose={onCancel}
            className="max-w-2xl"
        >
            <p className="qdn-field-hint">
                Original lot: <strong>{originalLotId || "—"}</strong>
                {maxQty !== null && (
                    <>
                        {" "}· Lot Qty <strong>{maxQty}</strong>
                    </>
                )}
            </p>

            <table className="qdn-table" style={{ marginTop: 12 }}>
                <thead>
                    <tr>
                        <th style={{ width: 40 }}>#</th>
                        <th>New Lot ID</th>
                        <th style={{ width: 160 }}>New Quantity</th>
                        <th style={{ width: 80 }}></th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r, i) => (
                        <tr key={i}>
                            <td>{i + 1}</td>
                            <td>
                                <input
                                    type="text"
                                    className="input input-bordered input-sm w-full"
                                    value={r.lot_id}
                                    maxLength={100}
                                    autoFocus={i === rows.length - 1}
                                    onChange={(e) => updateRow(i, "lot_id", e.target.value)}
                                />
                            </td>
                            <td>
                                <input
                                    type="number"
                                    min={1}
                                    step={1}
                                    className="input input-bordered input-sm w-full"
                                    value={r.quantity}
                                    onChange={(e) => updateRow(i, "quantity", e.target.value)}
                                />
                            </td>
                            <td>
                                {rows.length > 1 && (
                                    <button
                                        type="button"
                                        className="btn btn-ghost btn-xs"
                                        onClick={() =>
                                            setRows((prev) => prev.filter((_, idx) => idx !== i))
                                        }
                                    >
                                        Remove
                                    </button>
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
                <tfoot>
                    <tr>
                        <td></td>
                        <td style={{ textAlign: "right" }}>Total</td>
                        <td>
                            {total}
                            {maxQty !== null && ` / ${maxQty}`}
                        </td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>

            <button
                type="button"
                className="btn btn-sm btn-outline"
                style={{ marginTop: 8 }}
                onClick={() => setRows((prev) => [...prev, emptyRow()])}
            >
                + Add another lot
            </button>

            {error && <p className="qdn-field-error" style={{ marginTop: 8 }}>{error}</p>}

            <div className="modal-action">
                <button type="button" className="btn btn-sm" onClick={onCancel}>
                    Cancel
                </button>
                <button type="button" className="btn btn-sm btn-primary" onClick={handleSave}>
                    Save
                </button>
            </div>
        </Modal>
    );
}

/**
 * Read-only list of the saved split lots, used under the Disposition row
 * on Qdn/Validate and in QdnValidationFields.
 */
export function SplitLotList({ rows }) {
    if (!rows?.length) return null;
    return (
        <table className="qdn-table" style={{ marginTop: 8 }}>
            <thead>
                <tr>
                    <th style={{ width: 40 }}>#</th>
                    <th>New Lot ID</th>
                    <th>New Quantity</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((r, i) => (
                    <tr key={i}>
                        <td>{i + 1}</td>
                        <td>{r.lot_id}</td>
                        <td>{r.quantity}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}
