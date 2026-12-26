@php
    $productName = $item->item_name ?: ($item->item_name_snapshot ?: 'Produk');
    $marketplaceSku = $item->marketplace_sku ?: ($item->model_sku ?: ($item->item_sku ?: $item->external_sku));
    $imageUrl = trim((string) $item->image_url);
    $hasImage = str_starts_with($imageUrl, 'https://') || str_starts_with($imageUrl, 'http://') || (str_starts_with($imageUrl, '/') && ! str_starts_with($imageUrl, '//'));
@endphp
<div class="rr-product">
    <span class="rr-product-image" aria-hidden="true">
        <i class="bi bi-box-seam"></i>
        @if ($hasImage)
            <img src="{{ $imageUrl }}" alt="" loading="lazy" onerror="this.remove()">
        @endif
    </span>
    <div class="rr-product-copy">
        <strong>{{ $productName }}</strong>
        <small>SKU {{ $marketplaceSku ?: '—' }} · {{ $item->qty }} pcs</small>
    </div>
</div>
