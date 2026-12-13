import React, { useEffect, useState } from 'react';
import { Modal } from './pos/Dialogs';
import { baseUrl, beep, errorMessage, lookupBarcode, peso, qtyText, searchProducts } from '../lib';
import { useScanner } from '../useScanner';

/** Which product a receipt line is: scan the item, pick a suggestion, or search by name. */
export default function MatchProduct({ name, suggestions = [], onPick, onCancel }) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [error, setError] = useState(null);
    const searching = query.trim().length >= 2;
    const shown = searching ? results : suggestions;

    useEffect(() => {
        if (!searching) {
            setResults([]);
            return undefined;
        }
        let stale = false;
        const timer = setTimeout(async () => {
            try {
                const found = await searchProducts(query.trim());
                if (!stale) setResults(found);
            } catch (err) {
                if (!stale) setError(errorMessage(err));
            }
        }, 200);
        return () => { stale = true; clearTimeout(timer); };
    }, [query]);

    useScanner(async (scanned) => {
        setError(null);
        try {
            const found = await lookupBarcode(scanned);
            beep(true);
            onPick(found);
        } catch (err) {
            beep(false);
            setError(err?.response?.status === 404 ? `Barcode ${scanned} isn't on file. Search by name, or add it as a new product.` : errorMessage(err));
        }
    });

    return (
        <Modal onClose={onCancel}>
            <h2 className="text-lg font-semibold">Which product is this?</h2>
            <p className="mt-1 text-sm text-slate-500">On the receipt: <b className="text-slate-700">{name}</b></p>
            <form className="mt-4" onSubmit={(e) => { e.preventDefault(); if (searching && results.length) onPick(results[0]); }}>
                <label className="label" htmlFor="match-search">Scan the item, or type its name</label>
                <input id="match-search" autoFocus className="input" autoComplete="off" value={query} onChange={(e) => setQuery(e.target.value)} />
                {shown.length > 0 && (
                    <>
                        {!searching && <p className="mt-3 text-xs text-slate-500">Closest names</p>}
                        <ul className="mt-2 max-h-56 overflow-auto rounded-xl border border-slate-200 p-1">
                            {shown.map((p) => (
                                <li key={p.id}>
                                    <button type="button" className="flex w-full items-center justify-between gap-3 rounded-lg px-3 py-2 text-left text-sm hover:bg-brand-50" onClick={() => onPick(p)}>
                                        <span className="min-w-0 truncate font-medium">{p.name}</span>
                                        <span className="shrink-0 text-xs text-slate-500">{peso(p.price)} · {qtyText(p.stock)} {p.unit}</span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </>
                )}
                {error && <p role="alert" className="mt-2 text-sm font-medium text-red-600">{error}</p>}
                <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
                    <a className="text-sm font-medium text-brand-700 hover:underline" href={`${baseUrl}/products/create`} target="_blank" rel="noreferrer">It's a new product</a>
                    <button type="button" className="btn btn-secondary" onClick={onCancel}>Cancel</button>
                </div>
            </form>
        </Modal>
    );
}
