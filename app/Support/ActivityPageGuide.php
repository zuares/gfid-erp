<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ActivityPageGuide
{
    /** Halaman daftar dan dashboard yang aman dibuka melalui GET. */
    private const PAGES = [
        'dashboard' => ['Dashboard', 'dashboard'],
        'inventory.stocks.items' => ['Stok Barang', 'inventory'],
        'inventory.stock_card.index' => ['Kartu Stok', 'inventory'],
        'inventory.warehouse_intelligence' => ['Analisis Gudang', 'inventory'],
        'purchasing.purchase_requests.index' => ['Permintaan Pembelian', 'purchasing'],
        'purchasing.purchase_orders.index' => ['Pesanan Pembelian', 'purchasing'],
        'sales.shipments.report' => ['Laporan Pengiriman Penjualan', 'sales'],
        'marketplace.orders' => ['Pesanan Marketplace', 'marketplace'],
        'marketplace.fulfillment' => ['Fulfillment Marketplace', 'marketplace'],
        'marketplace.profit' => ['Profit Marketplace', 'marketplace'],
        'production.dashboard' => ['Dashboard Produksi', 'production'],
        'production.cutting_jobs.index' => ['Pekerjaan Cutting', 'production'],
        'production.qc.index' => ['Quality Control', 'production'],
        'production.sewing.pickups.index' => ['Pengambilan Jahit', 'production'],
        'production.sewing.returns.index' => ['Hasil Jahit', 'production'],
        'production.finishing_jobs.index' => ['Finishing', 'production'],
        'production.packing_jobs.index' => ['Packing Produksi', 'production'],
        'production.log.index' => ['Log Produksi', 'production'],
        'accounting.cash-basis-report.index' => ['Laporan Kas', 'accounting'],
        'owner.activity-logs.index' => ['Log Aktivitas User', 'owner'],
        'owner.access-control.index' => ['Hak Akses Pengguna', 'owner'],
    ];

    private const SHORTCUTS = [
        'admin' => [
            'purchasing.purchase_requests.index', 'purchasing.purchase_orders.index',
            'inventory.stocks.items', 'inventory.stock_card.index', 'marketplace.orders',
            'marketplace.fulfillment', 'sales.shipments.report',
        ],
        'operating' => [
            'production.dashboard', 'production.cutting_jobs.index', 'production.qc.index',
            'production.sewing.pickups.index', 'production.sewing.returns.index',
            'production.finishing_jobs.index', 'production.packing_jobs.index',
            'inventory.stocks.items',
        ],
        'owner' => [
            'dashboard', 'production.dashboard', 'inventory.warehouse_intelligence',
            'marketplace.profit', 'accounting.cash-basis-report.index',
            'owner.activity-logs.index', 'owner.access-control.index',
        ],
    ];

    private array $labelsByPath = [];

    public function shortcuts(string $role): array
    {
        $items = [];
        foreach (self::SHORTCUTS[$role] ?? [] as $name) {
            if (Route::has($name)) {
                [$label, $module] = self::PAGES[$name];
                $items[] = compact('name', 'label', 'module');
            }
        }

        return $items;
    }

    public function path(?string $url): string
    {
        $path = parse_url($url ?? '', PHP_URL_PATH);

        return is_string($path) && $path !== '' ? '/'.ltrim($path, '/') : '/';
    }

    public function label(?string $url): string
    {
        $path = $this->path($url);
        if (isset($this->labelsByPath[$path])) {
            return $this->labelsByPath[$path];
        }

        try {
            $route = Route::getRoutes()->match(Request::create($path, 'GET'));
            $name = $route->getName() ?? '';
            if (isset(self::PAGES[$name])) {
                return $this->labelsByPath[$path] = self::PAGES[$name][0];
            }

            // Detail dan formulir memakai nama halaman induk jika tersedia.
            $parent = preg_replace('/\.(show|edit|create|index)$/', '', $name);
            foreach (self::PAGES as $page => [$label]) {
                if ($parent !== $name && $parent === preg_replace('/\.index$/', '', $page)) {
                    $suffix = str_ends_with($name, '.show') ? ' — Detail' :
                        (str_ends_with($name, '.edit') ? ' — Ubah' : (str_ends_with($name, '.create') ? ' — Baru' : ''));
                    return $this->labelsByPath[$path] = $label.$suffix;
                }
            }
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            // URL lama atau halaman yang sudah tidak terdaftar.
        }

        $segments = array_values(array_filter(explode('/', $path), fn ($part) => $part !== '' && !ctype_digit($part)));
        $last = end($segments);
        $label = $last ? ucfirst(str_replace(['-', '_'], ' ', $last)) : 'Halaman utama';

        return $this->labelsByPath[$path] = $label;
    }

    public function clickLabel(?string $target): string
    {
        if (str_starts_with($target ?? '', 'Input Field (')) {
            return 'Kolom input';
        }

        $label = trim(explode(' (', $target ?? '', 2)[0]);

        return match ($label) {
            '', 'Icon/Element' => 'Elemen tanpa nama',
            'Select Dropdown' => 'Pilihan dropdown',
            'Submit Button' => 'Tombol kirim',
            default => $label,
        };
    }
}
