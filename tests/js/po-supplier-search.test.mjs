import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const script = readFileSync(new URL('../../public/js/po-supplier-search.js', import.meta.url), 'utf8');

test('supplier can be filtered, selected, and updated after quick create', t => {
    const dom = new JSDOM(`<form id="po-create-form">
        <input id="po-supplier-search" required>
        <div id="po-supplier-options" hidden></div>
        <select id="po-supplier" name="supplier_id">
            <option value="">Pilih supplier</option>
            <option value="1">AA — Alpha Supplier</option>
            <option value="2">BB — Beta Supplier</option>
        </select>
    </form>`, { runScripts: 'outside-only' });
    t.after(() => dom.window.close());
    dom.window.eval(script);
    dom.window.document.dispatchEvent(new dom.window.Event('DOMContentLoaded'));

    const { document, Event, Option } = dom.window;
    const input = document.getElementById('po-supplier-search');
    const select = document.getElementById('po-supplier');
    const list = document.getElementById('po-supplier-options');
    input.value = 'beta';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    assert.equal(list.querySelectorAll('[role="option"]').length, 1);
    assert.match(list.textContent, /Beta Supplier/);
    list.querySelector('[role="option"]').click();
    assert.equal(select.value, '2');
    assert.equal(input.value, 'BB — Beta Supplier');
    assert.equal(list.hidden, true);

    select.add(new Option('CC — Supplier Baru', '3'));
    select.value = '3';
    select.dispatchEvent(new Event('change', { bubbles: true }));
    assert.equal(input.value, 'CC — Supplier Baru');
});
