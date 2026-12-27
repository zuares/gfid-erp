<?php

namespace Tests\Feature\Purchasing;

use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderSupplierCreateTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_an_active_supplier_without_creating_a_po(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner', 'employee_code' => 'OWNER-'.uniqid()]))
            ->postJson(route('master.suppliers.quick_store'), [
                'code' => ' po-new ',
                'name' => ' Supplier Baru ',
                'phone' => '08123456789',
                'email' => 'supplier@example.com',
                'address' => 'Jalan Supplier 1',
            ])
            ->assertCreated()
            ->assertJsonPath('created', true)
            ->assertJsonPath('supplier.code', 'PO-NEW')
            ->assertJsonPath('supplier.name', 'Supplier Baru');

        $this->assertDatabaseHas('suppliers', [
            'code' => 'PO-NEW', 'name' => 'Supplier Baru', 'type' => 'supplier',
            'active' => 1, 'email' => 'supplier@example.com', 'po_types' => null,
        ]);
        $this->assertDatabaseCount('purchase_orders', 0);
    }

    public function test_duplicate_code_returns_existing_supplier_without_overwriting_it(): void
    {
        $supplier = Supplier::create(['code' => 'PO-EXISTING', 'name' => 'Supplier Lama', 'active' => true]);

        $this->actingAs(User::factory()->create(['role' => 'owner', 'employee_code' => 'OWNER-'.uniqid()]))
            ->postJson(route('master.suppliers.quick_store'), [
                'code' => 'po-existing', 'name' => 'Nama Pengganti',
            ])
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('supplier.id', $supplier->id)
            ->assertJsonPath('supplier.name', 'Supplier Lama');

        $this->assertSame('Supplier Lama', $supplier->fresh()->name);
        $this->assertSame(1, Supplier::where('code', 'PO-EXISTING')->count());
    }

    public function test_invalid_fields_and_inactive_supplier_are_rejected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner', 'employee_code' => 'OWNER-'.uniqid()]))
            ->postJson(route('master.suppliers.quick_store'), [
                'code' => ' ', 'name' => '', 'email' => 'invalid-email',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'name', 'email']);

        Supplier::create(['code' => 'PO-INACTIVE', 'name' => 'Supplier Nonaktif', 'active' => false]);
        $this->postJson(route('master.suppliers.quick_store'), [
            'code' => 'PO-INACTIVE', 'name' => 'Supplier Baru',
        ])->assertUnprocessable()->assertJsonPath('ok', false);
    }

    public function test_supplier_form_is_separate_from_po_and_access_matches_the_endpoint(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'owner', 'employee_code' => 'OWNER-'.uniqid()]));
        $response = $this->get(route('purchasing.purchase_orders.create'))->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new \DOMXPath($dom);
        $this->assertSame(1, $xpath->query('//select[@name="supplier_id"]')->length);
        $this->assertSame(0, $xpath->query('//*[@id="po-supplier-suggest-dropdown"]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="po-supplier-search" and @role="combobox"]')->length);
        $this->assertSame(1, $xpath->query('//select[@id="po-supplier" and @tabindex="-1"]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="po-supplier-create-form"]')->length);
        $this->assertSame(0, $xpath->query('//form[@id="po-create-form"]//input[@name="code"]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="po-create-form"]//button[@id="po-supplier-add"]')->length);
        $this->assertSame(1, $xpath->query('//form[@id="po-create-form"]//button[@type="submit"]')->length);

        $this->actingAs(User::factory()->create(['role' => 'admin', 'employee_code' => 'ADMIN-'.uniqid()]));
        $this->get(route('purchasing.purchase_orders.create'))
            ->assertOk()->assertDontSee('id="po-supplier-add"', false);
        $this->postJson(route('master.suppliers.quick_store'), ['code' => 'DENIED', 'name' => 'Denied'])
            ->assertForbidden();
        $this->assertDatabaseMissing('suppliers', ['code' => 'DENIED']);
    }
}
