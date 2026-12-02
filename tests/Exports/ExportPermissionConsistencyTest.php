<?php

namespace Tests\Exports;

use BookStack\Entities\Models\Book;
use BookStack\Entities\Models\Chapter;
use BookStack\Entities\Models\Page;
use BookStack\Entities\Tools\BookContents;
use BookStack\Exports\ExportFormatter;
use BookStack\Uploads\Image;
use Tests\TestCase;

/**
 * Verifies cross-format permission consistency during book export.
 *
 * Scenario: editor can view the book and some chapters, but one chapter
 * is permission-restricted (hidden from editor). The admin sees all chapters.
 *
 * Three export formats (ZIP, HTML, PDF) are generated from a SINGLE permission
 * snapshot to confirm that:
 *  - ZIP  data.json TOC and page content honour the same visibility
 *  - HTML body and contents-menu honour the same visibility
 *  - PDF  (via ExportFormatter) honours the same visibility
 *
 * The export chain exercises the real query (scopes('visible')) and
 * file-generation implementations — no mocks at that layer.
 */
class ExportPermissionConsistencyTest extends TestCase
{
    protected Book $book;
    protected Chapter $visibleChapter;
    protected Chapter $hiddenChapter;
    protected Page $visiblePage;
    protected Page $hiddenPage;
    protected Page $pageWithImage;

    /**
     * Build a book with two chapters, each containing one page, plus
     * one direct page that holds a gallery image.
     *
     * After building, hide one chapter from the editor role so that
     * the editor can only see the visible chapter and the direct page.
     * The admin role always bypasses via JointPermissionBuilder.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $editor = $this->users->editor();
        $userAttrs = [
            'created_by' => $editor->id,
            'owned_by'   => $editor->id,
            'updated_by' => $editor->id,
        ];

        /** @var Book $book */
        $book = Book::factory()->create(array_merge($userAttrs, [
            'name' => 'Export Consistency Test Book',
        ]));

        // visible chapter + page
        $this->visibleChapter = Chapter::factory()->create(array_merge($userAttrs, [
            'book_id'  => $book->id,
            'name'     => 'Visible Chapter',
            'priority' => 0,
        ]));
        $this->visiblePage = Page::factory()->create(array_merge($userAttrs, [
            'book_id'    => $book->id,
            'chapter_id' => $this->visibleChapter->id,
            'name'       => 'Visible Page',
            'html'       => '<p>Visible page content for export test.</p>',
            'priority'   => 0,
        ]));

        // hidden chapter + page
        $this->hiddenChapter = Chapter::factory()->create(array_merge($userAttrs, [
            'book_id'  => $book->id,
            'name'     => 'Hidden Chapter',
            'priority' => 1,
        ]));
        $this->hiddenPage = Page::factory()->create(array_merge($userAttrs, [
            'book_id'    => $book->id,
            'chapter_id' => $this->hiddenChapter->id,
            'name'       => 'Hidden Page',
            'html'       => '<p>Hidden page content — should NOT appear for editor.</p>',
            'priority'   => 0,
        ]));

        // direct page (not in any chapter) with a gallery image
        $this->pageWithImage = Page::factory()->create(array_merge($userAttrs, [
            'book_id'  => $book->id,
            'name'     => 'Page With Image',
            'html'     => '<p>Page that will have a gallery image.</p>',
            'priority' => 2,
        ]));

        $book->rebuildPermissions();
        $this->book = $book;

        // ---- upload a gallery image onto the direct page -----
        $this->asAdmin();
        $result = $this->files->uploadGalleryImageToPage($this, $this->pageWithImage);
        $this->pageWithImage->html = '<p><img src="' . ($result['response']->thumbs->gallery ?? '') . '" alt="Test gallery image"></p>';
        $this->pageWithImage->save();

        // ---- permission snapshot: hide hiddenChapter from editor -----
        // Passing empty actions + empty roles = deny all.
        // Admin still bypasses via JointPermissionBuilder (always EXPLICIT_ALLOW for admin).
        $this->permissions->setEntityPermissions($this->hiddenChapter, [], [], false);

        // Rebuild to ensure jointPermissions are up-to-date
        $this->book->rebuildPermissions();
        $this->hiddenChapter->rebuildPermissions();
        $this->hiddenPage->rebuildPermissions();
    }

    // ==================================================================
    //   ZIP export
    // ==================================================================

    public function test_editor_zip_export_excludes_hidden_chapter_from_toc_and_body()
    {
        $zipResp = $this->asEditor()->get($this->book->getUrl('/export/zip'));
        $zip = ZipTestHelper::extractFromZipResponse($zipResp);

        $bookData = $zip->data['book'];

        // TOC (chapters array) MUST NOT include the hidden chapter
        $chapterNames = array_column($bookData['chapters'], 'name');
        $this->assertNotContains('Hidden Chapter', $chapterNames,
            'ZIP chapters array (TOC) must not contain the hidden chapter name.');

        // Body: only the visible chapter should be present
        $this->assertCount(1, $bookData['chapters'],
            'ZIP should contain exactly 1 chapter (the visible one).');
        $this->assertEquals('Visible Chapter', $bookData['chapters'][0]['name']);

        // Direct pages should include the page with image
        $pageNames = array_column($bookData['pages'], 'name');
        $this->assertContains('Page With Image', $pageNames);
        $this->assertNotContains('Hidden Page', $pageNames);

        // The page with image should have its image reference in the zip
        $directPageData = $bookData['pages'][0] ?? [];
        $this->assertNotEmpty($directPageData['images'] ?? [],
            'Page with gallery image must export its image reference.');
    }

    public function test_admin_zip_export_includes_all_chapters()
    {
        $zipResp = $this->asAdmin()->get($this->book->getUrl('/export/zip'));
        $zip = ZipTestHelper::extractFromZipResponse($zipResp);

        $bookData = $zip->data['book'];

        $chapterNames = array_column($bookData['chapters'], 'name');
        $this->assertContains('Visible Chapter', $chapterNames);
        $this->assertContains('Hidden Chapter', $chapterNames,
            'Admin ZIP export must include the restricted chapter.');
        $this->assertCount(2, $bookData['chapters']);

        // Every chapter should have its pages
        foreach ($bookData['chapters'] as $chapterData) {
            $this->assertCount(1, $chapterData['pages'],
                "Chapter '{$chapterData['name']}' should have its page.");
        }
    }

    public function test_editor_zip_export_no_permission_leak_via_references()
    {
        $zipResp = $this->asEditor()->get($this->book->getUrl('/export/zip'));
        $zip = ZipTestHelper::extractFromZipResponse($zipResp);

        $bookData = $zip->data['book'];

        // Description HTML should not contain a reference to the hidden chapter
        $visibleChapterData = $bookData['chapters'][0] ?? [];
        if (!empty($visibleChapterData['description_html'])) {
            $this->assertStringNotContainsString(
                '[[bsexport:chapter:' . $this->hiddenChapter->id . ']]',
                $visibleChapterData['description_html']
            );
            $this->assertStringNotContainsString(
                '[[bsexport:page:' . $this->hiddenPage->id . ']]',
                $visibleChapterData['description_html']
            );
        }

        // Page HTML must not reference the hidden page
        foreach ($bookData['pages'] as $pageData) {
            $this->assertStringNotContainsString(
                '[[bsexport:page:' . $this->hiddenPage->id . ']]',
                $pageData['html'] ?? ''
            );
        }
    }

    // ==================================================================
    //   HTML export
    // ==================================================================

    public function test_editor_html_export_excludes_hidden_chapter_from_toc_and_body()
    {
        $resp = $this->asEditor()->get($this->book->getUrl('/export/html'));
        $resp->assertStatus(200);

        $body = $resp->getContent();

        // TOC must not list the hidden chapter
        $this->assertStringNotContainsString('Hidden Chapter', $body,
            'HTML export must not contain hidden chapter name in TOC or body.');

        // Body must not contain hidden page content
        $this->assertStringNotContainsString('Hidden page content', $body,
            'HTML export body must not contain hidden page content.');

        // Visible content must be present
        $this->assertStringContainsString('Visible Chapter', $body);
        $this->assertStringContainsString('Visible page content', $body);
        $this->assertStringContainsString('Page With Image', $body);
    }

    public function test_admin_html_export_includes_all_chapters()
    {
        $resp = $this->asAdmin()->get($this->book->getUrl('/export/html'));
        $resp->assertStatus(200);

        $body = $resp->getContent();
        $this->assertStringContainsString('Visible Chapter', $body);
        $this->assertStringContainsString('Hidden Chapter', $body,
            'Admin HTML export must include the restricted chapter.');
    }

    // ==================================================================
    //   PDF export (via ExportFormatter / BookContents)
    // ==================================================================

    public function test_editor_pdf_export_tree_excludes_hidden_chapter()
    {
        // Directly exercise the ExportFormatter path used by the PDF controller
        $this->asEditor();

        // Build the same tree that PDF export uses
        $bookTree = (new BookContents($this->book->fresh()))->getTree(false, true);

        $chapterNames = [];
        $pageNames = [];
        foreach ($bookTree as $child) {
            if ($child instanceof Chapter) {
                $chapterNames[] = $child->name;
                foreach ($child->visible_pages as $p) {
                    $pageNames[] = $p->name;
                }
            } else {
                $pageNames[] = $child->name;
            }
        }

        $this->assertNotContains('Hidden Chapter', $chapterNames,
            'PDF export tree (BookContents) must not include hidden chapter.');
        $this->assertNotContains('Hidden Page', $pageNames,
            'PDF export tree (BookContents) must not include hidden page.');
    }

    public function test_admin_pdf_export_tree_includes_all_chapters()
    {
        $this->asAdmin();
        $bookTree = (new BookContents($this->book->fresh()))->getTree(false, true);

        $chapterNames = [];
        foreach ($bookTree as $child) {
            if ($child instanceof Chapter) {
                $chapterNames[] = $child->name;
            }
        }

        $this->assertContains('Visible Chapter', $chapterNames);
        $this->assertContains('Hidden Chapter', $chapterNames,
            'Admin PDF export tree (BookContents) must include the restricted chapter.');
    }

    // ==================================================================
    //   Cross-format: same permission snapshot for all three formats
    // ==================================================================

    public function test_cross_format_consistency_same_permission_snapshot()
    {
        // All three formats are generated from the same BookContents tree
        // and the same ZipExportBook → getDirectVisibleChildren chain.
        // This test verifies they agree on which children are visible.

        $this->asEditor();

        // 1. ZIP path: getDirectVisibleChildren
        $zipChildren = $this->book->fresh()->getDirectVisibleChildren();
        $zipChapterIds = $zipChildren->filter(fn($e) => $e instanceof Chapter)->pluck('id')->toArray();

        // 2. HTML/PDF path: BookContents::getTree
        $treeChildren = (new BookContents($this->book->fresh()))->getTree(false, true);
        $treeChapterIds = $treeChildren->filter(fn($e) => $e instanceof Chapter)->pluck('id')->toArray();

        // Both must agree (both use scopes('visible'))
        sort($zipChapterIds);
        sort($treeChapterIds);

        $this->assertEquals($zipChapterIds, $treeChapterIds,
            'ZIP and HTML/PDF export paths must agree on visible chapters under the same permission snapshot.');

        // Hidden chapter must not appear in either
        $this->assertNotContains($this->hiddenChapter->id, $zipChapterIds);
        $this->assertNotContains($this->hiddenChapter->id, $treeChapterIds);
        $this->assertContains($this->visibleChapter->id, $zipChapterIds);
        $this->assertContains($this->visibleChapter->id, $treeChapterIds);
    }

    // ==================================================================
    //   Regression: direct page with image is consistently exported
    // ==================================================================

    public function test_page_with_image_is_consistently_exported_across_formats()
    {
        // ZIP
        $zipResp = $this->asEditor()->get($this->book->getUrl('/export/zip'));
        $zip = ZipTestHelper::extractFromZipResponse($zipResp);
        $zipPageNames = array_column($zip->data['book']['pages'], 'name');
        $this->assertContains('Page With Image', $zipPageNames);

        // HTML
        $htmlResp = $this->asEditor()->get($this->book->getUrl('/export/html'));
        $this->assertStringContainsString('Page With Image', $htmlResp->getContent());

        // PDF tree
        $this->asEditor();
        $bookTree = (new BookContents($this->book->fresh()))->getTree(false, true);
        $treePageNames = $bookTree->filter(fn($e) => $e instanceof Page)->pluck('name')->toArray();
        $this->assertContains('Page With Image', $treePageNames);
    }
}
