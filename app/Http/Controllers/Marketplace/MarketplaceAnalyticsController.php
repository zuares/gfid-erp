<?php

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Marketplace\MarketplaceAnalyticsCashService;
use App\Services\Marketplace\MarketplaceAnalyticsDailyDetailService;
use App\Services\Marketplace\MarketplaceAnnualReportService;
use App\Services\Marketplace\MarketplaceAnalyticsOverviewService;
use App\Services\Marketplace\MarketplaceAnalyticsSummaryService;
use App\Services\Marketplace\MarketplaceAnalyticsProductService;
use App\Services\Marketplace\MarketplaceAnalyticsReturnService;
use App\Services\Marketplace\MarketplaceRevenueCasesService;
use App\Services\Marketplace\MarketplaceCohortService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MarketplaceAnalyticsController extends Controller
{
    public function index(Request $request): \Illuminate\View\View
    {
        if ($request->query('report') === 'annual') {
            $year = filter_var($request->query('year', now()->year), FILTER_VALIDATE_INT);
            $year = $year && $year >= 2000 && $year <= now()->year ? $year : now()->year;
            $scope = $this->validateAnalyticsScope($request->validate([
                'platform' => ['nullable', 'in:shopee,tiktok'],
                'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            ]));
            $stores = Store::query()->with('channel:id,code')
                ->where('is_active', true)->orderBy('name')->get(['id', 'name', 'channel_id']);

            return view('marketplace.analytics_annual', compact('year', 'scope', 'stores'));
        }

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

    public function dailyDetail(Request $request, string $date, MarketplaceAnalyticsDailyDetailService $detail): \Illuminate\View\View|\Illuminate\Http\RedirectResponse
    {
        validator(['date' => $date], ['date' => ['required', 'date_format:Y-m-d']])->validate();
        $filters = $request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'compare_mode' => ['nullable', 'in:prev_period,prev_month,prev_quarter,prev_year'],
            'return_from' => ['nullable', 'date_format:Y-m-d'],
            'return_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:return_from'],
            'selected_date' => ['nullable', 'date_format:Y-m-d'],
            'filter_form' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sales_snapshot' => ['nullable', 'string', 'size:40', 'alpha_num'],
        ]);
        if (! empty($filters['filter_form']) && ! empty($filters['platform']) && ! empty($filters['store_id'])) {
            $code = strtolower((string) Store::query()->with('channel:id,code')->find($filters['store_id'])?->channel?->code);
            if (! in_array($code, $this->analyticsPlatformCodes($filters['platform']), true)) {
                $filters['store_id'] = null;
            }
        }
        $filterForm = ! empty($filters['filter_form']);
        unset($filters['filter_form']);
        $filters = $this->validateAnalyticsScope($filters);
        if ($filterForm) {
            unset($filters['page'], $filters['selected_date'], $filters['sales_snapshot']);

            return redirect()->route('marketplace.analytics.daily', array_merge($filters, ['date' => $date]));
        }
        if (! empty($filters['selected_date'])) {
            $selectedDate = $filters['selected_date'];
            unset($filters['selected_date'], $filters['page'], $filters['sales_snapshot']);

            return redirect()->route('marketplace.analytics.daily', array_merge($filters, ['date' => $selectedDate]));
        }
        unset($filters['selected_date']);
        $filters['date_from'] = $date;
        $filters['date_to'] = $date;
        $token = $filters['sales_snapshot'] ?? null;
        $saved = $token ? Cache::get('marketplace:sales-snapshot:'.$token) : null;
        $sameScope = $saved
            && (string) ($saved['store_id'] ?? '') === (string) ($filters['store_id'] ?? '')
            && (string) ($saved['platform'] ?? '') === (string) ($filters['platform'] ?? '');
        $reportDay = $sameScope ? ($saved['days'][$date] ?? null) : null;
        $data = $detail->day($filters, (int) ($filters['page'] ?? 1), $reportDay);
        $data['snapshot_from_report'] = $reportDay !== null;
        $data['snapshot_expired'] = $token && ! $reportDay;
        $storeOptions = Store::query()
            ->select(['id', 'name', 'channel_id'])
            ->with('channel:id,code')
            ->whereHas('channel', fn ($query) => $query->whereRaw("LOWER(code) IN ('shopee','shp','tiktok','ttk','tkt','tt')"))
            ->where(function ($query) use ($filters) {
                $query->where('is_active', true);
                if (! empty($filters['store_id'])) {
                    $query->orWhere('id', $filters['store_id']);
                }
            })
            ->orderBy('name')->get()
            ->map(fn (Store $store) => [
                'id' => $store->id,
                'name' => $store->name,
                'platform' => in_array(strtolower((string) $store->channel?->code), ['shopee', 'shp'], true) ? 'shopee' : 'tiktok',
            ]);
        $storeName = $storeOptions->firstWhere('id', $filters['store_id'] ?? null)['name'] ?? null;

        return view('marketplace.analytics_daily_detail', compact('date', 'filters', 'data', 'storeName', 'storeOptions'));
    }

    public function annualFinancials(Request $request, MarketplaceAnnualReportService $report): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:'.now()->year],
            'previous' => ['nullable', 'boolean'],
            'month' => ['nullable', 'integer', 'between:1,12'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
        ]));
        $year = (int) $filters['year'];
        $previous = (bool) ($filters['previous'] ?? false);
        $month = isset($filters['month']) ? (int) $filters['month'] : null;
        unset($filters['year'], $filters['previous'], $filters['month']);
        $key = 'marketplace:analytics:annual-financials:v2:'.sha1(json_encode([$year, $previous, $month, $filters], JSON_THROW_ON_ERROR));

        return $this->json(['months' => Cache::remember($key, now()->addMinutes(5), fn () => $report->financialYear($year, $filters, $previous, $month))]);
    }

    public function annualYear(Request $request, MarketplaceAnnualReportService $report): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:'.now()->year],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
        ]));
        $year = (int) $filters['year'];
        unset($filters['year']);
        $key = 'marketplace:analytics:annual-overview:v2:'.sha1(json_encode([$year, $filters], JSON_THROW_ON_ERROR));

        return $this->json(['rows' => Cache::remember($key, now()->addSeconds(60), fn () => $report->year($year, $filters))]);
    }

    public function annualMonth(Request $request, MarketplaceAnnualReportService $report): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:'.now()->year],
            'month' => ['required', 'integer', 'between:1,12'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
        ]));
        $year = (int) $filters['year'];
        $month = (int) $filters['month'];
        unset($filters['year'], $filters['month']);
        $key = 'marketplace:analytics:annual-month:v1:'.sha1(json_encode([$year, $month, $filters], JSON_THROW_ON_ERROR));

        return $this->json(Cache::remember($key, now()->addSeconds(60), fn () => $report->month($year, $month, $filters)));
    }

    public function annualMonthDetail(Request $request, MarketplaceAnnualReportService $report): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:'.now()->year],
            'month' => ['required', 'integer', 'between:1,12'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
        ]));
        $year = (int) $filters['year'];
        $month = (int) $filters['month'];
        unset($filters['year'], $filters['month']);
        $key = 'marketplace:analytics:annual-month-detail:v6:'.sha1(json_encode([$year, $month, $filters], JSON_THROW_ON_ERROR));

        return $this->json(Cache::remember($key, now()->addSeconds(60), fn () => $report->monthDetail($year, $month, $filters)));
    }

    public function annualExport(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:'.now()->year],
            'rows' => ['required', 'string', 'json', 'max:30000'],
        ]);
        $rows = json_decode($data['rows'], true, 512, JSON_THROW_ON_ERROR);
        validator(['rows' => $rows], [
            'rows' => ['required', 'array', 'size:12'],
            'rows.*.month' => ['required', 'integer', 'between:1,12', 'distinct'],
            'rows.*.status' => ['required', 'in:complete,partial,future'],
            'rows.*.previous_month_gmv' => ['nullable', 'numeric'],
            'rows.*.current' => ['nullable', 'array'],
            'rows.*.previous' => ['nullable', 'array'],
            ...collect(['current', 'previous'])->flatMap(fn ($period) =>
                collect(['gmv', 'orders', 'payout', 'fees', 'profit', 'net_sales', 'cogs', 'gross_profit', 'ads'])->mapWithKeys(
                    fn ($metric) => ["rows.*.{$period}.{$metric}" => ['nullable', 'numeric']]
                )
            )->all(),
        ])->validate();

        return response()->streamDownload(function () use ($rows, $data) {
            $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Laporan Tahunan');
            $sheet->fromArray(['Bulan', 'Status', 'Omzet', 'Order', 'Payout', 'Fee', 'Fee / GMV (%)', 'COGS', 'Gross profit', 'Margin before ads (%)', 'Ads', 'Profit setelah iklan', 'Margin after ads (%)', 'MoM omzet (%)', 'YoY omzet (%)'], null, 'A1');
            $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
            usort($rows, fn ($a, $b) => $a['month'] <=> $b['month']);
            $totals = array_fill_keys(['gmv', 'orders', 'payout', 'fees', 'net_sales', 'cogs', 'gross_profit', 'ads', 'profit'], 0);
            $financialsLoaded = collect($rows)->contains(fn ($row) => isset($row['current']['cogs']));
            $rate = fn ($amount, $base) => $base > 0 ? round($amount / $base * 100, 2) : null;
            $previousTotal = 0;
            $last = null;
            $rowNumber = 2;
            foreach ($rows as $row) {
                $current = $row['current'] ?? null;
                $previous = $row['previous'] ?? null;
                $growth = fn ($base) => isset($current['gmv']) && $base !== null && $base != 0
                    ? round(($current['gmv'] - $base) / abs($base) * 100, 2) : null;
                $sheet->fromArray([
                    $months[$row['month']], ['complete' => 'Selesai', 'partial' => 'Berjalan', 'future' => 'Belum mulai'][$row['status']],
                    $current['gmv'] ?? null, $current['orders'] ?? null, $current['payout'] ?? null,
                    $current['fees'] ?? null, $rate($current['fees'] ?? 0, $current['gmv'] ?? 0),
                    $current['cogs'] ?? null, $current['gross_profit'] ?? null,
                    $financialsLoaded ? $rate($current['gross_profit'] ?? 0, $current['net_sales'] ?? 0) : null,
                    $current['ads'] ?? null, $current['profit'] ?? null,
                    $financialsLoaded ? $rate($current['profit'] ?? 0, $current['net_sales'] ?? 0) : null,
                    $growth($row['previous_month_gmv'] ?? $last), $growth($previous['gmv'] ?? null),
                ], null, 'A'.$rowNumber++);
                if ($current !== null) {
                    foreach ($totals as $key => $value) {
                        $totals[$key] += $current[$key] ?? 0;
                    }
                    $previousTotal += $previous['gmv'] ?? 0;
                }
                $last = $current['gmv'] ?? null;
            }
            $sheet->fromArray([
                'TOTAL', '', $totals['gmv'], $totals['orders'], $totals['payout'], $totals['fees'], $rate($totals['fees'], $totals['gmv']),
                $financialsLoaded ? $totals['cogs'] : null, $financialsLoaded ? $totals['gross_profit'] : null,
                $financialsLoaded ? $rate($totals['gross_profit'], $totals['net_sales']) : null,
                $financialsLoaded ? $totals['ads'] : null, $financialsLoaded ? $totals['profit'] : null,
                $financialsLoaded ? $rate($totals['profit'], $totals['net_sales']) : null, null,
                $previousTotal != 0 ? round(($totals['gmv'] - $previousTotal) / abs($previousTotal) * 100, 2) : null,
            ], null, 'A'.$rowNumber);
            $sheet->getStyle('A1:O1')->getFont()->setBold(true);
            $sheet->getStyle("A{$rowNumber}:O{$rowNumber}")->getFont()->setBold(true);
            foreach (range('A', 'O') as $column) {
                $sheet->getColumnDimension($column)->setAutoSize(true);
            }
            $sheet->freezePane('C2');
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, 'marketplace-'.$data['year'].'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function summary(Request $request, MarketplaceAnalyticsOverviewService $analytics): JsonResponse
    {
        $filters = $this->summaryFilters($request);
        $cacheKey = $this->cacheKey('summary', $filters);
        $payload = Cache::remember($cacheKey, now()->addSeconds(25), function () use ($analytics, $filters): array {
            $payload = $analytics->summary($filters);
            $token = Str::random(40);
            Cache::put('marketplace:sales-snapshot:'.$token, [
                'store_id' => $filters['store_id'] ?? null,
                'platform' => $filters['platform'] ?? null,
                'days' => collect($payload['daily'])->keyBy('date')->all(),
            ], now()->addMinutes(15));
            $payload['sales_snapshot'] = $token;

            return $payload;
        });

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

    public function hppAudit(Request $request, MarketplaceAnalyticsSummaryService $analytics): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]));

        return $this->json($analytics->hppAudit($filters, (int) ($filters['page'] ?? 1)));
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

    public function revenueCases(Request $request, MarketplaceRevenueCasesService $cases): JsonResponse
    {
        $filters = $this->validateAnalyticsScope($request->validate([
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'platform' => ['nullable', 'in:shopee,tiktok'],
            'date_from' => ['required', 'date'],
            'date_to' => ['required', 'date', 'after_or_equal:date_from'],
            'type' => ['nullable', 'in:all,failed,return,refund'],
            'summary_only' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]));

        return $this->json($cases->cases($filters, $filters['type'] ?? 'all',
            (int) ($filters['page'] ?? 1), (int) ($filters['per_page'] ?? 25), (bool) ($filters['summary_only'] ?? false)));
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
            $platformCodes = $this->analyticsPlatformCodes($platform);

            if (! in_array($storePlatform, $platformCodes, true)) {
                throw ValidationException::withMessages([
                    'store_id' => 'Toko yang dipilih tidak sesuai dengan platform filter.',
                ]);
            }
        }

        return $filters;
    }

    private function analyticsPlatformCodes(string $platform): array
    {
        return $platform === 'shopee' ? ['shopee', 'shp'] : ['tiktok', 'ttk', 'tkt', 'tt'];
    }

    private function cacheKey(string $scope, array $filters): string
    {
        return 'marketplace:analytics:v20:'.$scope.':'.sha1(implode('|', [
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
