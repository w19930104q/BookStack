<?php

namespace BookStack\Entities\Repos;

use BookStack\Activity\ActivityType;
use BookStack\Entities\Models\Bookshelf;
use BookStack\Entities\Queries\BookQueries;
use BookStack\Entities\Tools\TrashCan;
use BookStack\Facades\Activity;
use BookStack\Util\DatabaseTransaction;
use Exception;

class BookshelfRepo
{
    public function __construct(
        protected BaseRepo $baseRepo,
        protected BookQueries $bookQueries,
        protected TrashCan $trashCan,
    ) {
    }

    /**
     * Create a new shelf in the system.
     */
    public function create(array $input, array $bookIds): Bookshelf
    {
        return (new DatabaseTransaction(function () use ($input, $bookIds) {
            $shelf = $this->baseRepo->create(new Bookshelf(), $input);
            $this->baseRepo->updateCoverImage($shelf, $input['image'] ?? null);
            $this->updateBooks($shelf, $bookIds);
            Activity::add(ActivityType::BOOKSHELF_CREATE, $shelf);
            return $shelf;
        }))->run();
    }

    /**
     * Update an existing shelf in the system using the given input.
     */
    public function update(Bookshelf $shelf, array $input, ?array $bookIds): Bookshelf
    {
        return (new DatabaseTransaction(function () use ($shelf, $input, $bookIds) {
            $shelf = $this->baseRepo->update($shelf, $input);

            if (!is_null($bookIds)) {
                $this->updateBooks($shelf, $bookIds);
            }

            if (array_key_exists('image', $input)) {
                $this->baseRepo->updateCoverImage($shelf, $input['image'], $input['image'] === null);
            }

            Activity::add(ActivityType::BOOKSHELF_UPDATE, $shelf);

            return $shelf;
        }))->run();
    }

    /**
     * Update which books are assigned to this shelf by syncing the given book ids.
     * Function ensures the managed books are visible to the current user and existing,
     * and that the user does not alter the assignment of books that are not visible to them.
     *
     * The order of book IDs in the input array determines the shelf ordering.
     * Invalid, empty, and zero-valued IDs are filtered out.
     * Books already in the shelf but not visible to the current user are preserved
     * and placed after all user-visible books.
     */
    protected function updateBooks(Bookshelf $shelf, array $bookIds): void
    {
        // Filter to valid positive integer IDs, preserving keys for order mapping.
        // This handles edge cases like explode(',', '') producing [''] or trailing commas.
        $bookIds = array_filter($bookIds, function ($id) {
            return is_numeric($id) && intval($id) > 0;
        });

        // Re-index the filtered array to ensure consecutive integer keys
        // starting from 0, since array_filter preserves original keys.
        $bookIds = array_values($bookIds);

        $numericIDs = collect($bookIds)->map(function ($id) {
            return intval($id);
        });

        // Preserve non-visible books that already exist in the shelf.
        // These are placed after all user-visible books to maintain their
        // shelf membership without leaking visibility.
        $existingBookIds = $shelf->books()->pluck('id')->toArray();
        $visibleExistingBookIds = $this->bookQueries->visibleForList()
            ->whereIn('id', $existingBookIds)
            ->pluck('id')
            ->toArray();
        $nonVisibleExistingBookIds = array_values(array_diff($existingBookIds, $visibleExistingBookIds));

        $newIdsToAssign = $this->bookQueries->visibleForList()
            ->whereIn('id', $numericIDs->values()->toArray())
            ->pluck('id')
            ->toArray();

        $maxNewIndex = max($numericIDs->keys()->toArray() ?: [0]);

        $syncData = [];
        foreach ($newIdsToAssign as $id) {
            // Use the key (position) of the book ID in the filtered array as the shelf order.
            $syncData[$id] = ['order' => $numericIDs->search($id, strict: true)];
        }

        foreach ($nonVisibleExistingBookIds as $index => $id) {
            $syncData[$id] = ['order' => $maxNewIndex + ($index + 1)];
        }

        $shelf->books()->sync($syncData);
    }

    /**
     * Remove a bookshelf from the system.
     *
     * @throws Exception
     */
    public function destroy(Bookshelf $shelf): void
    {
        $this->trashCan->softDestroyShelf($shelf);
        Activity::add(ActivityType::BOOKSHELF_DELETE, $shelf);
        $this->trashCan->autoClearOld();
    }
}
