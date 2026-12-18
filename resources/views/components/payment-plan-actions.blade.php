@props(['payment'])

<flux:dropdown position="bottom" align="end">
    <button type="button" class="app-link inline-flex min-h-11 items-center gap-1 text-sm">
        Manage plan <span class="sr-only">{{ $payment->name }}</span>
        <flux:icon.chevron-down class="size-4" />
    </button>
    <flux:menu>
        <flux:menu.item wire:click="edit({{ $payment->id }})">Edit plan</flux:menu.item>
        <flux:menu.item wire:click="confirmDelete({{ $payment->id }})" variant="danger">Delete plan</flux:menu.item>
    </flux:menu>
</flux:dropdown>
