@props(['label', 'value', 'tone' => 'neutral', 'mono' => true])

<x-ui.card {{ $attributes->class('flex flex-col gap-1') }}>
    <p class="text-sm font-medium text-slate-600">{{ $label }}</p>
    <p @class([
        'text-xl font-semibold tracking-tight',
        'font-mono' => $mono,
        'text-slate-900' => $tone === 'neutral',
        'text-emerald-700' => $tone === 'good',
        'text-red-700' => $tone === 'bad',
    ])>{{ $value }}</p>
    <p class="text-xs text-slate-500">{{ $slot }}</p>
</x-ui.card>
