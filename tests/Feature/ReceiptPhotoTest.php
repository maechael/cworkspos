<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Models\Product;
use App\Models\ReceiptName;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\ReceiptException;
use App\Services\ReceiptMatcher;
use App\Services\ReceiptReader;
use App\Services\ReceiptScans;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Run with a throwaway database, because phpunit.xml doesn't set one:
 *   PowerShell: $env:DB_CONNECTION='sqlite'; $env:DB_DATABASE=':memory:'; php vendor/bin/phpunit tests/Feature/ReceiptPhotoTest.php
 * Nothing here reaches the real reader: its answers are made up.
 */
class ReceiptPhotoTest extends TestCase
{
    private const JPEG = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k=';

    private User $admin;

    private Unit $piece;

    private Product $coffee;

    private array $requests = [];

    private array $folders = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Never run migrations against the store's real database
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Needs DB_CONNECTION=sqlite and DB_DATABASE=:memory:');
        }

        $this->artisan('migrate');
        config(['services.anthropic.key' => 'test-key']);
        $this->admin = User::create(['name' => 'Owner', 'username' => 'owner', 'role' => 'admin', 'is_active' => true, 'password' => 'secret123']);
        $this->piece = Unit::firstOrCreate(['name' => 'Piece'], ['abbreviation' => 'pc', 'allows_decimal' => false]);
        $this->coffee = $this->product('Nescafe 3 in 1 Original 28g', '4800000000017');
        $this->product('Nescafe 3 in 1 Creamy White 29g', '4800000000024');
        $this->product('Century Tuna Flakes in Oil 155g', '4800000000031');
        $this->product('Century Tuna Flakes in Oil 420g', '4800000000048');
        $this->product('Lucky Me Pancit Canton Chilimansi 80g', '4800000000055');
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        foreach ($this->folders as $id) {
            File::deleteDirectory(storage_path('app/private/receipts/'.$id));
        }
        parent::tearDown();
    }

    private function product(string $name, string $barcode): Product
    {
        return Product::create(['barcode' => $barcode, 'name' => $name, 'unit_id' => $this->piece->id, 'cost_price' => 10, 'selling_price' => 12, 'stock' => 0, 'is_active' => true]);
    }

    private function line(array $changes = []): array
    {
        return ['name' => 'NESCAFE 3N1 ORIG 28G', 'code' => null, 'quantity' => 2, 'unit' => 'CS', 'unit_price' => 480, 'amount' => 960, 'pieces_per_unit' => null, 'expiry_date' => null, 'unsure' => false, ...$changes];
    }

    private function receipt(array $lines, array $changes = []): array
    {
        return ['is_receipt' => true, 'supplier_name' => 'ACME TRADING INC.', 'reference_no' => 'SI-0042', 'date' => '2026-12-08', 'total' => 960, 'lines' => $lines, ...$changes];
    }

    private function matched(array $line): array
    {
        return app(ReceiptMatcher::class)->match($this->receipt([$this->line($line)]))['lines'][0];
    }

    /** A reader whose answers come from here instead of the internet. */
    private function reader(Response ...$responses): ReceiptReader
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requests));

        return new ReceiptReader(new Client(apiKey: 'test-key', requestOptions: ['transporter' => new GuzzleClient(['handler' => $stack]), 'maxRetries' => 0]));
    }

    private function reply(array|string $answer, string $stop = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'x'],
                ['type' => 'text', 'text' => is_string($answer) ? $answer : json_encode($answer)],
            ],
            'stop_reason' => $stop, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]));
    }

    private function photo(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'receipt');
        file_put_contents($file, base64_decode(self::JPEG));

        return $file;
    }

    /** Scans that never start the background process. */
    private function scans(): ReceiptScans
    {
        $scans = new class extends ReceiptScans
        {
            protected function launch(string $id): void {}
        };
        $this->app->instance(ReceiptScans::class, $scans);

        return $scans;
    }

    private function send(): string
    {
        $id = $this->postJson(route('deliveries.receipt-photos.store'), ['photos' => [new UploadedFile($this->photo(), 'receipt.jpg', 'image/jpeg', null, true)]])
            ->assertStatus(202)->json('id');
        $this->folders[] = $id;

        return $id;
    }

    public function test_the_reader_sends_only_the_photo_and_gets_the_lines(): void
    {
        $read = $this->reader($this->reply($this->receipt([$this->line()])))->read([$this->photo()]);

        $this->assertSame('SI-0042', $read['reference_no']);
        $this->assertSame('NESCAFE 3N1 ORIG 28G', $read['lines'][0]['name']);
        $this->assertSame(2.0, $read['lines'][0]['quantity']);

        $request = $this->requests[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertFalse($body['output_config']['format']['schema']['additionalProperties']);
        $this->assertSame(['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => self::JPEG], $body['messages'][0]['content'][0]['source']);
        $this->assertStringNotContainsString('Century Tuna', (string) $request->getBody());
    }

    public function test_odd_values_from_the_reader_are_dropped(): void
    {
        $read = $this->reader($this->reply($this->receipt([
            $this->line(['quantity' => -3, 'unit_price' => 'abc', 'expiry_date' => '2026-02-31']),
            $this->line(['name' => '  ']),
        ], ['date' => '12/08/2026', 'total' => 0])))->read([$this->photo()]);

        $this->assertCount(1, $read['lines']);
        $this->assertNull($read['lines'][0]['quantity']);
        $this->assertNull($read['lines'][0]['unit_price']);
        $this->assertNull($read['lines'][0]['expiry_date']);
        $this->assertNull($read['date']);
        $this->assertNull($read['total']);
    }

    public function test_problems_are_explained_in_plain_words(): void
    {
        $error = fn (int $status, string $type) => new Response($status, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => $type, 'message' => 'x']]));
        $cases = [
            'key was refused' => $error(401, 'authentication_error'),
            'no credit left' => $error(402, 'billing_error'),
            'busy right now' => $error(529, 'overloaded_error'),
            'had a problem' => $error(500, 'api_error'),
            'too long' => $this->reply('{"is_rec', 'max_tokens'),
            'clearer photo' => $this->reply('', 'refusal'),
            'No items' => $this->reply($this->receipt([], ['is_receipt' => false])),
        ];

        foreach ($cases as $words => $response) {
            try {
                $this->reader($response)->read([$this->photo()]);
                $this->fail("No error for: {$words}");
            } catch (ReceiptException $e) {
                $this->assertStringContainsString($words, $e->getMessage());
            }
        }
    }

    public function test_a_photo_is_read_and_then_deleted(): void
    {
        $scans = $this->scans();
        $id = $this->send();
        $folder = storage_path('app/private/receipts/'.$id);
        $this->assertCount(1, File::glob($folder.'/photo-*'));
        $this->getJson(route('deliveries.receipt-photos.show', $id))->assertOk()->assertJson(['status' => 'reading']);

        $scans->run($id, $this->reader($this->reply($this->receipt([$this->line()]))));

        $this->assertCount(0, File::glob($folder.'/photo-*'));
        $this->getJson(route('deliveries.receipt-photos.show', $id))->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('receipt.lines.0.product.id', $this->coffee->id);
        $this->assertEquals(0, $this->coffee->fresh()->stock);
    }

    public function test_a_failed_reading_is_reported_and_the_photo_still_deleted(): void
    {
        $scans = $this->scans();
        $id = $this->send();
        $scans->run($id, $this->reader($this->reply($this->receipt([], ['is_receipt' => false]))));

        $this->assertCount(0, File::glob(storage_path('app/private/receipts/'.$id.'/photo-*')));
        $this->getJson(route('deliveries.receipt-photos.show', $id))->assertJsonPath('status', 'failed');
    }

    public function test_only_the_person_who_took_the_photo_sees_it_and_cashiers_cannot(): void
    {
        $this->scans();
        $id = $this->send();

        $other = User::create(['name' => 'Stock', 'username' => 'stock', 'role' => 'inventory', 'is_active' => true, 'password' => 'secret123']);
        $this->actingAs($other)->getJson(route('deliveries.receipt-photos.show', $id))->assertNotFound();

        $cashier = User::create(['name' => 'Cashier', 'username' => 'till', 'role' => 'cashier', 'is_active' => true, 'password' => 'secret123']);
        $this->actingAs($cashier)->postJson(route('deliveries.receipt-photos.store'))->assertForbidden();
    }

    public function test_it_needs_a_key_and_takes_only_photos(): void
    {
        $this->scans();
        $script = tempnam(sys_get_temp_dir(), 'receipt');
        file_put_contents($script, '<?php echo 1;');
        $this->postJson(route('deliveries.receipt-photos.store'), ['photos' => [new UploadedFile($script, 'a.jpg', 'image/jpeg', null, true)]])->assertStatus(422)->assertJsonValidationErrors('photos.0');

        config(['services.anthropic.key' => null]);
        $this->postJson(route('deliveries.receipt-photos.store'))->assertStatus(422)->assertJsonPath('message', "Reading receipts isn't set up yet. The steps are in the README.");
        $this->get(route('deliveries.create'))->assertOk()->assertSee('"ready":false', false);
    }

    public function test_a_close_name_is_only_a_guess(): void
    {
        $line = $this->matched([]);

        $this->assertSame($this->coffee->id, $line['product']['id']);
        $this->assertTrue($line['guess']);
        $this->assertNull($line['pieces']); // a case, and nothing says how many are inside
        $this->assertTrue($line['bulk']);
    }

    public function test_sizes_and_similar_names_are_not_mixed_up(): void
    {
        $this->assertSame('Century Tuna Flakes in Oil 420g', $this->matched(['name' => 'CENTURY TUNA FLKS IN OIL 420 G'])['product']['name']);
        $this->assertSame('Lucky Me Pancit Canton Chilimansi 80g', $this->matched(['name' => "LUCKY ME P.CANTON CHILIMANSI 80GX72'S"])['product']['name']);

        // Could be either coffee, so it asks
        $either = $this->matched(['name' => 'NESCAFE 3N1']);
        $this->assertNull($either['product']);
        $this->assertCount(2, $either['suggestions']);

        $this->assertNull($this->matched(['name' => 'SURF POWDER 65G'])['product']);
    }

    public function test_a_printed_barcode_is_certain_and_a_box_code_counts_its_pieces(): void
    {
        $line = $this->matched(['name' => 'ITEM 1', 'code' => '4800000000017', 'unit' => 'PC']);
        $this->assertSame($this->coffee->id, $line['product']['id']);
        $this->assertFalse($line['guess']);
        $this->assertEquals(1, $line['pieces']);

        $this->coffee->extraBarcodes()->create(['barcode' => '14800000000014', 'pieces' => 30, 'label' => 'Box of 30']);
        $this->assertEquals(30, $this->matched(['name' => 'ITEM 1', 'code' => '14800000000014'])['pieces']);
    }

    public function test_receiving_remembers_the_receipts_names_for_next_time(): void
    {
        $supplier = Supplier::create(['name' => 'Acme Trading']);
        $this->postJson(route('deliveries.store'), [
            'supplier_id' => $supplier->id, 'received_at' => now()->toDateString(),
            'items' => [
                ['product_id' => $this->coffee->id, 'quantity' => 48, 'unit_cost' => 20, 'receipt' => ['name' => 'NSCF  Orig', 'unit' => 'CS', 'pieces' => 24]],
                ['product_id' => $this->coffee->id, 'quantity' => 1, 'unit_cost' => 20], // scanned, not from the receipt
            ],
        ])->assertCreated();
        $this->assertSame(1, ReceiptName::count());

        $read = app(ReceiptMatcher::class)->match($this->receipt([$this->line(['name' => 'nscf orig']), $this->line(['name' => 'NSCF ORIG', 'unit' => 'BOX'])]));
        $this->assertSame($supplier->id, $read['supplier_id']);
        $this->assertSame($this->coffee->id, $read['lines'][0]['product']['id']);
        $this->assertFalse($read['lines'][0]['guess']);
        $this->assertEquals(24, $read['lines'][0]['pieces']);
        $this->assertNull($read['lines'][1]['pieces']); // a box isn't a case

        // A correction replaces what it knew
        $tuna = Product::where('barcode', '4800000000031')->first();
        ReceiptName::learn($supplier->id, [['product_id' => $tuna->id, 'receipt' => ['name' => 'NSCF ORIG', 'unit' => 'CS', 'pieces' => 48]]]);
        $this->assertSame($tuna->id, $this->matched(['name' => 'NSCF ORIG'])['product']['id']);
        $this->assertSame(1, ReceiptName::count());
    }

    public function test_a_delivery_still_saves_when_names_cannot_be_remembered(): void
    {
        DB::statement('drop table receipt_names');

        $this->assertTrue($this->matched([])['guess']);
        $this->postJson(route('deliveries.store'), [
            'received_at' => now()->toDateString(),
            'items' => [['product_id' => $this->coffee->id, 'quantity' => 48, 'unit_cost' => 20, 'receipt' => ['name' => 'NSCF', 'unit' => 'CS', 'pieces' => 24]]],
        ])->assertCreated();
        $this->assertEquals(48, $this->coffee->fresh()->stock);
    }
}
