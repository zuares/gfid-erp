@php
    $annualActive = $annualActive ?? false;
    $annualYear = $annualYear ?? (int) substr((string) ($filters['date_from'] ?? now()->toDateString()), 0, 4);
    $reportQuery = request()->query();
    unset($reportQuery['report'], $reportQuery['year']);
    $annualUrl = route('marketplace.analytics', array_merge($reportQuery, ['report' => 'annual', 'year' => min(now()->year, max(2000, $annualYear))]));
    $monthlyUrl = $monthlyUrl ?? route('marketplace.analytics', $reportQuery);
@endphp
<nav class="an-report-switch" aria-label="Jenis laporan">
    <span>Periode laporan</span>
    <div class="an-report-switch-links">
        <a href="{{ $monthlyUrl }}" @if(!$annualActive) aria-current="page" @endif data-report-monthly>Bulanan</a>
        <a href="{{ $annualUrl }}" @if($annualActive) aria-current="page" @endif data-report-annual>Tahunan</a>
    </div>
</nav>
<style>
    .an-report-switch { display:flex; align-items:center; gap:.75rem; flex-wrap:wrap; margin:.75rem 0; }
    .an-report-switch > span { font-size:.8rem; font-weight:700; color:var(--gf-color-muted,#64748b); }
    .an-report-switch-links { display:inline-flex; padding:3px; border:1px solid var(--gf-color-line,#e2e8f0); border-radius:12px; background:var(--gf-color-surface-muted,#f1f5f9); }
    .an-report-switch-links a { padding:.45rem 1rem; border-radius:9px; color:var(--gf-color-content,#334155); text-decoration:none; font-size:.85rem; font-weight:700; }
    .an-report-switch-links a[aria-current] { background:var(--gf-color-surface,#fff); color:var(--gf-color-brand-strong,#4142bb); box-shadow:0 1px 4px #0002; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-report-switch-links a[aria-current] { color:#c7d2fe; background:#26334a; }
    .an-report-switch-links a:focus-visible { outline:2px solid var(--gf-color-brand,#5b5ce2); outline-offset:2px; }
</style>
@if(!$annualActive)
<script>
    document.querySelector('[data-report-annual]')?.addEventListener('click', event => {
        const url = new URL(location.href);
        const year = Number((document.getElementById('anDateFrom')?.value || '').slice(0, 4));
        url.searchParams.set('report', 'annual');
        url.searchParams.set('year', String(Math.min(@json(now()->year), Math.max(2000, year || @json(now()->year)))));
        event.currentTarget.href = url.toString();
    });
</script>
@endif
