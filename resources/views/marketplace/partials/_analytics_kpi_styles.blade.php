    /* Overview KPI adapter: dynamic pulse cards use the same ComparisonKpi contract as /design-system. */
    .an-pulse-grid .ds-comparison-kpi.an-kpi {
        display: block;
        min-height: 0;
        overflow: hidden;
        padding: 0;
        border: 1px solid #e0e2fb;
        border-radius: 14px;
        background: linear-gradient(145deg, #fafaff 0%, #fff 58%, #f3feff 100%);
        box-shadow: var(--gf-shadow-sm, 0 1px 2px rgba(16, 24, 40, .04));
    }
    .an-pulse-grid .ds-comparison-kpi.an-kpi::before { display: none; }
    .an-pulse-grid .ds-comparison-kpi-main { min-height: 0; padding: .9rem .95rem .8rem; }
    .an-pulse-grid .ds-comparison-kpi-label { color: var(--gf-color-muted, #667085); font-size: .68rem; font-weight: 800; line-height: 1.3; }
    .an-pulse-grid .ds-comparison-kpi-main strong { display: block; margin: .35rem 0 .18rem; color: var(--gf-color-content, #101828); font-size: clamp(1rem, 1.55vw, 1.75rem); font-weight: 850; letter-spacing: -.06em; line-height: 1; font-variant-numeric: tabular-nums; }
    .an-decision-pulse-grid .ds-comparison-kpi-main strong { font-size: clamp(.95rem, 1.1vw, 1.55rem); letter-spacing: -.05em; }
    .an-pulse-grid .ds-comparison-kpi-description { min-height: 1.3em; color: #98a2b3; font-size: .63rem; line-height: 1.35; }
    .an-pulse-grid .ds-comparison-kpi-icon { width: 33px; height: 33px; flex: 0 0 auto; border-radius: 11px; color: var(--gf-color-brand-strong, #4142bb); background: #e9e9ff; font-size: .85rem; }
    .an-pulse-grid .ds-comparison-kpi-comparisons { padding: .2rem .95rem .65rem; }
    .an-pulse-grid .ds-comparison-kpi-row { min-height: 49px; padding: .62rem 0; border-top: 1px solid rgba(228, 231, 236, .84); }
    .an-pulse-grid .ds-comparison-kpi-row span { color: #475467; font-size: .66rem; font-weight: 750; }
    .an-pulse-grid .ds-comparison-kpi-row small { margin-top: .12rem; color: #98a2b3; font-size: .59rem; }
    .an-pulse-grid .ds-comparison-kpi-result strong { color: var(--gf-color-content, #101828); font-size: .72rem; font-weight: 800; font-variant-numeric: tabular-nums; }
    .an-pulse-grid .ds-comparison-kpi-change { display: inline-flex !important; align-items: center; gap: .1rem; font-size: .62rem !important; font-weight: 800 !important; white-space: nowrap; }
    .an-pulse-grid .ds-comparison-kpi-change.is-up { color: var(--gf-color-success, #14945a) !important; }
    .an-pulse-grid .ds-comparison-kpi-change.is-down { color: var(--gf-color-danger, #d6455d) !important; }
    .an-pulse-grid .ds-comparison-kpi-change.is-neutral { color: var(--gf-color-muted, #667085) !important; }
    .an-pulse-grid .ds-comparison-kpi.an-pulse-action { cursor: pointer; transition: border-color .16s ease, box-shadow .16s ease, transform .16s ease; }
    .an-pulse-grid .ds-comparison-kpi.an-pulse-action:hover { border-color: #93c5fd; box-shadow: 0 6px 14px rgba(37, 99, 235, .1); transform: translateY(-1px); }
    .an-pulse-grid .ds-comparison-kpi.an-pulse-action.is-active { border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37, 99, 235, .12); }
    .an-pulse-grid .ds-comparison-kpi:focus-visible { outline: 3px solid rgba(37, 99, 235, .28); outline-offset: 2px; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi.an-kpi { border-color: #334155; background: linear-gradient(145deg, #17203a 0%, #111827 58%, #0e2b35 100%); }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-main strong,
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-result strong { color: #f8fafc; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-label,
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-description,
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-row small { color: #aab4c5; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-row { border-color: #263149; }
    :is(html[data-theme="dark"] body, body[data-theme="dark"]) .an-pulse-grid .ds-comparison-kpi-row span { color: #d1d5db; }
    @media (max-width: 760px) {
        .an-pulse-grid .ds-comparison-kpi-main { padding: .72rem .75rem .65rem; }
        .an-pulse-grid .ds-comparison-kpi-main strong { font-size: 1.08rem; }
        .an-decision-pulse-grid .ds-comparison-kpi-main strong { font-size: 1.08rem; }
        .an-pulse-grid .ds-comparison-kpi-comparisons { padding-inline: .75rem; }
        .an-pulse-grid .ds-comparison-kpi-row { align-items: flex-start; flex-direction: column; gap: .22rem; }
        .an-pulse-grid .ds-comparison-kpi-result { justify-content: space-between; width: 100%; }
    }
