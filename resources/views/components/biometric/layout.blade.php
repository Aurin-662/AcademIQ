@props(['title' => '', 'subtitle' => null])
<x-layouts.app :title="$title" :subtitle="$subtitle">
    <x-biometric.simulation-banner />
    {{ $slot }}
</x-layouts.app>
