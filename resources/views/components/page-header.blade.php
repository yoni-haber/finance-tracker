@props(['title', 'description' => null, 'descriptionClass' => 'max-w-2xl'])

<header @class([
    'app-page-header' => $description,
    '@container flex flex-wrap items-center gap-3' => ! $description,
])>
    <div class="min-w-0 mr-auto">
        <h1 @class(['app-page-title', 'max-sm:text-2xl max-[22rem]:text-xl' => ! $description])>{{ $title }}</h1>
        @if ($description)
            <p class="mt-2 text-sm app-muted {{ $descriptionClass }}">{{ $description }}</p>
        @endif
    </div>
    @isset($period)
        <div {{ $period->attributes->class(['order-last flex w-full flex-wrap items-center gap-2']) }}>
            {{ $period }}
        </div>
    @endisset
    @if ($slot->isNotEmpty())
        <div class="flex flex-wrap items-center gap-2">{{ $slot }}</div>
    @endif
</header>
