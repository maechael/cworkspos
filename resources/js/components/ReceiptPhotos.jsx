import React, { useEffect, useRef, useState } from 'react';
import axios from 'axios';
import { errorMessage } from '../lib';

const MAX_PHOTOS = 5;
const LONGEST_SIDE = 2576; // the most detail the reader uses, so anything bigger is only a slower upload
const wait = (ms) => new Promise((done) => setTimeout(done, ms));

/** Phone photos are several MB. Makes them small enough to upload quickly over the store's Wi-Fi. */
async function shrink(file) {
    const url = URL.createObjectURL(file);
    try {
        const img = new Image();
        img.src = url;
        await img.decode();
        const scale = Math.min(1, LONGEST_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(img.naturalWidth * scale);
        canvas.height = Math.round(img.naturalHeight * scale);
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff';
        pen.fillRect(0, 0, canvas.width, canvas.height);
        pen.drawImage(img, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.88));
        if (!blob) throw new Error('empty');
        return blob;
    } catch {
        throw new Error(`${file.name} couldn't be opened. Use a JPG or PNG photo.`);
    } finally {
        URL.revokeObjectURL(url);
    }
}

/**
 * Takes photos of the supplier's receipt and has them read. onRead(receipt, photoUrls) gets the lines.
 * On a phone, the button offers the camera or the photos already taken.
 */
export default function ReceiptPhotos({ ready, onRead }) {
    const [reading, setReading] = useState(false);
    const [seconds, setSeconds] = useState(0);
    const [error, setError] = useState(null);
    const gone = useRef(false);
    const input = useRef();

    useEffect(() => {
        gone.current = false;
        return () => { gone.current = true; };
    }, []);

    useEffect(() => {
        if (!reading) return undefined;
        setSeconds(0);
        const timer = setInterval(() => setSeconds((s) => s + 1), 1000);
        return () => clearInterval(timer);
    }, [reading]);

    const answer = async (id) => {
        let misses = 0;
        while (!gone.current) {
            await wait(2000);
            try {
                const { data } = await axios.get(`/deliveries/receipt-photos/${id}`);
                misses = 0;
                if (data.status === 'done') return data.receipt;
                if (data.status === 'failed') throw new Error(data.message);
            } catch (err) {
                // A dropped connection gets a few more tries. Anything the server said is final.
                if (!err.isAxiosError || err.response || ++misses > 4) throw err;
            }
        }
        return null;
    };

    const read = async (files) => {
        if (!files.length) return;
        setError(null);
        if (files.length > MAX_PHOTOS) {
            setError(`Choose up to ${MAX_PHOTOS} photos at a time.`);
            return;
        }
        setReading(true);
        try {
            const photos = [];
            for (const file of files) photos.push(await shrink(file));
            const form = new FormData();
            photos.forEach((photo, i) => form.append('photos[]', photo, `receipt-${i + 1}.jpg`));
            const { data } = await axios.post('/deliveries/receipt-photos', form);
            const receipt = await answer(data.id);
            if (receipt) onRead(receipt, photos.map((photo) => URL.createObjectURL(photo)));
        } catch (err) {
            setError(err.isAxiosError ? errorMessage(err) : err.message);
        }
        setReading(false);
    };

    if (!ready) {
        return <p className="text-sm text-slate-500">Filling this in from a photo of the receipt isn't set up yet. The steps are in the README.</p>;
    }

    return (
        <div className="card flex flex-wrap items-center justify-between gap-3 p-5">
            <div className="min-w-0">
                <div className="font-semibold">Fill this in from the receipt</div>
                <p role="status" className="text-sm text-slate-500">
                    {reading ? `Reading the receipt… ${seconds}s. A long one can take a minute or two.` : 'Take a photo of the supplier\'s receipt, and its items are listed below for you to check.'}
                </p>
                {error && <p role="alert" className="mt-1 text-sm font-medium text-red-600">{error}</p>}
            </div>
            <input
                ref={input}
                type="file"
                accept="image/*"
                multiple
                className="hidden"
                aria-label="Photos of the receipt"
                onChange={(e) => {
                    const files = [...e.target.files];
                    e.target.value = ''; // so the same photo can be chosen again
                    read(files);
                }}
            />
            <button type="button" className="btn btn-primary" disabled={reading} onClick={() => input.current.click()}>
                {reading ? 'Reading…' : 'Photo of receipt'}
            </button>
        </div>
    );
}
