<?php

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsCashService;
use App\Services\Marketplace\MarketplaceAnalyticsOverviewService;
use App\Services\Marketplace\MarketplaceAnalyticsProductService;
use App\Services\Marketplace\MarketplaceAnalyticsReturnService;
use App\Services\Marketplace\MarketplaceCohortService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class MarketplaceAnalyticsController extends Controller
{
    public function index(Request $request): \Illuminate\View\View
    {
        $isFeeView = in_array($request->query('view', $request->query('tab')), ['fees'], true);
        $hasExplicitDateRange = $request->filled('date_from') || $request->filled('date_to');
        $defaultPeriod = $isFeeView && ! $hasExplicitDateRange ? now()->subMonthNoOverflow() : now();
        $today = $isFeeView && ! $hasExplicitDateRange
            ? $defaultPeriod->copy()->endOfMonth()->toDateString()
            : now()->toDateString();
        $monthFrom = $defaultPeriod->copy()->startOfMonth()->toDateString();
        $filters = [
            'date_from' => $request->query('date_from', $monthFrom),
            'date_to' => $request->query('date_to', $today),
            'store_id' => $request->query('store_id'),
            'platform' => $request->query('platform'),
            'compare_mode' => $request->query('compare_mode', 'prev_month'),
        ];

        return view('marketplace.analytics', compact('filters'));
    }

    public function summary(Request $request, MarketplaceAnalyticsOverviewService $analytics): JsonResponse
    {
        $filters = $this->summaryFilters($request);
        $cacheKey = $this->cacheKey('summary', $filters);
        $payload = Cache::remember($cacheKey, now()->addSeconds(25), fn (): array => $analytics->summary($filters));

        return $this->json($payload);
    }

    public function kpis(Request $request, MarketplaceAnalyticsOverviewService $analytics): JsonResponse
    {
        $filters = $this->summaryFilters($request);
        $cacheKey = $this->cacheKey('kpis', $filters);
        $payload = Cache::remember($cacheKey, now()->addSeconds(25), fn (): array => $analytics->kpis($filters));

        return $this->json($payload);
    }

    public function stores(Request $request, MarketplaceAnalyticsOverviewService $analytics): JsonResponse
    {
        $filters = $this->summaryFilters($request);
        $cacheKey = $this->cacheKey('stores', $filters);
        $payload = Cache::remember($cacheKey, now()->addSeconds(25), fn (): array => [
            'stores' => $analytics->stores($filters),
        ]);

        return $this->json($payload);
    }

    public function products(Request $request, MarketplaceAnalyticsProductService $products): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
        ]));

        return $this->json(['data' => $products->products($filters)]);
    }

    public function cohort(Request $request, MarketplaceCohortService $cohort): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'mode' => ['nullable', 'in:customer,product'],
            'group_by' => ['nullable', 'in:product,category'],
            'metric' => ['nullable', 'in:retention_pct,active_customers,orders,qty_sold,revenue,gross_profit,gross_margin_pct,net_profit'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'marketplace' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:150'],
            'product' => ['nullable', 'string', 'max:190'],
            'sku' => ['nullable', 'string', 'max:100'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
        ]));

        return $this->json($cohort->cohort($filters));
    }

    public function cohortOptions(Request $request, MarketplaceCohortService $cohort): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'marketplace' => ['nullable', 'string', 'max:100'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
        ]));

        return $this->json($cohort->options($filters));
    }

    public function cashOrders(Request $request, MarketplaceAnalyticsCashService $cash): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'settlement' => ['nullable', 'in:all,settled,unsettled,shipped,warehouse,confirm,cancelled,return_refund'],
        ]));

        return $this->json($cash->orders(
            $filters,
            (int) $request->input('page', 1),
            (int) $request->input('per_page', 50),
            (string) $request->input('settlement', 'settled'),
        ));
    }

    public function returnOrders(Request $request, MarketplaceAnalyticsReturnService $returns): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
            'type' => ['nullable', 'in:return_refund,failed_delivery'],
        ]));

        return $this->json($returns->orders(
            $filters,
            (int) $request->input('page', 1),
            (int) $request->input('per_page', 50),
            (string) $request->input('type', 'return_refund'),
        ));
    }

    private function summaryFilters(Request $request): array
    {
        return $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'compare_mode' => ['nullable', 'in:prev_period,prev_month,prev_quarter,prev_year'],
        ]));
    }

    private function validateAnalyticsScope(array $filters): array
    {
        $storeId = (int) ($filters['store_id'] ?? 0);
        $platform = strtolower(trim((string) ($filters['platform'] ?? '')));

        if ($storeId > 0 && $platform !== '') {
            $storePlatform = strtolower(trim((string) Store::query()
                ->with('channel:id,code')
                ->find($storeId)?->channel?->code));
            $platformCodes = $platform === 'shopee'
                ? ['shopee', 'shp']
                : ['tiktok', 'ttk', 'tkt', 'tt'];

            if (! in_array($storePlatform, $platformCodes, true)) {
                throw ValidationException::withMessages([
                    'store_id' => 'Toko yang dipilih tidak sesuai dengan platform filter.',
                ]);
            }
        }

        return $filters;
    }

    private function cacheKey(string $scope, array $filters): string
    {
        return 'marketplace:analytics:v3:'.$scope.':'.sha1(implode('|', [
            (string) ($filters['store_id'] ?? 'all'),
            (string) ($filters['platform'] ?? 'all'),
            Carbon::parse($filters['date_from'])->toDateString(),
            Carbon::parse($filters['date_to'])->toDateString(),
            (string) ($filters['compare_mode'] ?? 'prev_month'),
        ]));
    }

    private function json(array $payload): JsonResponse
    {
        return response()
            ->json($payload)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }
}
