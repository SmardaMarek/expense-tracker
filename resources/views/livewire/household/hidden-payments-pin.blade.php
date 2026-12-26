<x-ui.card>
    <h2 class="text-lg font-semibold">{{ __('PIN for hidden payments') }}</h2>
    <p class="mt-1 text-sm text-slate-600">{{ __('With a PIN set, showing a hidden payment asks for it. Hiding never does.') }}</p>

    @if (session('pin_status'))
        <x-ui.alert class="mt-4">{{ session('pin_status') }}</x-ui.alert>
    @endif

    <form wire:submit="save" class="mt-6 space-y-4">
        @if ($hasPin)
            <x-ui.field name="current_pin" type="password" :label="__('Current PIN')" autocomplete="off" inputmode="numeric" maxlength="8" />
        @endif
        <x-ui.field name="pin" type="password" :label="$hasPin ? __('New PIN') : __('PIN')" autocomplete="off" inputmode="numeric" maxlength="8" />
        <p class="text-xs text-slate-500">{{ __('Use 4 to 8 digits.') }}</p>
        <x-ui.field name="pin_confirmation" type="password" :label="__('Confirm PIN')" autocomplete="off" inputmode="numeric" maxlength="8" />

        <x-ui.button class="w-full">{{ $hasPin ? __('Change PIN') : __('Set PIN') }}</x-ui.button>
        @if ($hasPin)
            <x-ui.button type="button" variant="danger" class="w-full" wire:click="remove">{{ __('Remove PIN') }}</x-ui.button>
        @endif
    </form>
</x-ui.card>
