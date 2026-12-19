@props(['payment', 'due', 'isNext'])

<div data-payment-actions class="grid grid-cols-[5.5rem_auto] min-h-11 items-center justify-end gap-3 text-sm whitespace-nowrap">
    @if ($isNext)
        <button type="button" wire:click="markDone({{ $payment->id }}, '{{ $due->toDateString() }}')" wire:loading.attr="disabled" class="app-button-primary px-3 text-xs">
            Mark done <span class="sr-only">{{ $payment->name }} due {{ $due->format('j M Y') }}</span>
        </button>
    @else
        <span class="app-muted text-center text-xs">Later date</span>
    @endif
    <flux:dropdown position="bottom" align="end">
        <button type="button" data-payment-menu class="app-link inline-flex min-h-11 items-center gap-1">
            More<span class="sr-only"> for {{ $payment->name }} due {{ $due->format('j M Y') }}</span>
            <flux:icon.chevron-down class="size-4" />
        </button>
        <flux:menu>
            @if ($isNext)
                <flux:menu.item wire:click="openRecord({{ $payment->id }}, '{{ $due->toDateString() }}')">Record transaction</flux:menu.item>
                <flux:menu.separator />
            @endif
            <flux:menu.item wire:click="edit({{ $payment->id }})">Edit plan</flux:menu.item>
            <flux:menu.item wire:click="confirmDelete({{ $payment->id }})" variant="danger">Delete plan</flux:menu.item>
        </flux:menu>
    </flux:dropdown>
</div>
