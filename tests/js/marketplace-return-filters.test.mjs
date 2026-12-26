import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const script = readFileSync(new URL('../../public/js/marketplace-return-review.js', import.meta.url), 'utf8');
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));

function setup(t) {
    const dom = new JSDOM(`<form id="rr-filter-form" action="/marketplace/returns/review">
        <select name="store_id"><option value="">Semua</option><option value="2">Toko</option></select>
        <input id="rr-search" name="search"><input type="hidden" name="date_from" value="">
        <a class="rr-reset-link" hidden>Reset</a><span id="rr-filter-feedback" hidden>Gagal</span>
        </form><section class="rr-summary">Awal</section><section class="rr-list">Awal</section>`, {
        url: 'https://example.test/marketplace/returns/review', runScripts: 'outside-only'
    });
    t.after(() => dom.window.close());
    const calls = [];
    dom.window.fetch = async url => {
        calls.push(String(url));
        return { ok: true, text: async () => '<section class="rr-summary">Baru</section><section class="rr-list">Hasil</section>' };
    };
    dom.window.eval(script);
    return { window: dom.window, calls };
}

test('search updates the list after typing without replacing the input', async t => {
    const { window, calls } = setup(t);
    const input = window.document.getElementById('rr-search');
    input.focus();
    input.value = 'RET';
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
    assert.equal(calls.length, 0);
    await wait(500);
    assert.equal(calls.length, 1);
    assert.match(calls[0], /search=RET/);
    assert.equal(window.document.querySelector('.rr-list').textContent, 'Hasil');
    assert.equal(window.document.querySelector('.rr-summary').textContent, 'Baru');
    assert.equal(window.document.activeElement, input);
    assert.match(window.location.search, /search=RET/);
});

test('store change and period form submit refresh immediately', async t => {
    const { window, calls } = setup(t);
    const form = window.document.getElementById('rr-filter-form');
    form.elements.store_id.value = '2';
    form.elements.store_id.dispatchEvent(new window.Event('change', { bubbles: true }));
    await wait(0);
    assert.match(calls[0], /store_id=2/);
    form.elements.date_from.value = '2026-11-10';
    form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await wait(0);
    assert.match(calls[1], /date_from=2026-11-10/);
});
