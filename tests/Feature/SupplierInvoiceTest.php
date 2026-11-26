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
        return array_merge(['invoice_number' => 'INV-'.Str::upper(Str::random(5)), 'invoice_date' => '2026-11-01', 'due_date' => '2026-11-30', 'amount' => 1500.5, 'currency' => 'aed'], $override);
    }

    public function test_an_invoice_can_be_added_read_edited_paid_and_cancelled(): void
    {
        $id = $this->api('POST', $this->url(), $this->body(['invoice_number' => 'A-1', 'notes' => ' first ']))->assertCreated()
            ->assertJsonPath('data.status', 'unpaid')->assertJsonPath('data.currency', 'AED')->assertJsonPath('data.amount', 1500.5)->assertJsonPath('data.notes', 'first')->json('data.id');

        $this->api('GET', $this->url("/{$id}"))->assertOk()->assertJsonPath('data.invoice_number', 'A-1');
        $this->api('PATCH', $this->url("/{$id}"), ['amount' => 2000, 'notes' => ''])->assertOk()->assertJsonPath('data.amount', 2000)->assertJsonPath('data.notes', null)->assertJsonPath('data.invoice_number', 'A-1');

        $this->api('PATCH', $this->url("/{$id}"), ['status' => 'paid', 'paid_at' => '2026-11-10'])->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.paid_at', '2026-11-10');
        $this->api('PATCH', $this->url("/{$id}"), ['status' => 'unpaid'])->assertOk()->assertJsonPath('data.paid_at', null); // paid date only exists while paid
        $this->api('PATCH', $this->url("/{$id}"), ['status' => 'cancelled'])->assertOk()->assertJsonPath('data.display_status', 'cancelled');
    }

    public function test_paid_without_a_date_uses_today_and_validation_rules_apply(): void
    {
        $this->api('POST', $this->url(), $this->body(['status' => 'paid']))->assertCreated()->assertJsonPath('data.paid_at', now()->toDateString());

        $this->api('POST', $this->url(), [])->assertStatus(422)->assertJsonValidationErrors(['invoice_number', 'invoice_date', 'amount', 'currency']);
        $this->api('POST', $this->url(), $this->body(['due_date' => '2026-10-01']))->assertStatus(422)->assertJsonValidationErrors(['due_date']);
        $this->api('POST', $this->url(), $this->body(['amount' => -5]))->assertStatus(422)->assertJsonValidationErrors(['amount']);
        $this->api('POST', $this->url(), $this->body(['currency' => 'DIRHAM']))->assertStatus(422)->assertJsonValidationErrors(['currency']);
    }

    public function test_the_invoice_number_is_unique_per_supplier_only(): void
    {
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'DUP']))->assertCreated();
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'DUP']))->assertStatus(422)->assertJsonValidationErrors(['invoice_number']);

        $other = Supplier::create(['service' => 'X', 'company' => 'Other '.Str::random(5), 'country' => 'UAE', 'microsoft_tenant_id' => $this->user->microsoft_tenant_id]);
        $this->api('POST', "/api/suppliers/{$other->id}/invoices", $this->body(['invoice_number' => 'DUP']))->assertCreated();
    }

    public function test_the_list_shows_overdue_and_totals_per_currency_without_cancelled(): void
    {
        $past = now()->subDays(10)->toDateString();
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'O1', 'invoice_date' => now()->subDays(40)->toDateString(), 'due_date' => $past, 'amount' => 100]))->assertCreated();
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'U1', 'due_date' => now()->addDays(10)->toDateString(), 'amount' => 50]))->assertCreated();
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'P1', 'status' => 'paid', 'amount' => 25]))->assertCreated();
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'E1', 'currency' => 'EUR', 'amount' => 10]))->assertCreated();
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'C1', 'status' => 'cancelled', 'amount' => 9999]))->assertCreated();

        $response = $this->api('GET', $this->url())->assertOk();
        $statuses = collect($response->json('data.invoices'))->pluck('display_status', 'invoice_number')->all();
        $this->assertEquals(['O1' => 'overdue', 'U1' => 'unpaid', 'P1' => 'paid', 'E1' => 'unpaid', 'C1' => 'cancelled'], $statuses);

        $summary = collect($response->json('data.summary'))->keyBy('currency');
        $this->assertEquals(['outstanding' => 150.0, 'overdue' => 100.0, 'paid' => 25.0, 'count' => 3], collect($summary['AED'])->only(['outstanding', 'overdue', 'paid', 'count'])->all());
        $this->assertEquals(10.0, $summary['EUR']['outstanding']);

        $this->assertSame(['O1'], collect($this->api('GET', $this->url('?status=overdue'))->json('data.invoices'))->pluck('invoice_number')->all());
    }

    public function test_several_files_are_stored_privately_downloaded_added_and_removed(): void
    {
        $pdf = UploadedFile::fake()->createWithContent('Invoice 5.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $png = UploadedFile::fake()->image('proof.png', 20, 20);
        $response = $this->withToken($this->token)->post($this->url(), $this->body(['invoice_number' => 'F1']) + ['files' => [$pdf, $png]], ['Accept' => 'application/json'])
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

    public function test_files_of_one_invoice_cannot_be_read_through_another(): void
    {
        $a = $this->withToken($this->token)->post($this->url(), $this->body(['invoice_number' => 'A']) + ['files' => [UploadedFile::fake()->image('a.png', 5, 5)]], ['Accept' => 'application/json'])->json('data');
        $b = $this->api('POST', $this->url(), $this->body(['invoice_number' => 'B']))->json('data.id');

        $this->withToken($this->token)->get($this->url("/{$b}/files/{$a['files'][0]['id']}"))->assertNotFound();
        $this->api('DELETE', $this->url("/{$b}/files/{$a['files'][0]['id']}"))->assertNotFound();
    }

    public function test_only_pdf_and_images_are_accepted_and_the_file_count_is_limited(): void
    {
        $bad = UploadedFile::fake()->createWithContent('run.exe', 'MZ...');
        $this->withToken($this->token)->post($this->url(), $this->body() + ['files' => [$bad]], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['files.0']);
        $this->assertSame(0, $this->supplier->invoices()->count());

        $many = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.png", 5, 5), range(1, 11));
        $this->withToken($this->token)->post($this->url(), $this->body() + ['files' => $many], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors(['files']);
        $this->assertSame(0, $this->supplier->invoices()->count());
    }

    public function test_an_archived_supplier_keeps_its_invoices_but_gets_no_new_ones(): void
    {
        $this->api('POST', $this->url(), $this->body(['invoice_number' => 'KEEP']))->assertCreated();
        $this->supplier->update(['status' => 'archived']);

        $this->api('GET', $this->url())->assertOk()->assertJsonCount(1, 'data.invoices');
        $this->api('POST', $this->url(), $this->body())->assertStatus(422);
    }

    public function test_other_tenants_are_blocked(): void
    {
        $foreign = Supplier::create(['service' => 'X', 'company' => 'Foreign', 'country' => 'UAE', 'microsoft_tenant_id' => 'tenant-'.Str::random(6)]);
        $this->api('GET', "/api/suppliers/{$foreign->id}/invoices")->assertNotFound();
        $this->api('POST', "/api/suppliers/{$foreign->id}/invoices", $this->body())->assertNotFound();
    }

    public function test_missing_permissions_are_blocked(): void
    {
        // The JWT guard keeps the first user of a test, so only the limited user calls the API here.
        $role = Role::create(['name' => 'inv-viewer-'.Str::random(6), 'label' => 'Viewer']);
        $role->permissions()->attach(Permission::where('name', 'supplier_invoices.view')->value('id'));
        $this->token = JWTAuth::fromUser(User::factory()->create(['access_type' => 'R', 'role_id' => $role->id, 'microsoft_tenant_id' => $this->user->microsoft_tenant_id]));

        $this->api('GET', $this->url())->assertOk();
        $this->api('POST', $this->url(), $this->body())->assertForbidden();
        $this->api('PATCH', $this->url('/1'), ['amount' => 1])->assertForbidden();
    }
}
