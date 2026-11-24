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
}
