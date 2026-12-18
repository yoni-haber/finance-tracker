@props(['label'])

@php($tag = $attributes->has('href') ? 'a' : 'button')

<{{ $tag }}
    @if ($tag === 'button') type="button" @endif
    {{ $attributes->class('app-button-primary') }}
    aria-label="{{ $label }}" aria-keyshortcuts="N" title="{{ $label }} (N)"
>@if ($slot->isEmpty())+ {{ $label }}@else{{ $slot }}@endif</{{ $tag }}>
