@props(['href' => null, 'variant' => 'primary', 'type' => 'button'])
@php
    $variant = in_array($variant, ['primary', 'ghost', 'danger'], true) ? $variant : 'primary';
    $classes = 'gf-button gf-button--'.$variant;
@endphp
@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</button>
@endif
