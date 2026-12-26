@props(['tone' => 'neutral'])
@php($tone = in_array($tone, ['neutral', 'success', 'warning', 'danger'], true) ? $tone : 'neutral')
<span {{ $attributes->merge(['class' => 'gf-badge gf-badge--'.$tone]) }}>{{ $slot }}</span>
