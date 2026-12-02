<?php

namespace Tests\Sorting;

use BookStack\Entities\Models\Book;
use BookStack\Entities\Repos\BookshelfRepo;
use BookStack\Sorting\BookSortMap;
use BookStack\Sorting\BookSortMapItem;
use BookStack\Sorting\BookSorter;
use Tests\TestCase;

class ShelfBookSortIndependenceTest extends TestCase
{
    /**
     * 用三本书、一次书架重排、一次章节目录和一次刷新，观察两个层级。
     * 验证上层（书架）排序身份与下层（书籍章节）排序身份不会串位。
     */
    public function test_shelf_book_sort_identities_do_not_cross()
    {
        // --- 1. 创建三本书，每本带章节 ---
        $bookA = $this->entities->newBook(['name' => 'Book Alpha']);
        $bookB = $this->entities->newBook(['name' => 'Book Beta']);
        $bookC = $this->entities->newBook(['name' => 'Book Gamma']);

        $chA1 = $this->entities->newChapter(['name' => 'Alpha Ch1'], $bookA);
        $chA2 = $this->entities->newChapter(['name' => 'Alpha Ch2'], $bookA);
        $chA3 = $this->entities->newChapter(['name' => 'Alpha Ch3'], $bookA);

        $chB1 = $this->entities->newChapter(['name' => 'Beta Ch1'], $bookB);
        $chB2 = $this->entities->newChapter(['name' => 'Beta Ch2'], $bookB);

        $chC1 = $this->entities->newChapter(['name' => 'Gamma Ch1'], $bookC);

        $bookAInitialOrder = $this->getChapterOrder($bookA);
        $bookBInitialOrder = $this->getChapterOrder($bookB);
        $bookCInitialOrder = $this->getChapterOrder($bookC);

        // --- 2. 创建书架，初始顺序 A, B, C ---
        $shelf = $this->entities->newShelf(['name' => 'Test Shelf']);
        $shelfRepo = app(BookshelfRepo::class);
        $shelfRepo->update($shelf, ['name' => 'Test Shelf'], [
            (string) $bookA->id, (string) $bookB->id, (string) $bookC->id,
        ]);

        $shelfOrder = $shelf->fresh()->visibleBooks()->pluck('id')->toArray();
        $this->assertEquals([$bookA->id, $bookB->id, $bookC->id], $shelfOrder);

        $this->assertEquals($bookAInitialOrder, $this->getChapterOrder($bookA));
        $this->assertEquals($bookBInitialOrder, $this->getChapterOrder($bookB));
        $this->assertEquals($bookCInitialOrder, $this->getChapterOrder($bookC));

        // --- 3. 书架重排：C, A, B ---
        $shelfRepo->update($shelf, ['name' => 'Test Shelf'], [
            (string) $bookC->id, (string) $bookA->id, (string) $bookB->id,
        ]);

        $shelfOrder = $shelf->fresh()->visibleBooks()->pluck('id')->toArray();
        $this->assertEquals(
            [$bookC->id, $bookA->id, $bookB->id],
            $shelfOrder,
            'Shelf order should reflect the reorder: C, A, B'
        );

        // --- 4. 刷新（模拟返回书架页）---
        $shelf->refresh();
        $shelfOrder = $shelf->visibleBooks()->pluck('id')->toArray();
        $this->assertEquals(
            [$bookC->id, $bookA->id, $bookB->id],
            $shelfOrder,
            'Shelf order must persist after refresh'
        );

        // --- 5. 章节 TOC 顺序未受书架重排影响 ---
        $this->assertEquals($bookAInitialOrder, $this->getChapterOrder($bookA));
        $this->assertEquals($bookBInitialOrder, $this->getChapterOrder($bookB));
        $this->assertEquals($bookCInitialOrder, $this->getChapterOrder($bookC));

        // --- 6. 重排 bookC 的章节 ---
        $sortMap = new BookSortMap();
        $reversed = array_reverse($bookCInitialOrder);
        foreach ($reversed as $index => $chapterId) {
            $sortMap->addItem(new BookSortMapItem($chapterId, $index, null, 'chapter', $bookC->id));
        }

        $sorter = app(BookSorter::class);
        $sorter->sortUsingMap($sortMap);

        // --- 7. 章节重排后书架顺序不受影响 ---
        $shelf->refresh();
        $shelfOrder = $shelf->visibleBooks()->pluck('id')->toArray();
        $this->assertEquals(
            [$bookC->id, $bookA->id, $bookB->id],
            $shelfOrder,
            'Shelf order must NOT be affected by chapter reorder'
        );

        // --- 8. 章节目录顺序正确更新 ---
        $bookC->refresh();
        $this->assertEquals($reversed, $this->getChapterOrder($bookC));

        // --- 9. 其他书不受影响 ---
        $bookA->refresh();
        $bookB->refresh();
        $this->assertEquals($bookAInitialOrder, $this->getChapterOrder($bookA));
        $this->assertEquals($bookBInitialOrder, $this->getChapterOrder($bookB));

        // --- 10. 最终刷新验证双层级独立 ---
        $shelf->refresh();
        $shelfOrder = $shelf->visibleBooks()->pluck('id')->toArray();
        $this->assertEquals(
            [$bookC->id, $bookA->id, $bookB->id],
            $shelfOrder,
            'Final: shelf order must persist'
        );
        $this->assertEquals($reversed, $this->getChapterOrder($bookC),
            'Final: chapter order must persist');
    }

    /**
     * 模拟 explode(',', '') 产生的 [''] 输入 — 经过滤后成为空数组，
     * sync([]) 会清空书架。此行为与旧代码一致（intval('') → 0 → whereIn 找不到）。
     */
    public function test_empty_string_input_filters_to_empty_and_syncs_empty()
    {
        $book = $this->entities->newBook(['name' => 'Lone Book']);
        $shelf = $this->entities->newShelf(['name' => 'Lone Shelf']);
        $shelfRepo = app(BookshelfRepo::class);

        $shelfRepo->update($shelf, ['name' => 'Lone Shelf'], [(string) $book->id]);
        $this->assertCount(1, $shelf->fresh()->books);

        // 模拟 explode(',', '') → ['']
        $shelfRepo->update($shelf, ['name' => 'Lone Shelf'], ['']);

        // 过滤后为空 → sync([]) 清空书架
        $this->assertCount(0, $shelf->fresh()->books,
            'Empty string input filters to empty, syncs empty');
    }

    /**
     * 测试带有尾部逗号的输入不会导致排序错误。
     */
    public function test_trailing_comma_in_book_ids_is_handled()
    {
        $bookA = $this->entities->newBook(['name' => 'Trail A']);
        $bookB = $this->entities->newBook(['name' => 'Trail B']);

        $shelf = $this->entities->newShelf(['name' => 'Trail Shelf']);
        $shelfRepo = app(BookshelfRepo::class);

        // 模拟 explode(',', 'idA,idB,') → ['idA', 'idB', '']
        $shelfRepo->update($shelf, ['name' => 'Trail Shelf'], [
            (string) $bookA->id,
            (string) $bookB->id,
            '',
        ]);

        $shelfOrder = $shelf->fresh()->visibleBooks()->pluck('id')->toArray();
        $this->assertEquals([$bookA->id, $bookB->id], $shelfOrder,
            'Trailing comma empty string should be filtered out');
    }

    protected function getChapterOrder(Book $book): array
    {
        return $book->fresh()->chapters()->orderBy('priority')->pluck('id')->toArray();
    }
}
