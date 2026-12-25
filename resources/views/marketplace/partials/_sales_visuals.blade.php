    .an-section-kicker { display:flex; align-items:center; gap:.35rem; color:#93c5fd; font-size:.6rem; font-weight:850; letter-spacing:.1em; text-transform:uppercase; }
    .an-section-kicker-dot { width:6px; height:6px; border-radius:99px; background:#38bdf8; box-shadow:0 0 0 4px rgba(56,189,248,.14); }
    .an-sales-pane { display: grid; gap: .8rem; }
    .an-sales-head,
    .an-sales-section-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 1rem; }
    .an-sales-head { padding: .2rem .1rem .15rem; }
    .an-sales-title,
    .an-sales-section-title { color: var(--text, #0f172a); font-size: 1.02rem; font-weight: 850; letter-spacing: -.025em; }
    .an-sales-sub,
    .an-sales-section-sub { margin-top: .2rem; color: var(--dsh-muted, #6b7280); font-size: .69rem; font-weight: 650; line-height: 1.45; }
    .an-sales-section-title { font-size: .92rem; }
    .an-sales-period { display: inline-flex; align-items: center; gap: .35rem; color: var(--dsh-muted, #6b7280); font-size: .65rem; font-weight: 750; white-space: nowrap; }
    .an-sales-period i { color: var(--accent, #2563eb); }
    .an-sales-kpi-grid {
        display: grid;
        grid-template-columns: repeat(12, minmax(0, 1fr));
        column-gap: .55rem;
        row-gap: 0;
        align-items: stretch;
        min-width: 0;
        padding: 3px 3px .4rem;
    }
    .an-sales-kpi-grid:focus-visible { outline: 2px solid var(--gf-color-brand, #5b5ce2); outline-offset: 2px; border-radius: 10px; }
    .an-sales-kpi {
        grid-column: span 3;
        display: grid;
        grid-template-rows: auto auto 1fr;
        align-content: start;
        min-width: 0;
        padding: .75rem .7rem;
        border: 1px solid var(--gf-color-line, #e4e7ec);
        border-top: 3px solid var(--gf-color-brand, #5b5ce2);
        border-radius: 12px;
        background: var(--gf-color-surface, var(--card, #fff));
        box-shadow: 0 2px 5px rgba(16, 24, 40, .045);
    }
    .an-sales-kpi:nth-child(n + 5) { margin-top: .65rem; }
    @media (max-width: 900px) {
        .an-sales-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); row-gap: 0; }
        .an-sales-kpi, .an-sales-kpi:nth-child(n + 5) { grid-column: auto; margin-top: 0; }
        .an-sales-kpi:nth-child(n + 3) { margin-top: .55rem; }
    }
    .an-sales-kpi--primary { border-top-color: var(--gf-color-brand, #5b5ce2); }
    .an-sales-kpi--success { border-top-color: var(--gf-color-success, #14945a); }
    .an-sales-kpi--warning { border-top-color: var(--gf-color-danger, #d6455d); }
    .an-sales-kpi-top { display: flex; align-items: center; justify-content: space-between; gap: .35rem; min-height: 2rem; }
    .an-sales-kpi-label { min-width: 0; color: var(--gf-color-muted, #667085); font-size: .72rem; font-weight: 750; line-height: 1.3; }
    .an-sales-kpi-icon { display: inline-flex; flex: 0 0 1.7rem; width: 1.7rem; height: 1.7rem; align-items: center; justify-content: center; border-radius: 8px; background: var(--accent-soft, #e9e9ff); color: var(--gf-color-brand-strong, #4142bb); font-size: .8rem; }
    .an-sales-kpi--success .an-sales-kpi-icon { background: #e8f8ef; color: var(--gf-color-success, #14945a); }
    .an-sales-kpi--warning .an-sales-kpi-icon { background: #fff0f2; color: var(--gf-color-danger, #d6455d); }
    body[data-theme="dark"] .an-sales-kpi-icon {
        background: color-mix(in srgb, var(--gf-color-brand) 20%, var(--gf-color-surface));
        color: color-mix(in srgb, var(--gf-color-brand) 40%, var(--gf-color-content));
    }
    body[data-theme="dark"] .an-sales-kpi--success .an-sales-kpi-icon {
        background: color-mix(in srgb, var(--gf-color-success) 16%, var(--gf-color-surface));
        color: var(--gf-color-success);
    }
    body[data-theme="dark"] .an-sales-kpi--warning .an-sales-kpi-icon {
        background: color-mix(in srgb, var(--gf-color-danger) 16%, var(--gf-color-surface));
        color: var(--gf-color-danger);
    }
    .an-sales-kpi-value { min-width: 0; margin-top: .5rem; color: var(--gf-color-content, var(--text, #101828)); font-size: clamp(.95rem, 1.2vw, 1.2rem); font-weight: 800; letter-spacing: -.035em; line-height: 1.2; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .an-sales-kpi-note { display: grid; grid-template-rows: auto auto auto; align-content: end; gap: .2rem; margin-top: .55rem; color: var(--gf-color-muted, #667085); font-size: .67rem; font-weight: 600; line-height: 1.35; overflow-wrap: anywhere; }
    .an-sales-kpi-change { display: block; font-size: .65rem; font-weight: 750; }
    .an-sales-kpi-change.good { color: var(--gf-color-success, #14945a); }
    .an-sales-kpi-change.bad { color: var(--gf-color-danger, #d6455d); }
    .an-sales-kpi-change.neutral { color: var(--gf-color-muted, #667085); }
    .an-sales-kpi-warning { color: var(--gf-color-warning, #946200); font-size: .62rem; }
    @supports (grid-template-rows: subgrid) {
        .an-sales-kpi { grid-row: span 5; grid-template-rows: subgrid; }
        .an-sales-kpi-note { grid-row: span 3; grid-template-rows: subgrid; align-content: normal; }
    }
