<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterItemBulkUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_update_all_items_matching_a_filter(): void
    {
        $owner = User::factory()->create([
            'role' => 'owner',
            'employee_code' => 'BULK-OWNER',
        ]);

        $material = Item::create([
            'code' => 'BULK-MATERIAL-001',
            'name' => 'Bulk Material',
            'unit' => 'pcs',
            'type' => 'material',
            'item_role' => 'raw_material',
            'is_stocked' => true,
            'hpp_behavior' => 'hpp',
            'default_allocation' => 'hpp',
            'active' => true,
        ]);
        Item::create([
            'code' => 'BULK-FG-001',
            'name' => 'Bulk Finished Good',
            'unit' => 'pcs',
            'type' => 'finished_good',
            'item_role' => 'finished_good',
            'is_stocked' => true,
            'hpp_behavior' => 'hpp',
            'default_allocation' => 'hpp',
            'active' => true,
        ]);

        $this->actingAs($owner)
            ->get(route('master.items.bulk_update_form', ['filter_type' => 'material']))
            ->assertOk()
            ->assertSee('Update Massal Item')
            ->assertSee('1 item');

        $this->actingAs($owner)
            ->post(route('master.items.bulk_update'), [
                'apply_all' => 1,
                'confirm_scope' => 1,
                'filter_type' => 'material',
                'action' => 'set_type',
                'bulk_type' => 'finished_good',
            ])
            ->assertRedirect(route('master.items.bulk_update_form', ['filter_type' => 'material']));

        $this->assertSame('finished_good', $material->fresh()->type);
        $this->assertTrue((bool) $material->fresh()->can_buy);
    }
}
