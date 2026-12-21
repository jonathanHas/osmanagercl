<?php

namespace App\Services\ProductSearch;

/**
 * Inputs for one product search. Immutable; built by the JSON endpoint and
 * by ProductController@index (server-rendered first page).
 */
final readonly class ProductSearchCriteria
{
    public const MAX_PER_PAGE = 50;

    public string $q;

    public int $page;

    public int $perPage;

    /**
     * @param  string[]  $excludeIds
     */
    public function __construct(
        ?string $q = null,
        public bool $stocked = true,
        public ?string $supplierId = null,
        public ?string $categoryId = null,
        public array $excludeIds = [],
        int $page = 1,
        int $perPage = 20,
        /** Add `on_till` (shown as a till button) to each result; one extra POS query. */
        public bool $withTill = false,
        /** Add `incoming` (quantities on un-received delivery dockets) to each result; one extra query. */
        public bool $withIncoming = false,
        /**
         * With `stocked` on, also keep till buttons that are not marked as
         * stocked, and list till buttons first. Sets `on_till` like `withTill`.
         */
        public bool $orTill = false,
    ) {
        $this->q = trim((string) $q);
        $this->page = max(1, $page);
        $this->perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
    }
}
