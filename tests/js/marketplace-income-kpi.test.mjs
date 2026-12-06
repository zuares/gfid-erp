import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const blade = readFileSync(new URL('../../resources/views/marketplace/income-detail.blade.php', import.meta.url), 'utf8');
const shared = readFileSync(new URL('../../resources/views/marketplace/_shared.blade.php', import.meta.url), 'utf8');
const helpers = shared.match(/<script>([\s\S]*?)<\/script>/)[1];
const renderers = blade.slice(blade.indexOf('    function renderKpi(meta) {'), blade.indexOf('    function renderProductTable() {'));

function setup(t) {
    const dom = new JSDOM('<div id="incomeBody"></div><div id="tabKpiGrid"></div><div id="legacyKpiGrid"></div>', { runScripts: 'outside-only' });
    t.after(() => dom.window.close());
    // jsdom has no layout engine; match the text setter used by mpHelpers.esc.
    Object.defineProperty(dom.window.HTMLElement.prototype, 'innerText', {
        get() { return this.textContent; },
        set(value) { this.textContent = value; },
    });
    dom.window.eval(`${helpers}
        const { fmtRp, esc } = window.mpHelpers;
        const $ = id => document.getElementById(id);
        let currentTab = 'semua', currentSubTab = '', paginationData = null, rows = [];
        ${renderers}
        window.renderSample = (data, tab = 'semua') => { rows = data; currentTab = tab; renderTable(); };
        window.renderSummary = (meta, tab) => { currentTab = tab; renderKpi(meta); };
    `);
    return dom.window;
}

function pendingRow(overrides = {}) {
    return {
        channel_order_id: 'TT-TEST',
        order: { id: 1, order_status: 'COMPLETED', items: [] },
        gross_amount: 100000,
        gross_after_voucher_toko: 100000,
        final_income: 92780,
        gross_profit: 62780,
        cogs: 30000,
        seller_burden_total: 7220,
        marketplace_fee_after_affiliate: 7220,
        fee_percent: 7.22,
        marketplace_fee_percent: 7.22,
        settlement_time: null,
        ...overrides,
    };
}

for (const [name, overrides] of [
    ['stored finance snapshot', {}],
    ['payout takes priority over estimate', { income_estimation_source: 'payout', estimated_escrow_amount: 76000 }],
    ['official estimate', { income_estimation_source: 'estimated_escrow', is_estimated_income: true, estimated_escrow_amount: 92780 }],
]) {
    test(`table preserves API income and profit: ${name}`, t => {
        const window = setup(t);
        const row = pendingRow(overrides);
        const before = JSON.stringify(row);
        window.renderSample([row]);
        const result = window.document.querySelector('tbody tr').cells[3].textContent;
        assert.match(result, /92\.780/);
        assert.match(result, /62\.780/);
        assert.doesNotMatch(result, /76\.000/);
        assert.equal(JSON.stringify(row), before, 'rendering must not mutate API data');
    });
}

for (const tab of ['cair', 'belum_cair', 'semua']) {
    test(`KPI fee percentage matches the post-voucher API basis: ${tab}`, t => {
        const window = setup(t);
        window.renderSummary({
            kpi_gross: 100000,
            kpi_gross_after_voucher_toko: 90000,
            kpi_fees: 9000,
            kpi_fee_pct: 10,
            kpi_net: 81000,
            kpi_gross_profit: 51000,
        }, tab);
        const cards = [...window.document.querySelectorAll('#tabKpiGrid .income-kpi')];
        const card = label => cards.find(el => el.querySelector('.income-kpi-label').textContent === label);
        assert.match(card('Fee').textContent, /10\.0%/);
        assert.equal(card('Ongkir Penjual'), undefined);
    });
}

test('Potongan & Promo menampilkan voucher TikTok dari sumber canonical', t => {
    const window = setup(t);
    window.renderSample([{
        channel_order_id: 'TT-PROMO-1',
        order: { id: 1, order_status: 'COMPLETED', items: [] },
        gross_amount: 110000,
        gross_after_voucher_toko: 92372,
        voucher_platform_total: 14506,
        voucher_toko_total: 17628,
        voucher_total: 32134,
        seller_burden_total: 8000,
        marketplace_fee_after_affiliate: 8000,
        affiliate_display: 0,
        final_income: 77866,
        gross_profit: 47866,
        cogs: 30000,
        settlement_time: '2026-12-01T10:00:00Z',
    }]);

    const cell = window.document.querySelector('tbody tr').cells[2].textContent;
    assert.match(cell, /Voucher Platform/);
    assert.match(cell, /14\.506/);
    assert.match(cell, /Voucher Toko/);
    assert.match(cell, /17\.628/);
});
