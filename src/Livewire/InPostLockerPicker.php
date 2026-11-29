<?php

declare(strict_types=1);

namespace Core45\InPost\Livewire;

use Core45\InPost\Handlers\InPostLockerHandler;
use Core45\InPost\Models\PaczkomatPoint;
use Core45\Shipping\Contracts\ShippingHandler;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The InPost locker picker, mounted by the host from InPostLockerHandler::pickerComponent().
 *
 * It only tells the checkout which point the customer clicked: it dispatches
 * ShippingHandler::DELIVERY_POINT_SELECTED_EVENT with {handler, code}, and the host resolves
 * that pair server-side through the handler. It holds no point object, only the highlighted code.
 */
final class InPostLockerPicker extends Component
{
    public const string NAME = 'inpost-locker-picker';

    /** Event a host may listen to when the customer clears the chosen point. */
    public const string CLEARED_EVENT = 'delivery-point-clear';

    /**
     * The searched columns, as literal SQL: plain columns, so the query is the same on MySQL
     * and SQLite. '!' escapes LIKE wildcards typed by the customer; ESCAPE works on both.
     * Point code and postcode match as a prefix (they are typed from the start); city and
     * street match anywhere in the text.
     *
     * @var array<literal-string, bool> condition => true when it is a prefix match
     */
    private const array SEARCH_CONDITIONS = [
        "name LIKE ? ESCAPE '!'" => true,
        "postcode LIKE ? ESCAPE '!'" => true,
        "city LIKE ? ESCAPE '!'" => false,
        "street LIKE ? ESCAPE '!'" => false,
    ];

    /** Shorter searches match too many points to be useful, and only force a table scan. */
    public const int MIN_SEARCH_LENGTH = 2;

    private const int MAX_SEARCH_LENGTH = 100;

    /** Caps "show more", so one picker never loads more than PER_PAGE * MAX_PAGES rows. */
    private const int MAX_PAGES = 20;

    private const int PER_PAGE = 10;

    public string $search = '';

    /** The InPost name of the highlighted point; display state only. */
    public ?string $selectedCode = null;

    public bool $showDropdown = false;

    /** Locked: only loadMore() moves it, so a crafted request cannot ask for the whole table. */
    #[Locked]
    public int $currentPage = 1;

    public function updatedSearch(): void
    {
        $this->showDropdown = true;
        $this->selectedCode = null;
        $this->currentPage = 1;
    }

    public function showInitialDropdown(): void
    {
        $this->showDropdown = true;
    }

    /**
     * Null-safe: a code that is not an operating point (tampered, or switched off since the
     * list rendered) selects nothing.
     */
    public function selectDeliveryPoint(mixed $code): void
    {
        if (!is_string($code) || trim($code) === '') {
            return;
        }

        $point = PaczkomatPoint::query()->operating()->where('name', trim($code))->first();

        if (!$point instanceof PaczkomatPoint) {
            return;
        }

        $this->selectedCode = $point->name;
        $this->search = $point->name;
        $this->showDropdown = false;
        $this->dispatch(ShippingHandler::DELIVERY_POINT_SELECTED_EVENT, handler: InPostLockerHandler::KEY, code: $point->name);
    }

    public function closeDropdown(): void
    {
        $this->showDropdown = false;
    }

    public function clearSelection(): void
    {
        $this->selectedCode = null;
        $this->search = '';
        $this->dispatch(self::CLEARED_EVENT);
    }

    public function loadMore(): void
    {
        $this->currentPage = min(self::MAX_PAGES, $this->currentPage + 1);
    }

    public function render(): View
    {
        $deliveryPoints = new Collection;
        $hasMoreResults = false;

        if ($this->showDropdown) {
            $query = $this->searchQuery();
            $limit = self::PER_PAGE * max(1, min(self::MAX_PAGES, $this->currentPage));
            $deliveryPoints = (clone $query)->orderBy('name')->limit($limit + 1)->get();
            $hasMoreResults = $deliveryPoints->count() > $limit;
            $deliveryPoints = $deliveryPoints->take($limit);
        }

        return view('inpost::livewire.inpost-locker-picker', [
            'deliveryPoints' => $deliveryPoints,
            'hasMoreResults' => $hasMoreResults,
        ]);
    }

    /**
     * @return Builder<PaczkomatPoint>
     */
    private function searchQuery(): Builder
    {
        $query = PaczkomatPoint::query()->operating();
        $search = trim(mb_substr($this->search, 0, self::MAX_SEARCH_LENGTH));

        if ($search === '') {
            return $query;
        }

        if (mb_strlen($search) < self::MIN_SEARCH_LENGTH) {
            return $query->whereRaw('1 = 0');
        }

        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);

        // One nested group, so the OR branches cannot escape the operating() filter.
        return $query->where(function (Builder $query) use ($escaped): void {
            foreach (self::SEARCH_CONDITIONS as $condition => $isPrefix) {
                $query->orWhereRaw($condition, [$isPrefix ? $escaped.'%' : '%'.$escaped.'%']);
            }
        });
    }
}
