{{-- Tabs across every office label page: one tab per kind of label, with a
     badge for what is waiting to print. The Fruit & veg signs page sits under
     /fruit-veg with its own permission, so each side checks the other's. --}}
@php
    $current = $current ?? '';
    $user = auth()->user();
    $canLabels = $user?->hasPermission('labels.print') ?? false;
    $canSigns = $user?->hasPermission('fruit_veg.operate') ?? false;
    $shelfWaiting = $canLabels ? app(\App\Services\LabelQueueService::class)->countsByEventType()['total'] : 0;
    $signsWaiting = $canSigns ? \App\Models\VegPrintQueue::count() : 0;

    $tabs = [];
    if ($canLabels) {
        $tabs[] = ['key' => 'shelf', 'label' => 'Shelf Labels (A4)', 'url' => route('labels.shelf-labels'), 'waiting' => $shelfWaiting, 'noun' => 'product'];
        $tabs[] = ['key' => 'zebra', 'label' => 'Zebra Labels', 'url' => route('labels.zebra'), 'waiting' => 0, 'noun' => ''];
        $tabs[] = ['key' => 'translate', 'label' => 'Translated Labels', 'url' => route('labels.zebra', ['view' => 'translations']), 'waiting' => 0, 'noun' => ''];
    }
    if ($canSigns) {
        $tabs[] = ['key' => 'signs', 'label' => 'Fruit & veg signs', 'url' => route('fruit-veg.labels'), 'waiting' => $signsWaiting, 'noun' => 'sign'];
    }
@endphp
@if (count($tabs) > 1)
<div class="flex flex-wrap items-center gap-2 mb-5">
    @foreach ($tabs as $tab)
        <a href="{{ $tab['url'] }}"
           @if ($current === $tab['key']) aria-current="page" @endif
           class="inline-flex items-center gap-2 px-3 py-1.5 rounded-md text-sm font-medium transition {{ $current === $tab['key'] ? 'bg-gray-900 text-white' : 'bg-white border border-gray-300 text-gray-700 hover:bg-gray-50' }}">
            {{ $tab['label'] }}
            @if ($tab['waiting'] > 0)
                <span class="inline-flex items-center justify-center min-w-[1.25rem] rounded-full bg-amber-500 px-1.5 text-xs font-semibold text-white"
                      title="{{ $tab['waiting'] }} {{ Str::plural($tab['noun'], $tab['waiting']) }} needing labels">{{ $tab['waiting'] }}</span>
            @endif
        </a>
    @endforeach
</div>
@endif
