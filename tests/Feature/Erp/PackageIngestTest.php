<?php

namespace Tests\Feature\Erp;

use App\Domain\Erp\PackageFormat;
use App\Domain\Erp\PackageSignature;
use App\Models\ErpSource;
use App\Models\Organization;
use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PackageIngestTest extends TestCase
{
    use RefreshDatabase;

    private ErpSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $org = Organization::create(['name' => 'Test org', 'tax_id' => '4600000000000', 'is_default' => true]);
        $this->source = ErpSource::create(['organization_id' => $org->id, 'code' => 'pantheon', 'name' => 'PANTHEON', 'driver' => 'connector']);
        PackageSignature::storeConfig($this->source, ['secret' => 'test-secret']);
    }

    private function send(array $package, ?string $secret = 'test-secret', ?string $nonce = null)
    {
        $body = json_encode($package);
        $nonce ??= bin2hex(random_bytes(8));
        $ts = now()->toIso8601String();
        $sig = hash_hmac('sha256', $ts."\n".$nonce."\n".$body, (string) $secret);

        return $this->call('POST', '/api/v1/erp/pantheon/packages', [], [], [], [
            'HTTP_'.strtoupper(str_replace('-', '_', PackageFormat::SIGNATURE_HEADER)) => $sig,
            'HTTP_'.strtoupper(str_replace('-', '_', PackageFormat::NONCE_HEADER)) => $nonce,
            'HTTP_'.strtoupper(str_replace('-', '_', PackageFormat::TIMESTAMP_HEADER)) => $ts,
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function package(int $seq = 1, string $id = 'p-1'): array
    {
        return [
            'source' => 'pantheon', 'package_id' => $id, 'sequence' => $seq,
            'records' => [
                ['entity' => 'partner', 'source_id' => '100', 'payload' => ['name' => 'Vesna d.o.o.', 'tax_id' => '4601234567890', 'is_supplier' => true]],
                ['entity' => 'fx_rate', 'source_id' => '2026-12-15-USD', 'payload' => ['date' => '2026-12-15', 'currency' => 'USD', 'rate_to_bam' => '1.84500000']],
                ['entity' => 'invoice_in', 'source_id' => '555', 'payload' => ['number' => '26-3000-000125', 'gross_amount' => '1234.56']],
            ],
        ];
    }

    public function test_potpisan_paket_se_prima_i_partner_se_mapira(): void
    {
        $this->send($this->package())->assertStatus(201)->assertJsonPath('new_records', 3);

        $this->assertDatabaseHas('partners', ['erp_source_id' => '100', 'tax_id' => '4601234567890']);
        $this->assertDatabaseHas('fx_rates', ['currency' => 'USD', 'source' => 'erp']);
        $this->assertDatabaseHas('erp_records', ['entity' => 'invoice_in', 'map_status' => 'pending']);
        $this->assertSame(1, $this->source->fresh()->last_sequence);
    }

    public function test_ponovljen_paket_ne_pravi_duplikate(): void
    {
        $this->send($this->package())->assertStatus(201);
        $this->send($this->package())->assertStatus(200)->assertJsonPath('status', 'duplicate');
        $this->send($this->package(2, 'p-2'))->assertStatus(201)->assertJsonPath('new_records', 0)->assertJsonPath('skipped_records', 3);

        $this->assertSame(1, Partner::count());
    }

    public function test_pogresan_potpis_i_ponovljen_nonce_se_odbijaju(): void
    {
        $this->send($this->package(), 'pogresna-tajna')->assertStatus(401);
        $this->send($this->package(), 'test-secret', 'isti-nonce')->assertStatus(201);
        $this->send($this->package(2, 'p-2'), 'test-secret', 'isti-nonce')->assertStatus(401);
    }

    public function test_neispravan_paket_se_odbija_sa_porukom(): void
    {
        $bad = $this->package();
        $bad['records'][0]['entity'] = 'nepoznato';
        $this->send($bad)->assertStatus(422)->assertJsonFragment(['error' => "Zapis 0: nepoznat entitet 'nepoznato'."]);
    }

    public function test_razlika_u_jib_u_ostaje_vidljiva(): void
    {
        Partner::create(['organization_id' => $this->source->organization_id, 'name' => 'Vesna d.o.o.', 'normalized_name' => 'vesna d.o.o.', 'tax_id' => '4609999999999', 'erp_source_id' => '100']);
        $this->send($this->package())->assertStatus(201);

        $this->assertDatabaseHas('erp_discrepancies', ['field' => 'tax_id', 'app_value' => '4609999999999', 'erp_value' => '4601234567890', 'status' => 'open']);
        $this->assertSame('4609999999999', Partner::first()->tax_id, 'ERP ne mijenja tiho JIB u aplikaciji');
    }
}
