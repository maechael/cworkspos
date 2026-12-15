import React, { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import AttachBarcode from './AttachBarcode';
import MatchProduct from './MatchProduct';
import ReceiptPhotos from './ReceiptPhotos';
import ScanBox from './ScanBox';
import { baseUrl, beep, errorMessage, lookupBarcode, peso, qtyText, round2, scanQty } from '../lib';

let lineKey = 0;
const today = () => new Date().toLocaleDateString('en-CA');
const daysAgo = (n) => new Date(Date.now() - n * 86400000).toLocaleDateString('en-CA');

// An unsaved new delivery is kept in this browser, so a refresh or a brownout doesn't lose it
const DRAFT_KEY = 'receive-delivery-draft';
const blankHeader = () => ({ supplier_id: '', reference_no: '', received_at: today(), notes: '' });

function loadDraft(suppliers) {
    try {
        const draft = JSON.parse(localStorage.getItem(DRAFT_KEY));
        if (!draft?.header || !Array.isArray(draft.lines)) return null;
        const header = { ...blankHeader(), ...draft.header };
        // The supplier may have been deleted since
        if (!suppliers.some((s) => String(s.id) === String(header.supplier_id))) header.supplier_id = '';
        return { header, lines: draft.lines.map((l) => ({ ...l, key: ++lineKey })), receipt: draft.receipt ?? null };
    } catch {
        return null;
    }
}

function saveDraft(draft) {
    try {
        if (draft) localStorage.setItem(DRAFT_KEY, JSON.stringify(draft));
        else localStorage.removeItem(DRAFT_KEY);
    } catch {
        // The draft is only a convenience
    }
}

/** A receipt bills by the case or box, but stock is counted by the piece: 2 CS of 24 at ₱480 is 48 pieces at ₱20. */
const byPiece = (line) => {
    const { quantity: billed, amount, unit_price: price, pieces } = line.receipt;
    const each = Number(pieces);
    if (!(each > 0)) return { ...line, quantity: '', unit_cost: '' };
    const quantity = billed ? +(billed * each).toFixed(3) : '';
    let cost = line.product?.cost ?? '';
    if (amount !== null && quantity) cost = round2(amount / quantity);
    else if (price !== null) cost = round2(price / each);
    return { ...line, quantity, unit_cost: cost };
};

/** A line read from a receipt that still needs a person: no product, a product matched only by name, or a missing number. */
const needsCheck = (l) => l.receipt && (!l.product || l.guess || !(Number(l.quantity) > 0) || l.unit_cost === '');

// With `delivery`, the same screen edits a saved delivery: lines keep their id, and can't go below what was already sold (`used`).
export default function Receiving({ suppliers, trackExpiry = true, delivery = null, receiptReader = null }) {
    const editing = !!delivery;
    // Only a new delivery has a draft. A saved one is always edited from what is on the server.
    const [draft] = useState(() => (editing ? null : loadDraft(suppliers)));
    const [restored, setRestored] = useState(!!draft);
    const [header, setHeader] = useState(() =>
        editing
            ? { supplier_id: delivery.supplier_id, reference_no: delivery.reference_no, received_at: delivery.received_at, notes: delivery.notes }
            : draft?.header ?? blankHeader(),
    );
    const [lines, setLines] = useState(() =>
        editing ? delivery.lines.map((l) => ({ ...l, key: ++lineKey, box: null, selling_price: '' })) : draft?.lines ?? [],
    );
    const [missing, setMissing] = useState(null); // { code, qty } of a scan that isn't on file
    const [attaching, setAttaching] = useState(false);
    const [boxNote, setBoxNote] = useState(null);
    const [askExpiry, setAskExpiry] = useState(false); // the reminder about blank expiry dates is showing
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);
    const [receipt, setReceipt] = useState(draft?.receipt ?? null); // the photos read so far: { photos, count, total, supplier, dated }
    const [picking, setPicking] = useState(null); // key of the receipt line a product is being chosen for
    const scanRef = useRef();

    const started = lines.length > 0 || !!receipt || !!header.supplier_id || !!header.reference_no || !!header.notes || header.received_at !== today();
    useEffect(() => {
        if (!editing) saveDraft(started ? { header, lines, receipt } : null);
    }, [editing, started, header, lines, receipt]);

    const clearAll = () => {
        if (!confirm('Clear this delivery? Nothing in it has been saved yet.')) return;
        setHeader(blankHeader());
        setLines([]);
        setReceipt(null);
        setMissing(null);
        setAttaching(false);
        setPicking(null);
        setBoxNote(null);
        setAskExpiry(false);
        setError(null);
        setRestored(false);
    };

    const add = (product, qty) => {
        setMissing(null);
        // Scanning the items to check them against the receipt must not count them twice
        const listed = lines.find((l) => l.receipt && l.product?.id === product.id);
        if (listed) {
            beep(true);
            update(listed.key, 'guess', false);
            setBoxNote(`${product.name} is already on the list from the receipt. If a different number arrived, change its quantity.`);
            return;
        }
        setBoxNote(product.scan_pieces > 1 ? `${product.scan_label || 'Box'}: added ${qty} ${product.unit} of ${product.name}. Unit cost is per ${product.unit}.` : null);
        beep(true);
        setLines((ls) => {
            // Scanning the same item again adds to its newest line
            const last = [...ls].reverse().find((l) => l.product?.id === product.id);
            const box = product.scan_pieces > 1 ? product.scan_pieces : null;
            if (last) return ls.map((l) => (l.key === last.key ? { ...l, box: box ?? l.box, quantity: +(Number(l.quantity) + (qty ?? 1)).toFixed(3) } : l));
            return [...ls, { key: ++lineKey, product, box, quantity: qty ?? 1, unit_cost: product.cost, expiry_date: '', selling_price: '' }];
        });
    };

    const onScan = async (code, qty) => {
        try {
            const product = await lookupBarcode(code);
            add(product, scanQty(product, qty));
        } catch (err) {
            beep(false);
            setMissing({ code, qty });
        }
    };

    const attached = (product) => {
        setAttaching(false);
        add(product, scanQty(product, missing.qty));
    };

    const update = (key, field, value) => setLines((ls) => ls.map((l) => (l.key === key ? { ...l, [field]: value } : l)));

    // Fills the form in from a receipt photo. Whatever was already typed or scanned stays.
    const fillIn = (read, photos) => {
        const dated = read.date && read.date <= today() && read.date >= daysAgo(31) && header.received_at === today() && read.date !== today();
        setHeader((h) => ({
            ...h,
            supplier_id: h.supplier_id || (read.supplier_id ? String(read.supplier_id) : ''),
            reference_no: h.reference_no || read.reference_no || '',
            received_at: dated ? read.date : h.received_at,
        }));
        const added = read.lines.map(({ product, guess, expiry_date, ...line }) => byPiece({
            key: ++lineKey, product, guess, box: null, expiry_date: (trackExpiry && expiry_date) || '', selling_price: '',
            receipt: { ...line, pieces: line.pieces ?? '' },
        }));
        setLines((ls) => [...ls, ...added]);
        setReceipt((r) => ({
            photos: [...(r?.photos ?? []), ...photos],
            count: (r?.count ?? 0) + added.length,
            total: r?.total || read.total ? (r?.total ?? 0) + (read.total ?? 0) : null,
            supplier: !header.supplier_id && !read.supplier_id ? read.supplier_name : null,
            dated,
        }));
    };

    const setPieces = (key, pieces) => setLines((ls) => ls.map((l) => (l.key === key ? byPiece({ ...l, receipt: { ...l.receipt, pieces } }) : l)));

    const pick = (key, product) => {
        setPicking(null);
        setLines((ls) => ls.map((l) => {
            if (l.key !== key) return l;
            const same = l.receipt.unit && l.receipt.unit.toLowerCase() === product.unit?.toLowerCase(); // billed the way it is stocked
            const pieces = same ? 1 : l.receipt.pieces === '' && product.scan_pieces > 1 ? product.scan_pieces : l.receipt.pieces;
            const next = { ...l, product, guess: false, receipt: { ...l.receipt, pieces, bulk: l.receipt.bulk && !same } };
            return pieces !== l.receipt.pieces && !l.receipt.split ? byPiece(next) : next;
        }));
    };

    // Same item, another expiry date. One box moves down to its own line, or 1 piece if no box was scanned,
    // so the delivery's total stays the same. A line of just 1 adds another below it to fill in.
    const splitLot = (line) =>
        setLines((ls) => {
            const i = ls.findIndex((l) => l.key === line.key);
            const have = Number(line.quantity) || 0;
            const move = line.box && have > line.box ? line.box : 1;
            const copy = { ...line, id: undefined, used: 0, receipt: undefined, key: ++lineKey, quantity: move, expiry_date: '' };
            const kept = have - move >= (line.used || 0) && have > move ? { ...line, quantity: +(have - move).toFixed(3) } : { ...line };
            if (line.receipt) kept.receipt = { ...line.receipt, split: true }; // its quantity is no longer the receipt's
            return [...ls.slice(0, i), kept, copy, ...ls.slice(i + 1)];
        });

    const total = lines.reduce((s, l) => s + (Number(l.quantity) || 0) * (Number(l.unit_cost) || 0), 0);
    const toCheck = lines.filter(needsCheck);
    const guesses = lines.filter((l) => l.receipt && l.guess).length;
    const receiptGap = receipt?.total ? round2(total - receipt.total) : 0;
    const picked = lines.find((l) => l.key === picking);
    // With expiry dates switched off (POS style page) nothing asks for them
    const noExpiry = trackExpiry ? lines.filter((l) => !l.expiry_date).length : 0;

    // Not everything expires, so a blank date is allowed, but it should be on purpose
    const receive = () => {
        if (noExpiry === 0 || askExpiry) {
            save();
            return;
        }
        setAskExpiry(true);
        document.querySelector('tbody input[type=date][data-blank]')?.focus();
    };

    const save = async () => {
        setSaving(true);
        setError(null);
        try {
            const payload = {
                ...header,
                supplier_id: header.supplier_id || null,
                items: lines.map((l) => ({
                    id: l.id ?? null,
                    product_id: l.product.id,
                    quantity: l.quantity,
                    unit_cost: l.unit_cost,
                    // With dates switched off, a saved line keeps the date it already had
                    expiry_date: ((trackExpiry || l.id) && l.expiry_date) || null,
                    selling_price: l.selling_price === '' ? null : l.selling_price,
                    // Remembered, so this supplier's next receipt fills in by itself
                    receipt: l.receipt ? { name: l.receipt.name, unit: l.receipt.unit, pieces: l.receipt.pieces === '' ? null : l.receipt.pieces } : undefined,
                })),
            };
            const { data } = editing ? await axios.put(`/deliveries/${delivery.id}`, payload) : await axios.post('/deliveries', payload);
            if (!editing) saveDraft(null);
            window.location = data.url;
        } catch (err) {
            setError(errorMessage(err));
            setSaving(false);
        }
    };

    return (
        <div className="space-y-4">
            {restored && (
                <div role="status" className="rounded-lg bg-brand-50 px-4 py-3 text-sm font-medium text-brand-700">
                    Your unfinished delivery is back. Check the date received, then carry on. Stock changes only when you press Receive.
                </div>
            )}
            {receiptReader && <ReceiptPhotos ready={receiptReader.ready} onRead={fillIn} />}
            {receipt && (
                <div className="card flex flex-wrap items-start justify-between gap-4 p-5">
                    <div className="min-w-0 space-y-1 text-sm">
                        <div className="text-base font-semibold">{receipt.count} item{receipt.count === 1 ? '' : 's'} read from the receipt</div>
                        <p className="text-slate-500">Check each line against the photo. Nothing is saved until you press Receive.</p>
                        {receipt.supplier && <p className="font-medium text-amber-800">The receipt is from "{receipt.supplier}", which isn't in your suppliers. Choose the supplier below.</p>}
                        {receipt.dated && <p className="text-slate-500">The date received was set to the receipt's date.</p>}
                        {guesses > 0 && (
                            <p className="pt-1">
                                <button type="button" className="btn btn-secondary py-1" onClick={() => setLines((ls) => ls.map((l) => ({ ...l, guess: false })))}>
                                    {guesses === 1 ? 'The 1 product matched by name is right' : `All ${guesses} products matched by name are right`}
                                </button>
                            </p>
                        )}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {receipt.photos.map((url, i) => (
                            <a key={url} href={url} target="_blank" rel="noreferrer" title="Open the photo full size">
                                <img src={url} alt={`Receipt photo ${i + 1}`} className="h-28 w-20 rounded-lg border border-slate-200 object-cover" />
                            </a>
                        ))}
                    </div>
                </div>
            )}

            <div className="card grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label className="label">Supplier</label>
                    <select className="input" value={header.supplier_id} onChange={(e) => setHeader({ ...header, supplier_id: e.target.value })}>
                        <option value="">— None —</option>
                        {suppliers.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </select>
                </div>
                <div>
                    <label className="label">Invoice / DR no.</label>
                    <input className="input" data-scan-keep value={header.reference_no} onChange={(e) => setHeader({ ...header, reference_no: e.target.value })} />
                </div>
                <div>
                    <label className="label">Date received</label>
                    <input type="date" className="input" value={header.received_at} onChange={(e) => setHeader({ ...header, received_at: e.target.value })} />
                </div>
                <div>
                    <label className="label">Notes</label>
                    <input className="input" value={header.notes} onChange={(e) => setHeader({ ...header, notes: e.target.value })} />
                </div>
            </div>

            <ScanBox ref={scanRef} onScan={onScan} onPick={add} placeholder="Scan each item as you unpack the delivery…" />
            {missing && (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    <span>Barcode <b>{missing.code}</b> is not in the product list yet.</span>
                    <span className="flex flex-wrap gap-2">
                        <button type="button" className="btn btn-secondary py-1" onClick={() => setAttaching(true)}>Add it to an existing product</button>
                        <a className="btn btn-secondary py-1" href={`${baseUrl}/products/create?barcode=${encodeURIComponent(missing.code)}`} target="_blank" rel="noreferrer">Add it as a new product</a>
                    </span>
                </div>
            )}
            {boxNote && <div role="status" className="rounded-lg bg-brand-50 px-4 py-3 text-sm font-medium text-brand-700">{boxNote}</div>}
            {picked?.receipt && <MatchProduct name={picked.receipt.name} suggestions={picked.receipt.suggestions} onPick={(product) => pick(picked.key, product)} onCancel={() => setPicking(null)} />}
            {attaching && missing && <AttachBarcode code={missing.code} onDone={attached} onCancel={() => setAttaching(false)} />}

            <div className="card overflow-x-auto">
                <table className="table min-w-[860px]">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th className="w-28">Qty</th>
                            <th className="w-32">Unit cost</th>
                            {trackExpiry && <th className="w-44">Expiry date</th>}
                            <th className="w-32">New price</th>
                            <th className="text-right">Line cost</th>
                            <th className="w-28"></th>
                        </tr>
                    </thead>
                    <tbody>
                        {lines.length === 0 && (
                            <tr><td colSpan={trackExpiry ? 7 : 6} className="py-10 text-center text-slate-400">No items yet. Scan the first item from the delivery.</td></tr>
                        )}
                        {lines.map((l) => (
                            <tr key={l.key} id={`line-${l.key}`} className={needsCheck(l) ? 'bg-amber-50' : undefined}>
                                <td>
                                    {l.product ? (
                                        <>
                                            <div className="font-medium">{l.product.name}</div>
                                            <div className="text-xs text-slate-400">{l.product.barcode} · selling {peso(l.product.price)} / {l.product.unit}</div>
                                        </>
                                    ) : (
                                        <div className="font-medium text-amber-800">Which product is this?</div>
                                    )}
                                    {l.receipt && (
                                        <div className="mt-1 text-xs text-slate-500">
                                            <div>
                                                On the receipt: {l.receipt.quantity !== null && `${qtyText(l.receipt.quantity)} ${l.receipt.unit ?? ''} `}<b className="font-medium text-slate-700">{l.receipt.name}</b>
                                                {l.receipt.amount !== null && ` · ${peso(l.receipt.amount)}`}
                                            </div>
                                            {l.receipt.unsure && <div className="font-medium text-amber-700">Hard to read. Check its numbers.</div>}
                                            {l.unit_cost === 0 && <div className="font-medium text-amber-700">Free? A cost of ₱0 also becomes the product's cost.</div>}
                                            <div className="mt-1 flex flex-wrap items-center gap-2">
                                                {l.guess && <button type="button" className="btn btn-secondary px-3 py-1" onClick={() => update(l.key, 'guess', false)}>Right product</button>}
                                                {l.product
                                                    ? <button type="button" className="tap font-medium text-brand-700 hover:underline" onClick={() => setPicking(l.key)}>{l.guess ? 'Wrong, change it' : 'Change product'}</button>
                                                    : <button type="button" className="btn btn-primary px-3 py-1" onClick={() => setPicking(l.key)}>Choose product</button>}
                                            </div>
                                        </div>
                                    )}
                                </td>
                                <td>
                                    <input type="number" aria-label={`Quantity of ${l.product?.name ?? l.receipt.name}`} min={l.used || 0} step={l.product?.allows_decimal ? '0.01' : '1'} className="input py-1" value={l.quantity} onChange={(e) => update(l.key, 'quantity', e.target.value)} />
                                    {l.used > 0 && <div className="mt-0.5 text-xs text-slate-500">{qtyText(l.used)} sold</div>}
                                    {l.receipt?.bulk && !l.receipt.split && (
                                        <label className={`mt-1 block text-xs ${l.receipt.pieces === '' ? 'font-medium text-amber-700' : 'text-slate-500'}`}>
                                            {l.product?.unit ?? 'pieces'} in 1 {l.receipt.unit}
                                            <input type="number" min="0" step="any" className={`input mt-0.5 py-1 ${l.receipt.pieces === '' ? 'border-amber-500' : ''}`} placeholder="?" value={l.receipt.pieces} onChange={(e) => setPieces(l.key, e.target.value)} />
                                        </label>
                                    )}
                                </td>
                                <td><input type="number" aria-label={`Unit cost of ${l.product?.name ?? l.receipt.name}`} min="0" step="0.01" className="input py-1" value={l.unit_cost} onChange={(e) => update(l.key, 'unit_cost', e.target.value)} /></td>
                                {trackExpiry && (
                                    <td>
                                        <input type="date" aria-label={`Expiry date of ${l.product?.name ?? l.receipt.name}`} data-blank={l.expiry_date ? undefined : ''} className={`input py-1 ${l.expiry_date ? '' : 'border-amber-500'}`} value={l.expiry_date} onChange={(e) => update(l.key, 'expiry_date', e.target.value)} />
                                        {!l.expiry_date && <div className="mt-0.5 text-xs font-medium text-amber-700">No date yet</div>}
                                    </td>
                                )}
                                <td><input type="number" min="0" step="0.01" className="input py-1" placeholder="keep" value={l.selling_price} onChange={(e) => update(l.key, 'selling_price', e.target.value)} /></td>
                                <td className="text-right font-medium">{peso((Number(l.quantity) || 0) * (Number(l.unit_cost) || 0))}</td>
                                <td className="whitespace-nowrap text-right">
                                    {trackExpiry && <button type="button" className="text-xs font-medium text-brand-700 hover:underline" title="Some of this item expire on a different date, such as another box" onClick={() => splitLot(l)}>+ another date</button>}
                                    {l.used > 0 ? (
                                        <span className="ml-3 cursor-help text-slate-300" title={`${qtyText(l.used)} ${l.product.unit} already sold or taken out, so this line can't be removed. Lower the quantity instead.`}>✕</span>
                                    ) : (
                                        <button type="button" className="ml-3 text-slate-400 hover:text-red-600" aria-label={`Remove ${l.product?.name ?? l.receipt.name}`} onClick={() => setLines((ls) => ls.filter((x) => x.key !== l.key))}>✕</button>
                                    )}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            {askExpiry && noExpiry > 0 && (
                <div role="alert" className="rounded-lg bg-amber-50 px-4 py-3 text-sm font-medium text-amber-800">
                    {noExpiry} item{noExpiry === 1 ? ' has' : 's have'} no expiry date. Add {noExpiry === 1 ? 'it' : 'them'} above, or press the button again if {noExpiry === 1 ? 'this item doesn\'t' : 'these items don\'t'} expire.
                </div>
            )}
            <div className="flex flex-wrap items-center justify-end gap-4">
                {!editing && started && <button type="button" className="mr-auto text-sm text-slate-500 hover:text-red-600" disabled={saving} onClick={clearAll}>Clear delivery</button>}
                {error && <p className="text-sm text-red-600">{error}</p>}
                {toCheck.length > 0 && (
                    <button type="button" className="text-sm font-medium text-amber-800 underline" onClick={() => document.getElementById(`line-${toCheck[0].key}`)?.scrollIntoView({ block: 'center' })}>
                        {toCheck.length} highlighted line{toCheck.length === 1 ? ' needs' : 's need'} checking first
                    </button>
                )}
                {receipt?.total && (
                    <div className={`text-sm ${Math.abs(receiptGap) > 1 ? 'font-medium text-amber-800' : 'text-slate-500'}`}>
                        Receipt total: {peso(receipt.total)}{Math.abs(receiptGap) > 1 && ` (the list is ${peso(Math.abs(receiptGap))} ${receiptGap > 0 ? 'more' : 'less'})`}
                    </div>
                )}
                <div className="text-lg">Delivery total: <b>{peso(total)}</b></div>
                <button type="button" className="btn btn-primary px-6 py-3" disabled={!lines.length || toCheck.length > 0 || saving} onClick={receive}>
                    {saving
                        ? 'Saving…'
                        : askExpiry && noExpiry > 0
                          ? editing ? 'Save without dates' : 'Receive without dates'
                          : editing ? 'Save changes' : `Receive ${lines.length} item${lines.length === 1 ? '' : 's'}`}
                </button>
            </div>
        </div>
    );
}
