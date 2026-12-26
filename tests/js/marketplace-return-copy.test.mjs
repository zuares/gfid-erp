import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const script = readFileSync(new URL('../../public/js/marketplace-return-review.js', import.meta.url), 'utf8');

function setup(t) {
    const dom = new JSDOM(`<span class="rr-copy">
        <button class="rr-copy-value" data-rr-copy="AWB-123" data-copy-label="resi pengembalian">AWB-123</button>
        <button class="rr-copy-button" data-rr-copy="AWB-123"><i class="bi bi-clipboard"></i></button>
        </span><div id="rr-copy-status" role="status"></div>`, { runScripts: 'outside-only' });
    t.after(() => dom.window.close());
    dom.window.eval(script);
    return dom.window;
}

for (const selector of ['.rr-copy-value', '.rr-copy-button']) {
    test(`copies the number from ${selector}`, async t => {
        const window = setup(t);
        let copied;
        Object.defineProperty(window.navigator, 'clipboard', { value: { writeText: async value => { copied = value; } } });
        window.document.querySelector(selector).click();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(copied, 'AWB-123');
        assert.ok(window.document.querySelector('.rr-copy').classList.contains('is-copied'));
        assert.match(window.document.querySelector('#rr-copy-status').textContent, /tersalin/);
    });
}

test('reports failure when clipboard and fallback are unavailable', async t => {
    const window = setup(t);
    window.document.execCommand = () => false;
    window.document.querySelector('.rr-copy-button').click();
    await new Promise(resolve => setImmediate(resolve));
    assert.ok(window.document.querySelector('.rr-copy').classList.contains('is-copy-error'));
    assert.match(window.document.querySelector('#rr-copy-status').textContent, /Gagal/);
});

test('search clear button appears while typing and submits the cleared form', t => {
    const dom = new JSDOM('<form><input id="rr-search"><button type="button" class="rr-search-clear" hidden>Hapus</button></form>', { runScripts: 'outside-only' });
    t.after(() => dom.window.close());
    const { window } = dom;
    let submitted = false;
    window.document.querySelector('form').requestSubmit = () => { submitted = true; };
    window.eval(script);
    const input = window.document.getElementById('rr-search');
    const clear = window.document.querySelector('.rr-search-clear');
    input.value = 'RET-12';
    input.dispatchEvent(new window.Event('input'));
    assert.equal(clear.hidden, false);
    clear.click();
    assert.equal(input.value, '');
    assert.equal(clear.hidden, true);
    assert.equal(submitted, true);
});
