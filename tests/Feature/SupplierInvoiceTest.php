<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class SupplierInvoiceTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $token;

    private Supplier $supplier;

    /** @var list<string> files written during the test */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->user);
        $this->supplier = Supplier::create(['service' => 'Catering', 'company' => 'Inv Co '.Str::random(5), 'country' => 'UAE', 'microsoft_tenant_id' => $this->user->microsoft_tenant_id]);
    }

    protected function tearDown(): void
    {
        foreach (\App\Models\SupplierInvoiceFile::pluck('file_path') as $path) {
            Storage::disk('local')->delete($path);
        }
        parent::tearDown();
    }

    private function url(string $suffix = ''): string
    {
        return "/api/suppliers/{$this->supplier->id}/invoices".$suffix;
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, $uri, $data);
    }

    private function body(array $override = []): array
    {
        return array_merge(['invoice_number' => 'INV-'.Str::upper(Str::random(5)), 'client' => 'SAJA', 'invoice_date' => '2026-11-01', 'due_date' => '2026-11-30', 'amount' => 1500.5, 'currency' => 'aed', 'notes' => 'Test note'], $override);
    }

    /** Creates an invoice (files and a note are required, so it goes out as a multipart form). */
    private function create(array $override = [], ?int $supplierId = null, ?array $files = null)
    {
        $files ??= [UploadedFile::fake()->image('doc.png', 10, 10)];

        return $this->withToken($this->token)->post('/api/suppliers/'.($supplierId ?? $this->supplier->id).'/invoices', $this->body($override) + ['files' => $files], ['Accept' => 'application/json']);
    }

    public function test_an_invoice_can_be_added_read_edited_and_deleted(): void
    {
        $id = $this->create(['invoice_number' => 'A-1', 'notes' => ' first ', 'client' => 'Lilly'])->assertCreated()
            ->assertJsonPath('data.client', 'Lilly')->assertJsonPath('data.currency', 'AED')->assertJsonPath('data.amount', 1500.5)->assertJsonPath('data.notes', 'first')->assertJsonMissingPath('data.status')->json('data.id');
        $path = \App\Models\SupplierInvoiceFile::where('supplier_invoice_id', $id)->value('file_path');

        $this->api('GET', $this->url("/{$id}"))->assertOk()->assertJsonPath('data.invoice_number', 'A-1');
        $this->api('PATCH', $this->url("/{$id}"), ['amount' => 2000, 'client' => 'NOVO'])->assertOk()->assertJsonPath('data.amount', 2000)->assertJsonPath('data.client', 'NOVO')->assertJsonPath('data.invoice_number', 'A-1');
        $this->api('PATCH', $this->url("/{$id}"), ['notes' => ''])->assertStatus(422)->assertJsonValidationErrors(['notes']);

        $this->api('DELETE', $this->url("/{$id}"))->assertOk();
        $this->assertSame(0, $this->supplier->invoices()->count());
        Storage::disk('local')->assertMissing($path);
    }

    public function test_client_files_and_note_are_required_and_the_rules_apply(): void
    {
        $this->api('POST', $this->url(), [])->assertStatus(422)->assertJsonValidationErrors(['invoice_number', 'client', 'invoice_date', 'amount', 'currency', 'notes', 'files']);
        $this->create(['client' => 'Other'])->assertStatus(422)->assertJsonValidationErrors(['client']);
        $this->create(['notes' => ''])->assertStatus(422)->assertJsonValidationErrors(['notes']);
        $this->withToken($this->token)->post($this->url(), $this->body(), ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['files']);
        $this->create(['due_date' => '2026-10-01'])->assertStatus(422)->assertJsonValidationErrors(['due_date']);
        $this->create(['amount' => -5])->assertStatus(422)->assertJsonValidationErrors(['amount']);
        $this->create(['currency' => 'DIRHAM'])->assertStatus(422)->assertJsonValidationErrors(['currency']);
        $this->assertSame(0, $this->supplier->invoices()->count());
    }

    public function test_the_invoice_number_is_unique_per_supplier_only(): void
    {
        $this->create(['invoice_number' => 'DUP'])->assertCreated();
        $this->create(['invoice_number' => 'DUP'])->assertStatus(422)->assertJsonValidationErrors(['invoice_number']);

        $other = Supplier::create(['service' => 'X', 'company' => 'Other '.Str::random(5), 'country' => 'UAE', 'microsoft_tenant_id' => $this->user->microsoft_tenant_id]);
        $this->create(['invoice_number' => 'DUP'], $other->id)->assertCreated();
    }

    public function test_the_list_filters_by_client_and_totals_per_currency(): void
    {
        $this->create(['invoice_number' => 'S1', 'client' => 'SAJA', 'amount' => 100])->assertCreated();
        $this->create(['invoice_number' => 'S2', 'client' => 'SAJA', 'amount' => 50])->assertCreated();
        $this->create(['invoice_number' => 'N1', 'client' => 'NOVO', 'currency' => 'EUR', 'amount' => 10])->assertCreated();

        $response = $this->api('GET', $this->url())->assertOk();
        $this->assertCount(3, $response->json('data.invoices'));
        $summary = collect($response->json('data.summary'))->keyBy('currency');
        $this->assertEquals(['total' => 150.0, 'count' => 2], collect($summary['AED'])->only(['total', 'count'])->all());
        $this->assertEquals(10.0, $summary['EUR']['total']);

        $this->assertSame(['N1'], collect($this->api('GET', $this->url('?client=NOVO'))->json('data.invoices'))->pluck('invoice_number')->all());
    }

    public function test_several_files_are_stored_privately_downloaded_added_and_removed(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('Invoice 5.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $png = UploadedFile::fake()->image('proof.png', 20, 20);
        $response = $this->create(['invoice_number' => 'F1'], null, [$pdf, $png])
            ->assertCreated()->assertJsonCount(2, 'data.files')->assertJsonPath('data.files.0.name', 'Invoice 5.pdf')->assertJsonPath('data.files.0.mime', 'application/pdf')->assertJsonPath('data.files.1.name', 'proof.png');
        $id = $response->json('data.id');
        [$first, $second] = $response->json('data.files');

        $paths = \App\Models\SupplierInvoiceFile::where('supplier_invoice_id', $id)->pluck('file_path')->all();
        foreach ($paths as $path) {
            Storage::disk('local')->assertExists($path);
        }
        $this->assertStringNotContainsString('file_path', json_encode($response->json()));

        $download = $this->withToken($this->token)->get($this->url("/{$id}/files/{$first['id']}"))->assertOk();
        $this->assertStringContainsString('attachment', $download->headers->get('Content-Disposition'));
        $this->assertStringContainsString('Invoice 5.pdf', $download->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('inline', $this->withToken($this->token)->get($this->url("/{$id}/files/{$second['id']}?inline=1"))->headers->get('Content-Disposition'));

        $more = [UploadedFile::fake()->createWithContent('contract.pdf', "%PDF-1.4\n%%EOF"), UploadedFile::fake()->image('scan.jpg', 10, 10)];
        $this->withToken($this->token)->post($this->url("/{$id}/files"), ['files' => $more], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(4, 'data.files');

        $this->api('DELETE', $this->url("/{$id}/files/{$first['id']}"))->assertOk()->assertJsonCount(3, 'data.files');
        Storage::disk('local')->assertMissing($paths[0]);
        $this->withToken($this->token)->get($this->url("/{$id}/files/{$first['id']}"))->assertNotFound();
        $this->assertCount(3, $this->api('GET', $this->url("/{$id}"))->json('data.files'));
    }

    public function test_the_last_file_of_an_invoice_cannot_be_removed(): void
    {
        $invoice = $this->create(['invoice_number' => 'ONE'])->json('data');
        $this->api('DELETE', $this->url("/{$invoice['id']}/files/{$invoice['files'][0]['id']}"))->assertStatus(422);
        $this->assertCount(1, $this->api('GET', $this->url("/{$invoice['id']}"))->json('data.files'));
    }

    public function test_files_of_one_invoice_cannot_be_read_through_another(): void
    {
        $a = $this->create(['invoice_number' => 'A'])->json('data');
        $b = $this->create(['invoice_number' => 'B'])->json('data.id');

        $this->withToken($this->token)->get($this->url("/{$b}/files/{$a['files'][0]['id']}"))->assertNotFound();
        $this->api('DELETE', $this->url("/{$b}/files/{$a['files'][0]['id']}"))->assertNotFound();
    }

    public function test_only_pdf_and_images_are_accepted_and_the_file_count_is_limited(): void
    {
        $bad = UploadedFile::fake()->createWithContent('run.exe', 'MZ...');
        $this->create([], null, [$bad])->assertStatus(422)->assertJsonValidationErrors(['files.0']);
        $this->assertSame(0, $this->supplier->invoices()->count());

        $many = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.png", 5, 5), range(1, 11));
        $this->create([], null, $many)->assertStatus(422)->assertJsonValidationErrors(['files']);
        $this->assertSame(0, $this->supplier->invoices()->count());
    }

    public function test_an_archived_supplier_keeps_its_invoices_but_gets_no_new_ones(): void
    {
        $this->create(['invoice_number' => 'KEEP'])->assertCreated();
        $this->supplier->update(['status' => 'archived']);

        $this->api('GET', $this->url())->assertOk()->assertJsonCount(1, 'data.invoices');
        $this->create()->assertStatus(422);
    }

    public function test_other_tenants_are_blocked(): void
    {
        $foreign = Supplier::create(['service' => 'X', 'company' => 'Foreign', 'country' => 'UAE', 'microsoft_tenant_id' => 'tenant-'.Str::random(6)]);
        $this->api('GET', "/api/suppliers/{$foreign->id}/invoices")->assertNotFound();
        $this->create([], $foreign->id)->assertNotFound();
    }

    public function test_missing_permissions_are_blocked(): void
    {
        // The JWT guard keeps the first user of a test, so only the limited user calls the API here.
        $role = Role::create(['name' => 'inv-viewer-'.Str::random(6), 'label' => 'Viewer']);
        $role->permissions()->attach(Permission::where('name', 'supplier_invoices.view')->value('id'));
        $this->token = JWTAuth::fromUser(User::factory()->create(['access_type' => 'R', 'role_id' => $role->id, 'microsoft_tenant_id' => $this->user->microsoft_tenant_id]));

        $this->api('GET', $this->url())->assertOk();
        $this->create()->assertForbidden();
        $this->api('PATCH', $this->url('/1'), ['amount' => 1])->assertForbidden();
    }
}
