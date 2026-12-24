    function products(rows) {
        const map = {};
        rows.filter(o => !['CANCELLED','BATAL','RETURNED'].includes(status(o))).forEach(o => {
            const storedItems = Array.isArray(o.items) ? o.items : [];
            storedItems.forEach(i => {
                const marketplaceSku = i.model_sku || i.item_sku || i.external_sku || '—';
                const internalSku = i.internal_sku || '';
                const category = i.internal_category || i.internal_category_name || 'Tanpa kategori';
                const key = skuKey(category);
                const qty = n(i.model_quantity_purchased || i.quantity_purchased || i.qty || i.active_qty);
                const cost = itemCost(i);
                const p = map[key] ||= {category,qty:0,rev:0,cost:0,unitHppWeighted:0,unitHppQty:0,missingQty:0,skuRevenue:{},itemKeys:{}};
                const lineRevenue = discountedLine(i);
                p.qty += qty;
                p.rev += lineRevenue;
                p.cost += cost;
                p.skuRevenue[skuKey(marketplaceSku)] = (p.skuRevenue[skuKey(marketplaceSku)] || 0) + lineRevenue;
                p.itemKeys[skuKey(internalSku || marketplaceSku)] = true;
                if (cost > 0 && qty > 0) { p.unitHppWeighted += itemUnitHpp(i) * qty; p.unitHppQty += qty; }
                else p.missingQty += qty || 1;
            });
        });
        const list = Object.values(map);
        const totalRevenue = list.reduce((sum, p) => sum + p.rev, 0);
        const revenueBySku = list.reduce((carry, p) => {
            Object.entries(p.skuRevenue).forEach(([key, value]) => { carry[key] = (carry[key] || 0) + value; });
            return carry;
        }, {});
        const directAdSpend = Object.entries(adSpendBySku).reduce((sum, [key, value]) => {
            return sum + (revenueBySku[key] > 0 ? n(value) : 0);
        }, 0);
        const adScale = directAdSpend > 0 ? Math.min(1, n(window.__analyticsAdCost || 0) / directAdSpend) : 0;
        const remainingAdSpend = Math.max(0, n(window.__analyticsAdCost || 0) - directAdSpend * adScale);

        return list.map(p => {
            const grossProfit = p.rev - estimatedFees(p.rev).total;
            const directSkuSpend = Object.entries(p.skuRevenue).reduce((sum, [key]) => sum + n(adSpendBySku[key]) * adScale, 0);
            const allocatedAdSpend = directSkuSpend + (totalRevenue > 0 ? remainingAdSpend * (p.rev / totalRevenue) : 0);
            return {
                ...p,
                itemCount: Object.keys(p.itemKeys).length,
                unitHpp: p.unitHppQty > 0 ? p.unitHppWeighted / p.unitHppQty : 0,
                missing: p.missingQty > 0,
                grossProfit,
                adCost: allocatedAdSpend,
                profit: grossProfit - p.cost - allocatedAdSpend,
            };
        });
    }
    function renderProducts(rows) {
        const list=products(rows), sales=[...list].sort((a,b)=>b.rev-a.rev || b.qty-a.qty), worst=[...list].sort((a,b)=>a.profit-b.profit).slice(0,6); const max=Math.max(...sales.map(p=>Math.abs(p.profit)),1);
        $('bestProductBody').innerHTML=sales.length?sales.map((p,i)=>`<tr><td class="an-product-value">${i+1}</td><td><span class="an-product"><span class="an-product-copy"><span class="an-product-name">${esc(p.category)}</span><span class="an-product-sku">${p.itemCount} item</span></span></span></td><td>${p.qty}</td><td class="an-product-value">${money(p.rev)}<span class="an-table-subline">AOV ${money(p.qty ? p.rev / p.qty : 0)}</span></td><td class="an-product-value">${money(p.cost)}<span class="an-table-subline">${p.unitHpp > 0 ? money(p.unitHpp) + '/unit' : '—'}</span></td><td class="an-product-value" style="color:#b45309">${money(p.adCost)}</td><td class="an-product-value" style="color:#15803d">${money(p.grossProfit)}<span class="an-table-subline">${pct(p.grossProfit,p.rev)}</span></td><td class="an-product-value" style="color:${p.profit>=0?'#15803d':'#dc2626'}">${money(p.profit)}</td></tr>`).join(''):`<tr><td colspan="8">${stateMarkup('empty', 'Belum ada penjualan produk', 'Belum ada penjualan produk pada periode ini.')}</td></tr>`;
        $('worstProductBody').innerHTML=worst.length?worst.map(p=>`<div class="an-list-row"><div class="an-list-main"><div class="an-list-name"><span class="an-dot ${p.profit<0?'red':''}"></span> ${esc(p.category)}</div><div class="an-list-meta">${p.itemCount} item · ${p.qty} pcs${p.missing?' · HPP belum lengkap':''}</div><div class="an-bar"><span style="width:${Math.max(4,Math.min(100,Math.round(Math.abs(p.profit)/max*100)))}%;background:${p.profit<0?'#ef4444':'#facc15'}"></span></div></div><div class="an-list-value" style="color:${p.profit<0?'#dc2626':'#a16207'}">${money(p.profit)}</div></div>`).join(''):stateMarkup('empty', 'Belum ada produk untuk ditinjau', 'Tidak ada produk yang membutuhkan perhatian.');
    }
    function productHealth(product) {
        const profit = Number(product.operating_profit || 0);
        const margin = Number(product.margin_pct || 0);
        const hpp = Number(product.hpp || 0);
        if (!product.ads_data_quality?.is_complete) return {key: 'ads_pending', label: 'Iklan belum final', tone: 'warn', icon: 'bi-clock-history'};
        if (hpp <= 0) return {key: 'missing_hpp', label: 'HPP belum lengkap', tone: 'warn', icon: 'bi-database-exclamation'};
        if (profit < 0) return {key: 'negative', label: 'Profit negatif', tone: 'bad', icon: 'bi-arrow-down-right'};
        if (margin < 10) return {key: 'thin_margin', label: 'Margin tipis', tone: 'warn', icon: 'bi-dash-circle'};
        return {key: 'healthy', label: 'Profit sehat', tone: 'good', icon: 'bi-check2'};
    }
    function productStatusMarkup(product) {
        const health = productHealth(product);
        return `<span class="an-product-status ${health.tone}"><i class="bi ${health.icon}"></i>${health.label}</span>`;
    }
    function renderProductInsights(rows) {
        const list = rows || [];
        const adsQuality = list[0]?.ads_data_quality;
        const negative = list.filter(product => Number(product.operating_profit || 0) < 0).length;
        const missingHpp = list.filter(product => Number(product.hpp || 0) <= 0).length;
        const totalGross = list.reduce((sum, product) => sum + Number(product.gross_sales || 0), 0);
        const totalPayout = list.reduce((sum, product) => sum + Number(product.payout || 0), 0);
        const totalProfit = list.reduce((sum, product) => sum + Number(product.operating_profit || 0), 0);
        $('anProductPulse').innerHTML = [
            ['Produk dianalisis', Number(list.length).toLocaleString('id-ID'), 'top 100 berdasarkan gross sales'],
            ['Gross sales eligible', money(totalGross), 'basis perbandingan portofolio'],
            ['Payout bersih', money(totalPayout), 'setelah fee settlement'],
            ['Profit operasional', adsMoney(totalProfit, adsQuality), adsQuality?.is_complete ? `${totalGross > 0 ? (totalProfit / totalGross * 100).toFixed(1) : '0.0'}% dari gross sales` : adsQualityLabel(adsQuality)],
        ].map(([label,value,note]) => `<div class="an-pulse"><div class="an-pulse-label">${label}</div><div class="an-pulse-value">${esc(value)}</div><div class="an-pulse-note ${negative && label === 'Produk rugi' ? 'bad' : ''}">${note}</div></div>`).join('');
        if (list.length && !adsQuality?.is_complete) {
            $('anProductReading').innerHTML = `<i class="bi bi-info-circle"></i><span>${esc(adsQualityLabel(adsQuality))}. Profit dan margin produk masih sementara.</span>`;
            $('anProductFocus').innerHTML = stateMarkup('empty', 'Peringkat profit menunggu data iklan lengkap');
            return;
        }
        const healthy = list.filter(product => productHealth(product).key === 'healthy').length;
        const coverage = list.length ? Math.round((list.length - missingHpp) / list.length * 100) : 0;
        $('anProductReading').innerHTML = `<i class="bi bi-info-circle"></i><span><strong>${healthy.toLocaleString('id-ID')} produk profit sehat</strong> · ${negative.toLocaleString('id-ID')} profit negatif · ${missingHpp.toLocaleString('id-ID')} belum punya HPP lengkap · coverage HPP ${coverage}%.</span>`;
        const focus = [];
        const best = [...list].sort((a,b) => Number(b.operating_profit || 0) - Number(a.operating_profit || 0))[0];
        const worst = [...list].sort((a,b) => Number(a.operating_profit || 0) - Number(b.operating_profit || 0))[0];
        const bestMargin = [...list].filter(product => Number(product.gross_sales || 0) > 0).sort((a,b) => Number(b.margin_pct || 0) - Number(a.margin_pct || 0))[0];
        if (best) focus.push(['','bi-trophy','Profit operasional tertinggi',`${esc(best.product_name)} · ${money(best.operating_profit)}`,'Pertahankan']);
        if (worst && Number(worst.operating_profit || 0) < 0) focus.push(['bad','bi-exclamation-triangle','Produk dengan profit negatif',`${esc(worst.product_name)} · ${money(worst.operating_profit)}`,'Review harga/HPP/iklan']);
        if (missingHpp) focus.push(['warn','bi-database-exclamation','Coverage HPP belum lengkap',`${missingHpp.toLocaleString('id-ID')} produk belum bisa dinilai penuh`,'Lengkapi master HPP']);
        if (bestMargin && bestMargin.product_key !== best?.product_key) focus.push(['','bi-graph-up-arrow','Margin operasional terbaik',`${esc(bestMargin.product_name)} · ${Number(bestMargin.margin_pct || 0).toFixed(1)}%`,'Jadikan benchmark']);
        if (!focus.length) focus.push(['','bi-check2-circle','Portofolio sehat','Belum ada produk dengan profit negatif','—']);
        $('anProductFocus').innerHTML = focus.map(([level,icon,title,note,action]) => `<div class="an-alert ${level}"><span class="an-alert-icon"><i class="bi ${icon}"></i></span><div><div class="an-alert-title">${title}</div><div class="an-alert-note">${note}</div></div><span class="an-alert-action">${action}</span></div>`).join('');
    }
    function renderProductSnapshot(rows) {
        const list = Array.isArray(rows) ? rows : [];
        const pulse = $('anProductSnapshotPulse');
        const snapshotList = $('anProductSnapshotList');
        if (!pulse || !snapshotList) return;
        const adsQuality = list[0]?.ads_data_quality;
        const totalGross = list.reduce((sum, product) => sum + Number(product.gross_sales || 0), 0);
        const totalProfit = list.reduce((sum, product) => sum + Number(product.operating_profit || 0), 0);
        const negative = list.filter(product => Number(product.operating_profit || 0) < 0).length;
        const missingHpp = list.filter(product => Number(product.hpp || 0) <= 0).length;
        const topProducts = [...list]
            .sort((a, b) => Number(b.gross_sales || 0) - Number(a.gross_sales || 0))
            .slice(0, 4);
        pulse.innerHTML = [
            ['Produk dianalisis', list.length.toLocaleString('id-ID'), 'top 100 gross sales'],
            ['Gross sales', money(totalGross), 'basis eligible'],
            ['Profit operasional', adsMoney(totalProfit, adsQuality), adsQuality?.is_complete ? `${totalGross > 0 ? (totalProfit / totalGross * 100).toFixed(1) : '0.0'}% margin` : adsQualityLabel(adsQuality)],
            ['Perlu review', (negative + missingHpp).toLocaleString('id-ID'), `${negative} negatif · ${missingHpp} HPP belum lengkap`],
        ].map(([label, value, note]) => `<div class="an-pulse"><div class="an-pulse-label">${label}</div><div class="an-pulse-value">${esc(value)}</div><div class="an-pulse-note">${esc(note)}</div></div>`).join('');
        snapshotList.innerHTML = topProducts.length
            ? topProducts.map((product, index) => `<div class="an-product-snapshot-row"><div><a class="an-product-link an-product-snapshot-name" href="${productUrl(product)}" title="Buka produk terkait">${index + 1}. ${esc(product.product_name || 'Produk tanpa nama')}</a><div class="an-product-snapshot-meta">${esc(product.sku || 'SKU tidak tersedia')} · ${Number(product.qty || 0).toLocaleString('id-ID')} pcs</div></div><div class="an-product-snapshot-value">${money(product.gross_sales)}<small>${Number(product.margin_pct || 0).toFixed(1)}% margin</small></div></div>`).join('')
            : stateMarkup('empty', 'Belum ada produk', 'Tidak ada produk pada filter aktif.');
        const reading = $('anProductSnapshotReading');
        if (reading) reading.innerHTML = `<i class="bi bi-info-circle" aria-hidden="true"></i><span><strong>${list.length.toLocaleString('id-ID')} produk teranalisis</strong> · ${negative.toLocaleString('id-ID')} profit negatif · ${missingHpp.toLocaleString('id-ID')} belum memiliki HPP lengkap.</span>`;
    }
    function renderProductSummary(rows) {
        const query = String($('anProductSearch')?.value || '').trim().toLowerCase();
        const sortKey = $('anProductSort')?.value || 'gross_sales';
        const healthFilter = $('anProductHealth')?.value || 'all';
        const filteredRows = (rows || []).filter(product => {
            const matchesQuery = !query || `${product.product_name} ${product.sku} ${product.product_key}`.toLowerCase().includes(query);
            const matchesHealth = healthFilter === 'all' || productHealth(product).key === healthFilter;
            return matchesQuery && matchesHealth;
        });
        const sales = [...filteredRows].sort((a,b) => Number(b[sortKey] || 0) - Number(a[sortKey] || 0));
        const worst = sales.filter(p => p.ads_data_quality?.is_complete).sort((a,b) => a.operating_profit - b.operating_profit).slice(0, 6);
        const max = Math.max(...sales.map(p => Math.abs(Number(p.operating_profit || 0))), 1);
        renderProductInsights(rows || []);
        renderProductSnapshot(rows || []);
        $('anProductResultCount').textContent = `${filteredRows.length.toLocaleString('id-ID')} dari ${rows.length.toLocaleString('id-ID')} produk`;
        $('bestProductBody').innerHTML = sales.length ? sales.map((p,i) => `<tr><td class="an-product-value"><span class="an-rank ${i < 3 ? 'top' : ''}">${i+1}</span></td><td><span class="an-product"><span class="an-product-copy"><a class="an-product-link" href="${productUrl(p)}" title="Buka produk terkait"> <span class="an-product-name">${esc(p.product_name)}</span></a><span class="an-product-sku">Kode: ${esc(p.sku || '—')}</span></span></span></td><td>${Number(p.qty || 0).toLocaleString('id-ID')}</td><td class="an-product-value">${money(p.gross_sales)}<span class="an-table-subline">eligible gross sales</span></td><td class="an-product-value">${money(p.payout)}<span class="an-table-subline">setelah fee marketplace</span></td><td class="an-product-value">${money(p.hpp)}</td><td class="an-product-value" style="color:#b45309">${adsMoney(p.ad_cost, p.ads_data_quality)}<span class="an-table-subline">alokasi proporsional</span></td><td class="an-product-value" style="color:${p.gross_profit>=0?'#15803d':'#dc2626'}">${money(p.gross_profit)}<span class="an-table-subline">${Number(p.gross_sales || 0) > 0 ? (Number(p.gross_profit || 0) / Number(p.gross_sales) * 100).toFixed(1) : '0.0'}% gross sales</span></td><td class="an-product-value" style="color:${p.operating_profit>=0?'#15803d':'#dc2626'}">${adsMoney(p.operating_profit, p.ads_data_quality)}<span class="an-table-subline">${p.ads_data_quality?.is_complete ? adsMargin(p.margin_pct, p.ads_data_quality) + ' margin' : esc(adsQualityLabel(p.ads_data_quality))}</span></td><td>${productStatusMarkup(p)}</td></tr>`).join('') : `<tr><td colspan="10">${stateMarkup('empty', 'Tidak ada produk yang cocok', 'Tidak ada produk yang cocok dengan filter ini.')}</td></tr>`;
        $('worstProductBody').innerHTML = worst.length ? worst.map(p => `<div class="an-list-row"><div class="an-list-main"><div class="an-list-name"><span class="an-dot ${p.operating_profit<0?'red':''}"></span> <a class="an-product-link" href="${productUrl(p)}" title="Buka produk terkait">${esc(p.product_name)}</a></div><div class="an-list-meta">Kode: ${esc(p.sku || '—')} · ${Number(p.qty || 0).toLocaleString('id-ID')} pcs</div><div class="an-bar"><span style="width:${Math.max(4, Math.min(100, Math.round(Math.abs(Number(p.operating_profit || 0)) / max * 100)))}%;background:${p.operating_profit<0?'#ef4444':'#facc15'}"></span></div></div><div class="an-list-value" style="color:${p.operating_profit<0?'#dc2626':'#a16207'}">${money(p.operating_profit)}</div></div>`).join('') : stateMarkup('empty', 'Belum ada produk untuk ditinjau', 'Tidak ada produk yang membutuhkan perhatian.');
    }
