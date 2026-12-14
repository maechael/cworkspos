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
         * Every line is plain text padded with spaces to 32 characters (the printer's own line width), so it still
         * lines up when a printer app prints only the words and drops the page's layout. 32 characters of 10.6px fill 54mm.
         * Total, Cash and Change are bigger: 22 characters of 15.4px fill the same width.
         */
        @page { margin: 0; size: 58mm auto; }
        body { font: bold 10.6px/1.4 'Courier New', Courier, monospace; width: 54mm; margin: 0 auto; padding: 2mm 0 12mm; color: #000; }
        .ln { white-space: pre; overflow: hidden; }
        .big { font-size: 15.4px; line-height: 1.3; }
        .gap { height: 5px; }
        .code { margin: 6px auto 0; width: 44mm; height: 11mm; }
        .code svg { display: block; width: 100%; height: 100%; }
        @media screen { body { background: #fff; box-shadow: 0 0 6px #ccc; padding: 4mm; } }
        /* Opened on a phone, the same receipt in bigger print; printing still uses the 58mm size above */
        @media screen and (max-width: 600px) { body { width: auto; max-width: 340px; margin: 12px auto; font-size: 16px; } .big { font-size: 23.2px; } .code { width: 80%; height: 64px; } }
    </style>
</head>
<body>
@php
    $width = 32;
    $bigWidth = 22; // bigger lines hold fewer characters
    $lines = [];
    $center = fn (string $text, int $w = 32) => str_pad($text, $w, ' ', STR_PAD_BOTH);
    $wrap = fn (string $text, string $indent = '') => explode("\n", wordwrap($indent.$text, $width, "\n".$indent, true));
    $money = fn ($amount) => number_format((float) $amount, 2);
    // A plain "P": thermal printers have no ₱ in their built-in letters and print "?" instead
    $peso = fn ($amount) => 'P'.number_format((float) $amount, 2);
    $padLeft = fn (string $text, int $w) => str_repeat(' ', max(0, $w - mb_strlen($text))).$text;
    $padRight = fn (string $text, int $w) => $text.str_repeat(' ', max(0, $w - mb_strlen($text)));
    // Text on the left and an amount on the right; the amount gets a line of its own if both don't fit
    $pair = function (string $left, string $right, string $class = '') use ($width, $bigWidth, $wrap, $padLeft, $padRight) {
        $width = $class === 'big' ? $bigWidth : $width;
        $room = $width - mb_strlen($right) - 1;
        if (mb_strlen($left) <= $room) {
            return [[$padRight($left, $room).' '.$right, $class]];
        }

        return [...array_map(fn ($l) => [$l, $class], $wrap($left)), [$padLeft($right, $width), $class]];
    };
    $add = function (array $rows) use (&$lines) {
        foreach ($rows as $row) {
            $lines[] = is_array($row) ? $row : [$row, ''];
        }
    };
    $rule = str_repeat('-', $width);

    // Item table: name 10, Qty 4, Price 9, Amt 9 = 32. A name too long for its column goes on the line above the numbers.
    $nameCol = 10;
    $cols = fn (string $qty, string $price, string $amt) => $padLeft($qty, 4).$padLeft($price, 9).$padLeft($amt, 9);
    $row = function (string $name, string $qty, string $price, string $amt) use ($nameCol, $cols, $padRight, $wrap) {
        $numbers = $cols($qty, $price, $amt);
        if (mb_strlen($name) < $nameCol) {
            return [$padRight($name, $nameCol).$numbers];
        }
        // Longer names wrap with the next lines under the name, past "1. "
        $prefix = substr($name, 0, strpos($name, ' ') + 1);
        $wrapped = $wrap(substr($name, strlen($prefix)), str_repeat(' ', strlen($prefix)));
        $wrapped[0] = $prefix.ltrim($wrapped[0]);

        return [...$wrapped, str_repeat(' ', $nameCol).$numbers];
    };

    $add(array_map($center, $wrap(config('pos.receipt.name'))));
    foreach (config('pos.receipt.address') as $address) {
        $add(array_map($center, $wrap($address)));
    }
    $add([$rule]);
    $add($wrap('Receipt: '.$sale->receipt_no));
    $add($wrap('Cashier: '.$sale->user->name));
    $add($wrap('Time: '.$sale->created_at->format('Y-m-d H:i')));
    if ($sale->status === 'voided') {
        $add([['', 'gap'], [$center('** VOIDED **', $bigWidth), 'big']]);
    }
    $add([['', 'gap'], $padRight('Item', $nameCol).$cols('Qty', 'Price', 'Amt'), $rule]);

    $totalQty = 0;
    foreach ($sale->keptLines() as $n => $line) {
        $number = ($n + 1).'. ';
        if ($line['basket']) {
            $totalQty += $line['qty'];
            $add($row($number.$line['basket'], qty($line['qty']), $money($line['total'] / max($line['qty'], 1)), $money($line['total'])));
            foreach ($line['items'] as $item) {
                $add($wrap('- '.qty($item->quantity).' '.$item->product_name, '   '));
            }
        } else {
            $item = $line['item'];
            $totalQty += (float) $item->quantity;
            $add($row($number.$item->product_name, qty($item->quantity), $money($item->unit_price), $money((float) $item->line_total + (float) $item->free_qty * (float) $item->unit_price)));
            if ($item->free_qty > 0) {
                $add($pair('   '.$item->promo.' ('.qty($item->free_qty).' free)', '-'.$money((float) $item->free_qty * (float) $item->unit_price)));
            }
        }
    }

    // "Items: 3      Subtotal:  192.00" with the labels and amounts in their own columns on the right
    $add([$rule]);
    $sums = [['Subtotal:', $money($sale->subtotal)]];
    if ($sale->discount > 0) {
        $sums[] = ['Discount:', '-'.$money($sale->discount)];
    }
    $counts = ['Items: '.$sale->lineCount(), 'Qty:   '.qty($totalQty)];
    foreach (range(0, max(count($sums), count($counts)) - 1) as $i) {
        [$label, $amount] = $sums[$i] ?? ['', ''];
        $add([$padRight($counts[$i] ?? '', 12).$padLeft($label, 10).$padLeft($amount, 10)]);
    }
    $add([$padLeft(str_repeat('-', 20), $width)]);

    $method = ['cash' => 'Cash', 'gcash' => 'GCash', 'card' => 'Card'][$sale->payment_method] ?? ucfirst($sale->payment_method);
    $add($pair('Total:', $peso($sale->total), 'big'));
    $add($pair($method.':', $peso($sale->amount_paid), 'big'));
    $add($pair('Change:', $peso($sale->change), 'big'));
    if ($sale->refunded > 0) {
        $add([['', 'gap']]);
        $add($pair('Refunded', $money($sale->refunded)));
    }

    if ($sale->returns->isNotEmpty()) {
        $add([$rule, 'RETURNED']);
        foreach ($sale->returns as $return) {
            $add($wrap($return->return_no.' '.$return->created_at->format('Y-m-d')));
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
    $add(array_map($center, $wrap(config('pos.receipt.footer'))));
    $add([['', 'gap'], $center('Not an official receipt')]);
@endphp
@foreach ($lines as [$text, $class])
    <div class="ln {{ $class }}">{{ $text === '' ? ' ' : $text }}</div>
@endforeach
<div class="code">{!! \App\Support\Code128::svg($sale->receipt_no) !!}</div>
<div class="ln">{{ $center($sale->receipt_no) }}</div>
@if (request('print'))
    <script>window.onload = () => { window.print(); setTimeout(() => window.close(), 500); };</script>
@endif
</body>
</html>
