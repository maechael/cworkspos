<?php

namespace App\Http\Controllers;

use App\Services\ReceiptMatcher;
use App\Services\ReceiptReader;
use App\Services\ReceiptScans;
use Illuminate\Http\Request;

/** Receive delivery from a photo of the receipt: takes the photos, then gives the lines once they are read. Saves no stock. */
class ReceiptScanController extends Controller
{
    public function store(Request $request, ReceiptScans $scans)
    {
        abort_unless(ReceiptReader::ready(), 422, 'Reading receipts isn\'t set up yet. The steps are in the README.');
        $request->validate([
            'photos' => 'required|array|min:1|max:5',
            'photos.*' => 'file|mimes:jpg,jpeg,png,webp|max:8192',
        ], [
            'photos.max' => 'Send up to 5 photos at a time.',
        ], ['photos.*' => 'photo']);

        return response()->json(['id' => $scans->start($request->file('photos'), $request->user()->id)], 202);
    }

    public function show(Request $request, string $scan, ReceiptScans $scans, ReceiptMatcher $matcher)
    {
        $answer = $scans->answer($scan, $request->user()->id);
        abort_if($answer === null, 404, 'That receipt photo is gone. Take it again.');

        return match (true) {
            isset($answer['receipt']) => response()->json(['status' => 'done', 'receipt' => $matcher->match($answer['receipt'])]),
            isset($answer['error']) => response()->json(['status' => 'failed', 'message' => $answer['error']]),
            default => response()->json(['status' => 'reading']),
        };
    }
}
