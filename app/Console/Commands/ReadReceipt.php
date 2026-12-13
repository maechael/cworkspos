<?php

namespace App\Console\Commands;

use App\Services\ReceiptReader;
use App\Services\ReceiptScans;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Started by the Receive delivery screen for each receipt photo. Not meant to be run by hand. */
class ReadReceipt extends Command
{
    protected $signature = 'receipt:read {id}';

    protected $description = 'Read the receipt photos a Receive delivery screen sent';

    protected $hidden = true;

    public function handle(ReceiptScans $scans, ReceiptReader $reader): int
    {
        if (! Str::isUuid($this->argument('id'))) {
            return self::FAILURE;
        }
        $scans->run($this->argument('id'), $reader);

        return self::SUCCESS;
    }
}
