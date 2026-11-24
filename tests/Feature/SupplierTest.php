<?php

namespace Tests\Feature;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class SupplierTest extends TestCase
{
    use DatabaseTransactions;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['access_type' => 'FULL']);
        $this->token = JWTAuth::fromUser($this->user);
    }

    private function api(string $method, string $uri, array $data = [])
    {
        return $this->withToken($this->token)->json($method, '/api/suppliers'.$uri, $data);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'service' => 'Catering', 'company' => 'Tasty LLC '.Str::random(5), 'contact_person' => 'Sara Ali',
            'contact_number' => '+971 50 000 0000', 'email' => Str::lower(Str::random(8)).'@example.test', 'country' => 'UAE',
        ], $override);
    }

    public function test_a_supplier_can_be_created_shown_updated_and_archived(): void
    {
        $id = $this->api('POST', '', $this->payload(['company' => 'Alpha Hotels']))->assertCreated()
            ->assertJsonPath('data.company', 'Alpha Hotels')->assertJsonPath('data.status', 'active')->json('data.id');

        $this->api('GET', "/{$id}")->assertOk()->assertJsonPath('data.service', 'Catering');
        $this->api('PATCH', "/{$id}", ['country' => 'Oman', 'contact_number' => ''])->assertOk()
            ->assertJsonPath('data.country', 'Oman')->assertJsonPath('data.contact_number', null)->assertJsonPath('data.company', 'Alpha Hotels');

        $this->api('PATCH', "/{$id}/status", ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived');
        $this->api('PATCH', "/{$id}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.archived_at', null);
    }

    public function test_required_fields_and_unique_email_are_validated(): void
    {
        $this->api('POST', '', ['company' => 'No service'])->assertStatus(422)->assertJsonValidationErrors(['service', 'country']);

        $first = $this->payload();
        $this->api('POST', '', $first)->assertCreated();
        $this->api('POST', '', $this->payload(['email' => $first['email']]))->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->api('POST', '', $this->payload(['email' => null, 'contact_person' => null, 'contact_number' => null]))->assertCreated(); // optional fields
    }

    public function test_the_list_searches_filters_sorts_and_separates_archived(): void
    {
        $key = 'Zz'.Str::random(6);
        $a = $this->api('POST', '', $this->payload(['company' => "$key Bravo", 'service' => 'Printing', 'country' => 'UAE']))->json('data.id');
        $b = $this->api('POST', '', $this->payload(['company' => "$key Alpha", 'service' => 'Hotel', 'country' => 'Oman']))->json('data.id');
        $c = $this->api('POST', '', $this->payload(['company' => "$key Charlie", 'service' => 'Hotel', 'country' => 'UAE']))->json('data.id');
        $this->api('PATCH', "/{$c}/status", ['status' => 'archived']);

        $ids = fn ($response) => collect($response->json('data'))->pluck('id')->all();

        $this->assertSame([$b, $a], $ids($this->api('GET', "?search=$key&sort_by=company&sort_direction=asc")->assertOk()->assertJsonPath('pagination.total', 2)));
        $this->assertSame([$b], $ids($this->api('GET', "?search=$key&service[]=Hotel")));
        $this->assertSame([$a], $ids($this->api('GET', "?search=$key&country[]=UAE")));
        $this->assertSame([$c], $ids($this->api('GET', "?search=$key&status=archived")));
        $this->assertSame([$a], $ids($this->api('GET', '?search='.urlencode("$key Br"))));
    }

    public function test_search_treats_wildcards_literally_and_filters_endpoint_lists_options(): void
    {
        $this->api('POST', '', $this->payload(['company' => 'Plain Co', 'service' => 'Zebra Service', 'country' => 'Atlantis']));
        $this->api('GET', '?search=%25')->assertOk()->assertJsonPath('pagination.total', 0);

        $filters = $this->api('GET', '/filters')->assertOk();
        $this->assertContains('Zebra Service', $filters->json('data.services'));
        $this->assertContains('Atlantis', $filters->json('data.countries'));
    }

    public function test_tenants_are_isolated(): void
    {
        $other = Supplier::create(['service' => 'X', 'company' => 'Other tenant', 'country' => 'UAE', 'microsoft_tenant_id' => 'tenant-'.Str::random(6)]);
        $this->api('GET', "/{$other->id}")->assertNotFound();
    }

    public function test_permissions_are_enforced(): void
    {
        // The first request of the test decides the user (the JWT guard keeps it), so use the limited user only.
        $role = \App\Models\Role::create(['name' => 'no-suppliers-'.Str::random(6), 'label' => 'No suppliers']);
        $limited = User::factory()->create(['access_type' => 'R', 'role_id' => $role->id]);
        $this->token = JWTAuth::fromUser($limited);

        $this->api('GET', '')->assertForbidden();
        $role->permissions()->attach(\App\Models\Permission::where('name', 'suppliers.view')->value('id'));
        $this->api('GET', '')->assertOk();
        $this->api('POST', '', $this->payload())->assertForbidden();
    }

    private function csv(string $content): \Illuminate\Http\UploadedFile
    {
        return \Illuminate\Http\UploadedFile::fake()->createWithContent('suppliers.csv', $content);
    }

    public function test_import_reads_csv_with_flexible_headers_and_skips_bad_and_duplicate_rows(): void
    {
        $key = Str::random(6);
        $existing = Supplier::create(['service' => 'Hotel', 'company' => "Known $key", 'country' => 'UAE', 'email' => "known-$key@example.test"]);
        $csv = "\xEF\xBB\xBFService,Company Name,Contact Person,Phone,E-mail,Country\n"
            ."Catering,\"Alpha $key\",Sara,+971500000001,alpha-$key@example.test,UAE\n"          // ok
            ."Printing,Beta $key,,,,Oman\n"                                                        // ok, no optional fields
            ."Hotel,Gamma $key,Ali,,known-$key@example.test,UAE\n"                                 // email already exists
            ."Hotel,Known $key,Ali,,,UAE\n"                                                        // same company+service+country
            ."Catering,Delta $key,,,not-an-email,UAE\n"                                            // invalid email
            ."Catering,,,,,UAE\n"                                                                  // missing company
            ."Catering,Alpha $key,Sara,,,UAE\n"                                                    // duplicate inside the file
            .",,,,,\n";                                                                            // blank line is ignored

        $response = $this->withToken($this->token)->post('/api/suppliers/import', ['file' => $this->csv($csv)], ['Accept' => 'application/json'])->assertOk();

        $this->assertSame(7, $response->json('data.total_rows'));
        $this->assertSame(2, $response->json('data.created'));
        $this->assertSame(5, $response->json('data.skipped'));
        $this->assertEqualsCanonicalizing([4, 5, 6, 7, 8], collect($response->json('data.errors'))->pluck('row')->all());
        $this->assertSame('+971500000001', Supplier::where('company', "Alpha $key")->value('contact_number'));
        $this->assertSame(1, Supplier::where('company', "Alpha $key")->count());
        $this->assertNotNull($existing->fresh());
    }

    public function test_import_rejects_files_without_the_required_columns_and_wrong_types(): void
    {
        $this->withToken($this->token)->post('/api/suppliers/import', ['file' => $this->csv("Name,City\nA,B\n")], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Choose a column for: Service, Company, Country'));
        $this->withToken($this->token)->post('/api/suppliers/import', ['file' => \Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_the_template_can_be_imported_back_as_xlsx(): void
    {
        $raw = \Maatwebsite\Excel\Facades\Excel::raw(new \App\Exports\SuppliersTemplateExport, \Maatwebsite\Excel\Excel::XLSX);
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('suppliers.xlsx', $raw);
        Supplier::where('company', 'Example Catering LLC')->delete();

        $this->withToken($this->token)->post('/api/suppliers/import', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.created', 1);
        $this->assertSame('+971 50 000 0000', Supplier::where('company', 'Example Catering LLC')->value('contact_number'));
    }

    public function test_export_uses_the_current_filters_and_the_import_columns(): void
    {
        \Maatwebsite\Excel\Facades\Excel::fake();
        $key = Str::random(6);
        Supplier::create(['service' => 'Hotel', 'company' => "Exp A $key", 'country' => 'UAE']);
        Supplier::create(['service' => 'Printing', 'company' => "Exp B $key", 'country' => 'UAE']);

        $this->api('GET', "/export?search=$key&service[]=Hotel")->assertOk();

        \Maatwebsite\Excel\Facades\Excel::assertDownloaded('suppliers-'.now()->timezone('Asia/Dubai')->format('Y-m-d').'.xlsx', function (\App\Exports\SuppliersExport $export) use ($key) {
            $rows = $export->query()->get();

            return $rows->count() === 1 && $rows->first()->company === "Exp A $key"
                && array_slice($export->headings(), 0, 6) === \App\Exports\SuppliersExport::HEADINGS;
        });
    }

    public function test_import_and_export_need_their_permissions(): void
    {
        $role = \App\Models\Role::create(['name' => 'viewer-'.Str::random(6), 'label' => 'Viewer']);
        $role->permissions()->attach(\App\Models\Permission::where('name', 'suppliers.view')->value('id'));
        $this->token = JWTAuth::fromUser(User::factory()->create(['access_type' => 'R', 'role_id' => $role->id]));

        $this->api('GET', '/export')->assertForbidden();
        $this->api('GET', '/import-template')->assertForbidden();
        $this->withToken($this->token)->post('/api/suppliers/import', ['file' => $this->csv("Service,Company,Country\nA,B,C\n")], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_the_preview_lists_every_column_with_samples_and_a_suggestion(): void
    {
        $csv = "Vendor Name,Type of work,Boss,Tel,Notes,Nation\nAcme,Hotel,Sam,+971111,keep,UAE\nBeta,Printing,,+971222,,Oman\n,,,,,\n";
        $response = $this->withToken($this->token)->post('/api/suppliers/import/preview', ['file' => $this->csv($csv)], ['Accept' => 'application/json'])->assertOk();

        $columns = $response->json('data.columns');
        $this->assertCount(6, $columns);
        $this->assertSame(['index' => 0, 'name' => 'Vendor Name', 'samples' => ['Acme', 'Beta'], 'suggested' => null], $columns[0]);
        $this->assertSame(['+971111', '+971222'], $columns[3]['samples']);
        $this->assertSame(2, $response->json('data.total_rows'));
        $this->assertSame(['service', 'company', 'contact_person', 'contact_number', 'email', 'country'], collect($response->json('data.fields'))->pluck('key')->all());
    }

    public function test_import_uses_the_column_mapping_chosen_by_the_user(): void
    {
        $key = Str::random(6);
        $csv = "Vendor Name,Type of work,Boss,Tel,Notes,Nation\nAcme $key,Hotel,Sam,+971111,keep,UAE\nBeta $key,Printing,,+971222,,Oman\n";
        $mapping = ['company' => 0, 'service' => 1, 'contact_person' => 2, 'contact_number' => 3, 'email' => null, 'country' => 5];

        $this->withToken($this->token)->post('/api/suppliers/import', ['file' => $this->csv($csv), 'mapping' => json_encode($mapping)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.created', 2);

        $acme = Supplier::where('company', "Acme $key")->firstOrFail();
        $this->assertSame(['Hotel', 'Sam', '+971111', 'UAE'], [$acme->service, $acme->contact_person, $acme->contact_number, $acme->country]);
    }

    public function test_an_invalid_or_incomplete_mapping_is_rejected(): void
    {
        $csv = "A,B,C\n1,2,3\n";
        $post = fn (array $mapping) => $this->withToken($this->token)->post('/api/suppliers/import', ['file' => $this->csv($csv), 'mapping' => json_encode($mapping)], ['Accept' => 'application/json']);

        $post(['company' => 0, 'service' => 1])->assertStatus(422)->assertJsonPath('message', 'Choose a column for: Country.');
        $post(['company' => 0, 'service' => 0, 'country' => 2])->assertStatus(422)->assertJsonPath('message', 'One column cannot be used for two fields.');
        $post(['company' => 0, 'service' => 1, 'country' => 9])->assertStatus(422)->assertJsonPath('message', 'The column choice is not valid. Upload the file again.');
        $post(['company' => 0, 'service' => 1, 'country' => 2, 'status' => 1])->assertStatus(422); // unknown field
        $this->assertSame(0, Supplier::where('company', '1')->count());
    }
}
