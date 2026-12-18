@push('styles')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
@endpush

@push('scripts')
    @fluxScripts
@endpush

<x-filament-panels::layout>
    <div class="min-w-0 py-8">
        {{ $slot }}
    </div>

    <flux:toast.group>
        <flux:toast />
    </flux:toast.group>
</x-filament-panels::layout>
