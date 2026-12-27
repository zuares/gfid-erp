@props(['href' => null, 'variant' => 'primary', 'size' => 'normal', 'type' => 'button'])
@php
    $variant = in_array($variant, ['primary', 'ghost', 'danger'], true) ? $variant : 'primary';
    $size = in_array($size, ['normal', 'small'], true) ? $size : 'normal';
    $classes = 'gf-button gf-button--'.$variant.($size === 'small' ? ' gf-button--small' : '');
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</button>
@endif
