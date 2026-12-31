<x-ui.card>
    <h2 class="text-lg font-semibold">{{ __('Data backup') }}</h2>
    @if ($folder)
        <p class="mt-1 text-sm text-slate-600">{{ __('After every import a copy is saved to :folder. The last :count are kept.', ['folder' => $folder, 'count' => config('backup.keep')]) }}</p>
        <p class="mt-1 text-sm text-slate-600">{{ __('Last backup') }}: <b>{{ $latest?->format('j. n. Y H:i') ?? __('none yet') }}</b></p>
    @endif
    <p class="mt-1 text-sm text-slate-600">{{ __('The file contains all your data unencrypted, so keep it somewhere safe.') }}</p>
    <p class="mt-1 text-sm text-slate-600">{{ __('To restore it, replace the file database/database.sqlite with it while the app is not in use.') }}</p>

    @if (session('backup_status'))
        <x-ui.alert class="mt-4">{{ session('backup_status') }}</x-ui.alert>
    @endif
    @error('backup')
        <x-ui.alert variant="error" class="mt-4">{{ $message }}</x-ui.alert>
    @enderror

    <div class="mt-6 flex flex-col gap-3">
        @if ($folder)
            <x-ui.button type="button" wire:click="backUp">{{ __('Back up now') }}</x-ui.button>
        @endif
        <x-ui.button :href="route('backup')" :variant="$folder ? 'secondary' : 'primary'">{{ __('Download backup') }}</x-ui.button>
    </div>
</x-ui.card>
