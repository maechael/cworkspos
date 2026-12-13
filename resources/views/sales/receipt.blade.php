<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <title>{{ $sale->receipt_no }}</title>
    <style>
        /*
         * Sized for 58mm thermal printers; also fine on 80mm.
         * Every line is plain text padded with spaces to 24 characters, so it still lines up when a printer app
         * prints only the words and drops the page's layout. 24 characters of 14px bold fill the 54mm width.
         * The store name and TOTAL are double size like a supermarket receipt: 16 characters of 21px fill the same width.
         */
        @page { margin: 0; size: 58mm auto; }
        body { font: bold 14px/1.35 'Courier New', Courier, monospace; width: 54mm; margin: 0 auto; padding: 2mm 0 12mm; color: #000; }
        .ln { white-space: pre; overflow: hidden; }
        .big { font-size: 21px; line-height: 1.25; }
        .gap { height: 6px; }
        @media screen { body { background: #fff; box-shadow: 0 0 6px #ccc; padding: 4mm; } }
        /* Opened on a phone, the same receipt in bigger print; printing still uses the 58mm size above */
        @media screen and (max-width: 600px) { body { width: auto; max-width: 340px; margin: 12px auto; font-size: 17px; } .big { font-size: 25px; } }
    </style>
</head>
<body>
@php
    $width = 24;
    $bigWidth = 16; // double-size lines hold fewer characters
    $lines = [];
    $center = fn (string $text, int $w = 24) => str_pad($text, $w, ' ', STR_PAD_BOTH);
    $wrap = fn (string $text, string $indent = '') => explode("\n", wordwrap($indent.$text, $width, "\n".$indent, true));
    $money = fn ($amount) => number_format((float) $amount, 2);
    // "1 pc x 30.00" on the left and "30.00" on the right; the amount gets a line of its own if both don't fit
    $pair = function (string $left, string $right, string $class = '') use ($width, $bigWidth, $wrap) {
        $width = $class === 'big' ? $bigWidth : $width;
        $room = $width - mb_strlen($right) - 1;
        if (mb_strlen($left) <= $room) {
            return [[str_pad($left, $room).' '.$right, $class]];
        }

        return [...array_map(fn ($l) => [$l, $class], $wrap($left)), [str_pad($right, $width, ' ', STR_PAD_LEFT), $class]];
    };
    $add = function (array $rows) use (&$lines) {
        foreach ($rows as $row) {
            $lines[] = is_array($row) ? $row : [$row, ''];
        }
    };
    $rule = str_repeat('-', $width);

    $add([[$center('ARNOLD BULAN', $bigWidth), 'big'], [$center('MINI GROCERY', $bigWidth), 'big'], ['', 'gap'], $rule]);
    $add([...$pair('Receipt', $sale->receipt_no), ...$pair('Date', $sale->created_at->format('m/d/Y h:i A')), ...$pair('Cashier', \Illuminate\Support\Str::limit($sale->user->name, 14, ''))]);
    if ($sale->status === 'voided') {
        $add([[$center('** VOIDED **', $bigWidth), 'big']]);
    }
    $add([$rule]);

    foreach ($sale->keptLines() as $line) {
        if ($line['basket']) {
            $add($wrap($line['basket']));
            $add($pair(' '.qty($line['qty']).' basket x '.$money($line['total'] / max($line['qty'], 1)), $money($line['total'])));
            foreach ($line['items'] as $item) {
                $add($wrap('- '.qty($item->quantity).' '.$item->product_name, '  '));
            }
        } else {
            $item = $line['item'];
            $add($wrap($item->product_name));
            $add($pair(' '.qty($item->quantity).' '.$item->product?->unit?->abbreviation.' x '.$money($item->unit_price), $money((float) $item->line_total + (float) $item->free_qty * (float) $item->unit_price)));
            if ($item->free_qty > 0) {
                $add($pair(' '.$item->promo.' ('.qty($item->free_qty).' free)', '-'.$money((float) $item->free_qty * (float) $item->unit_price)));
            }
        }
    }

    $add([$rule]);
    $add($pair('No. of items', (string) $sale->lineCount()));
    $add($pair('Subtotal', $money($sale->subtotal)));
    if ($sale->discount > 0) {
        $add($pair('Discount', '-'.$money($sale->discount)));
    }
    $add([['', 'gap']]);
    $add($pair('TOTAL', $money($sale->total), 'big'));
    $add([['', 'gap']]);
    $add($pair(strtoupper($sale->payment_method), $money($sale->amount_paid)));
    $add($pair('Change', $money($sale->change)));
    if ($sale->refunded > 0) {
        $add($pair('Refunded', $money($sale->refunded)));
    }

    if ($sale->returns->isNotEmpty()) {
        $add([$rule, 'RETURNED']);
        foreach ($sale->returns as $return) {
            $add($wrap($return->return_no.' '.$return->created_at->format('m/d/Y')));
            foreach ($return->items as $ri) {
                $add($wrap('- '.qty($ri->quantity).' '.$ri->product_name, ' '));
            }
            $add($pair(' Refund ('.strtoupper($return->refund_method).')', '-'.$money($return->refund)));
        }
    }

    $add([$rule]);
    $saved = $sale->items->sum(fn ($i) => (float) $i->free_qty * (float) $i->unit_price);
    if ($saved > 0) {
        $add(array_map($center, $wrap('Saved '.$money($saved).' on promos')));
    }
    $add([['', 'gap'], $center('Thank you for shopping!'), $center('Please come again'), ['', 'gap'], $center('Not an official receipt')]);
@endphp
@foreach ($lines as [$text, $class])
    <div class="ln {{ $class }}">{{ $text === '' ? ' ' : $text }}</div>
@endforeach
@if (request('print'))
    <script>window.onload = () => { window.print(); setTimeout(() => window.close(), 500); };</script>
@endif
</body>
</html>
