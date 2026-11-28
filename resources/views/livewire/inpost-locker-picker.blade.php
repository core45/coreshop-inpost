<div class="relative" x-data="{ open: @entangle('showDropdown') }">
    <div class="relative">
        <input
            type="text"
            wire:model.live.debounce.300ms="search"
            wire:click="showInitialDropdown"
            class="w-full px-4 py-2 theme-border theme-rounded theme-bg-2"
            placeholder="{{ __('inpost::messages.picker.search_placeholder') }}"
            aria-label="{{ __('inpost::messages.picker.search_placeholder') }}"
            @focus="open = true"
            autocomplete="off"
        >
        @if($selectedCode !== null)
            <button
                wire:click="clearSelection"
                class="absolute right-2 top-1/2 transform -translate-y-1/2 hover:text-red-600"
                type="button"
                aria-label="{{ __('inpost::messages.picker.clear') }}"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
            </button>
        @endif
    </div>

    @if($showDropdown && $deliveryPoints->isNotEmpty())
        <div
            class="absolute z-10 w-full mt-1 theme-color-2 theme-rounded shadow-lg border"
            wire:click.outside="closeDropdown"
            style="max-height: 70vh; overflow-y: auto;"
        >
            <ul class="py-1 bg-gray-100">
                @foreach($deliveryPoints as $point)
                    <li
                        wire:key="inpost-point-{{ $point->id }}"
                        wire:click="selectDeliveryPoint(@js($point->name))"
                        class="px-4 py-2 hover:bg-gray-100 cursor-pointer {{ $selectedCode === $point->name ? 'bg-gray-50' : '' }}"
                    >
                        <div class="font-bold text-gray-600">{{ $point->name }}</div>
                        <div class="text-sm text-gray-600">
                            <b>{{ __('inpost::messages.picker.address') }}: </b>{{ implode(', ', $point->addressLines()) }}<br>
                            @if(filled($point->location_description))
                                <b>{{ __('inpost::messages.picker.location_description') }}: </b>{{ $point->location_description }}<br>
                            @endif
                        </div>
                    </li>
                @endforeach

                @if($hasMoreResults)
                    <li
                        class="px-4 py-3 text-center border-t hover:bg-gray-200 transition-colors duration-200"
                        wire:mouseover="loadMore"
                    >
                        <div class="w-full text-center text-blue-600 font-medium">
                            <span wire:loading.remove wire:target="loadMore">{{ __('inpost::messages.picker.show_more') }}</span>
                            <span wire:loading wire:target="loadMore">{{ __('inpost::messages.picker.loading') }}</span>
                        </div>
                    </li>
                @endif
            </ul>
        </div>
    @elseif($showDropdown && trim($search) !== '')
        <div class="absolute z-10 w-full mt-1 theme-color-2 theme-rounded shadow-lg border">
            <div class="px-4 py-2 text-gray-500">
                {{ __('inpost::messages.picker.not_found') }}
            </div>
        </div>
    @endif
</div>
