<x-ui.card>
    <h2 class="text-lg font-semibold">{{ __('Data backup') }}</h2>
    <p class="mt-1 text-sm text-slate-600">{{ __('The file contains all your data unencrypted, so keep it somewhere safe.') }}</p>
    <p class="mt-1 text-sm text-slate-600">{{ __('To restore it, replace the file database/database.sqlite with it while the app is not in use.') }}</p>

    <x-ui.button :href="route('backup')" class="mt-6 w-full">{{ __('Download backup') }}</x-ui.button>
</x-ui.card>
