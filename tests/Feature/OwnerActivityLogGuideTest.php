<?php

namespace Tests\Feature;

use App\Support\ActivityPageGuide;
use Tests\TestCase;

class OwnerActivityLogGuideTest extends TestCase
{
    public function test_page_labels_use_registered_routes_and_hide_query_strings(): void
    {
        $guide = new ActivityPageGuide;

        $this->assertSame('Stok Barang', $guide->label('https://greatfit.id/inventory/stocks/items?token=private'));
        $this->assertSame('Quality Control', $guide->label('/production/qc'));
        $this->assertSame('/production/qc', $guide->path('/production/qc?search=private'));
        $this->assertSame('Kolom input', $guide->clickLabel('Input Field (text) (input#search)'));
        $this->assertSame('Simpan', $guide->clickLabel('Simpan (button#save)'));
        $this->assertSame('Elemen tanpa nama', $guide->clickLabel(null));
    }

    public function test_role_shortcuts_are_registered_get_pages(): void
    {
        $guide = new ActivityPageGuide;

        foreach (['admin', 'operating', 'owner'] as $role) {
            $shortcuts = $guide->shortcuts($role);
            $this->assertNotEmpty($shortcuts);
            foreach ($shortcuts as $shortcut) {
                $route = app('router')->getRoutes()->getByName($shortcut['name']);
                $this->assertContains('GET', $route->methods());
                $this->assertSame([], $route->parameterNames());
            }
        }
        $this->assertContains('production.qc.index', array_column($guide->shortcuts('operating'), 'name'));
        $this->assertContains('owner.activity-logs.index', array_column($guide->shortcuts('owner'), 'name'));
    }
    public function test_summary_respects_user_and_role_filters(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        \Illuminate\Support\Facades\Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('role');
        });
        $migration = require database_path('migrations/2026_07_18_033738_create_user_activity_logs_table.php');
        $migration->up();

        \Illuminate\Support\Facades\DB::table('users')->insert([
            ['id' => 1, 'name' => 'Admin Test', 'role' => 'admin'],
            ['id' => 2, 'name' => 'Operating Test', 'role' => 'operating'],
        ]);
        foreach ([
            [1, 'admin', 'visit', '/inventory/stocks/items?x=1'],
            [1, 'admin', 'click', '/inventory/stocks/items'],
            [2, 'operating', 'visit', '/production/qc'],
        ] as [$id, $role, $action, $url]) {
            \App\Models\UserActivityLog::create([
                'user_id' => $id, 'role' => $role, 'action' => $action, 'url' => $url,
            ]);
        }

        $request = \Illuminate\Http\Request::create('/owner/activity-logs', 'GET', [
            'role' => 'admin', 'user_id' => '1',
        ]);
        $view = (new \App\Http\Controllers\Owner\ActivityLogController)->index($request, new ActivityPageGuide);
        $data = $view->getData();

        $this->assertSame(['visits' => 1, 'clicks' => 1, 'users' => 1, 'total' => 2], $data['summary']);
        $this->assertSame('Stok Barang', $data['topPages']->first()['label']);
        $this->assertSame(2, $data['logs']->total());
        $this->assertSame('admin', $data['shortcutRole']);

        view()->getFinder()->prependLocation(base_path('tests/Fixtures/views'));
        view()->getFinder()->flush();
        app()->instance('request', $request);
        $html = $view->render();
        $this->assertStringContainsString('Stok Barang', $html);
        $this->assertStringContainsString('Admin Test', $html);
        $this->assertStringContainsString('Mengklik', $html);

        $emptyRequest = \Illuminate\Http\Request::create('/owner/activity-logs', 'GET', [
            'role' => 'admin', 'user_id' => '2',
        ]);
        app()->instance('request', $emptyRequest);
        $emptyView = (new \App\Http\Controllers\Owner\ActivityLogController)->index($emptyRequest, new ActivityPageGuide);
        $emptyHtml = $emptyView->render();
        $this->assertStringContainsString('Tidak ada aktivitas yang cocok dengan filter ini.', $emptyHtml);
        $this->assertStringContainsString('Lihat semua aktivitas pengguna ini', $emptyHtml);

    }

    public function test_activity_log_blade_compiles_to_valid_php(): void
    {
        $source = file_get_contents(resource_path('views/owner/activity-logs/index.blade.php'));
        $compiled = app('blade.compiler')->compileString($source);

        // Parsing catches unmatched Blade directives that view:cache alone misses.
        $tokens = token_get_all($compiled, TOKEN_PARSE);
        $this->assertNotEmpty($tokens);
    }

}
