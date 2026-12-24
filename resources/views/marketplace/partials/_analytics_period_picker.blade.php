@php
    $periodAnnual = $annualActive ?? false;
    $periodToday = now();
    try {
        $periodStart = $periodAnnual
            ? $periodToday->copy()->setDate($annualYear ?? $periodToday->year, 1, 1)->startOfDay()
            : \Carbon\Carbon::parse($filters['date_from'] ?? $periodToday->copy()->startOfMonth())->startOfDay();
        $periodEnd = $periodAnnual ? $periodStart->copy()->endOfYear()->startOfDay()
            : \Carbon\Carbon::parse($filters['date_to'] ?? $periodToday)->startOfDay();
    } catch (\Throwable $e) {
        $periodStart = $periodToday->copy()->startOfMonth()->startOfDay();
        $periodEnd = $periodToday->copy()->startOfDay();
    }
    $periodIsMonth = $periodStart->isSameMonth($periodEnd) && $periodStart->isStartOfMonth()
        && ($periodEnd->isEndOfMonth() || $periodEnd->isSameDay($periodToday));
    $periodPreset = null;
    if (! $periodAnnual) {
        $todayDate = $periodToday->copy()->startOfDay();
        if ($periodStart->isSameDay($todayDate) && $periodEnd->isSameDay($todayDate)) {
            $periodPreset = 'Real-time';
        } elseif ($periodStart->isSameDay($todayDate->copy()->subDay()) && $periodEnd->isSameDay($periodStart)) {
            $periodPreset = 'Kemarin';
        } elseif ($periodEnd->isSameDay($todayDate) && $periodStart->isSameDay($todayDate->copy()->subDays(6))) {
            $periodPreset = '7 hari sebelumnya';
        } elseif ($periodEnd->isSameDay($todayDate) && $periodStart->isSameDay($todayDate->copy()->subDays(29))) {
            $periodPreset = '30 hari sebelumnya';
        }
    }
    $periodView = $periodAnnual ? 'year' : ($periodPreset ? 'default' : ($periodIsMonth ? 'month' : 'range'));
    $periodActive = ['Real-time' => 'today', 'Kemarin' => 'yesterday', '7 hari sebelumnya' => 'last-7-days', '30 hari sebelumnya' => 'last-30-days'][$periodPreset] ?? $periodView;
    $periodLabel = $periodPreset ?? ($periodAnnual ? 'Berdasarkan Tahun' : ($periodIsMonth ? 'Per Bulan' : 'Rentang tanggal'));
    $periodSummary = $periodAnnual ? (string) $periodStart->year
        : ($periodIsMonth ? $periodStart->translatedFormat('F Y')
            : $periodStart->format('d/m/Y').' – '.$periodEnd->format('d/m/Y'));
    if ($periodPreset === 'Real-time') {
        $periodSummary = 'Hari Ini - Pk '.$periodToday->format('H:i').' (GMT+07)';
    } elseif ($periodPreset) {
        $periodSummary = $periodStart->isSameDay($periodEnd) ? $periodStart->format('d/m/Y')
            : $periodStart->format('d/m/Y').' – '.$periodEnd->format('d/m/Y');
    }
@endphp
<x-gf.period-picker
    id="analytics-period-picker"
    input-id-prefix="analytics-period-date"
    :date-from="$periodStart->toDateString()"
    :date-to="$periodEnd->toDateString()"
    :active-preset="$periodActive"
    :active-preset-label="$periodLabel"
    :summary="$periodSummary"
    label="Periode Data"
    class="gf-period-picker--analytics an-period-picker"
    :navigation-url="route('marketplace.analytics', [], false)"
    :initial-view="$periodView"
/>
