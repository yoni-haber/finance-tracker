@props([
    'title',
    'description',
])

<div class="flex w-full flex-col text-center">
    <flux:heading size="xl" class="text-app-ink">{{ $title }}</flux:heading>
    <flux:subheading class="text-app-muted">{{ $description }}</flux:subheading>
</div>
