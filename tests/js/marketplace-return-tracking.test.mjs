import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const script = readFileSync(new URL('../../public/js/marketplace-return-review.js', import.meta.url), 'utf8');

function setup(t, response) {
    const dom = new JSDOM('<div id="rr-tracking-modal"><div id="rr-tracking-body"></div></div>', { runScripts: 'outside-only' });
    t.after(() => dom.window.close());
    const { window } = dom;
    window.fetch = async url => {
        assert.equal(url, '/return/tracking');
        return { ok: true, json: async () => response };
    };
    window.eval(script);
    const button = window.document.createElement('button');
    Object.assign(button.dataset, { trackingUrl: '/return/tracking', returnTrackingUrl: '/return/tracking', order: 'ORDER-1', awb: 'AWB-1' });
    const modal = window.document.getElementById('rr-tracking-modal');
    const event = new window.Event('show.bs.modal');
    Object.defineProperty(event, 'relatedTarget', { value: button });
    modal.dispatchEvent(event);
    return { window, modal, body: window.document.getElementById('rr-tracking-body') };
}

async function settle() {
    await new Promise(resolve => setImmediate(resolve));
}

test('return modal renders reverse and warehouse tracking', async t => {
    const { body } = setup(t, { response: {
        tracking_info: [{ tracking_description: 'Paket dijemput', update_time: 1700000000 }],
        rts_tracking_number: 'RTS-1', post_return_logistics_tracking_info: [{ tracking_description: 'Paket diterima' }],
    } });
    await settle();
    assert.match(body.textContent, /AWB-1/);
    assert.match(body.textContent, /Paket dijemput/);
    assert.match(body.textContent, /RTS-1/);
    assert.match(body.textContent, /Paket diterima/);
    assert.doesNotMatch(body.textContent, /Kembali ke pelacakan order/);
});

test('return modal shows latest status when detailed events are unavailable', async t => {
    const { body } = setup(t, { reverse_logistics_status: 'LOGISTICS_IN_TRANSIT', reverse_logistics_update_time: 1700000000 });
    await settle();
    assert.match(body.textContent, /Paket dalam perjalanan/);
});

test('return modal shows a retry on API errors', async t => {
    const { body } = setup(t, { error: 'Pelacakan tidak tersedia' });
    await settle();
    assert.match(body.textContent, /Pelacakan tidak tersedia/);
    assert.match(body.textContent, /Coba lagi/);
});
