@props(['label', 'options', 'selected', 'action'])

<div role="group" aria-label="{{ $label }}" {{ $attributes->class('inline-flex rounded-md border border-slate-300 bg-slate-100 p-0.5 text-sm') }}>
    @foreach ($options as $value => $option)
        <button
            type="button"
            wire:click="{{ $action }}('{{ $value }}')"
            aria-pressed="{{ $value === $selected ? 'true' : 'false' }}"
            @class([
                'rounded px-3 py-1 font-medium focus:outline-none focus:ring-2 focus:ring-indigo-500',
                'bg-white text-indigo-700 shadow-sm' => $value === $selected,
                'text-slate-600 hover:text-slate-900' => $value !== $selected,
            ])
        >{{ $option }}</button>
    @endforeach
</div>
