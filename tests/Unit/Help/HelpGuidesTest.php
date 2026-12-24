<?php

namespace Tests\Unit\Help;

use App\Services\Help\HelpGuideManifest;
use App\Services\Help\HelpGuides;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The pure pieces: path-segment matching, the PDF test of an upload, the order of the kinds, and the key of a slug. No database.
 *
 * EXPECTED, written before the assertions:
 *   a path is under a prefix only by whole segments; a query string, a fragment and a trailing slash do not matter; nothing matches an empty path or an empty prefix
 *   an upload is a PDF only when its name ends in .pdf AND its reported type is PDF AND its first kilobyte holds `%PDF-`
 *   start_here sorts before task before reference; an unknown kind sorts last
 *   the key of a slug is crc32 as an unsigned number, so the same slug is the same key on every run and every host
 */
class HelpGuidesTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function paths(): array
    {
        return [
            'the same path' => ['/module/task-management', '/module/task-management', true],
            'a screen under the module' => ['/module/task-management/my-tasks', '/module/task-management', true],
            'two levels down' => ['/module/task-management/my-tasks/archive/2026', '/module/task-management/my-tasks', true],
            'a longer name is not a prefix' => ['/module/task-management', '/module/task', false],
            'a name that starts the same' => ['/module/task-managementx', '/module/task-management', false],
            'the other way round' => ['/module/task-management', '/module/task-management/my-tasks', false],
            'a query string on the path' => ['/module/task-management/my-tasks?tab=all', '/module/task-management', true],
            'a fragment on the path' => ['/module/task-management#top', '/module/task-management', true],
            'a query string on the prefix' => ['/platform-services/workflow', '/platform-services/workflow?module=hrms', true],
            'a trailing slash on the path' => ['/module/task-management/', '/module/task-management', true],
            'a trailing slash on the prefix' => ['/module/task-management/my-tasks', '/module/task-management/', true],
            'the root is the prefix of everything' => ['/anything', '/', true],
            'an empty path' => ['', '/module', false],
            'an empty prefix' => ['/module', '', false],
            'a different branch' => ['/module/talent-management/recruitment', '/module/task-management', false],
        ];
    }

    #[DataProvider('paths')]
    public function test_a_path_is_under_a_prefix_by_whole_segments(string $path, string $prefix, bool $expected): void
    {
        $this->assertSame($expected, HelpGuides::pathHasPrefix($path, $prefix));
    }

    public function test_clean_path_drops_what_does_not_name_a_place(): void
    {
        $this->assertSame('/a/b', HelpGuides::cleanPath(' /a/b/?x=1#y '));
        $this->assertSame('/', HelpGuides::cleanPath('/'));
        $this->assertSame('', HelpGuides::cleanPath('?only=a-query'));
    }

    public function test_an_upload_is_a_pdf_only_by_name_type_and_bytes_together(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n";
        $make = fn (string $name, string $content, string $mime) => UploadedFile::fake()->createWithContent($name, $content)->mimeType($mime);

        $this->assertTrue(HelpGuides::isPdf($make('guide.pdf', $pdf, 'application/pdf')));
        $this->assertTrue(HelpGuides::isPdf($make('GUIDE.PDF', $pdf, 'application/pdf')), 'the extension in capitals');
        $this->assertTrue(HelpGuides::isPdf($make('guide.pdf', str_repeat("\n", 900) . $pdf, 'application/pdf')), 'the header may sit within the first kilobyte');

        $this->assertFalse(HelpGuides::isPdf($make('guide.pdf', 'just text', 'application/pdf')), 'the bytes');
        $this->assertFalse(HelpGuides::isPdf($make('guide.pdf', str_repeat('x', 2000) . $pdf, 'application/pdf')), 'a header after the first kilobyte is not one');
        $this->assertFalse(HelpGuides::isPdf($make('guide.docx', $pdf, 'application/pdf')), 'the name');
        $this->assertFalse(HelpGuides::isPdf($make('guide.pdf', $pdf, 'image/png')), 'the reported type');
        $this->assertFalse(HelpGuides::isPdf($make('guide', $pdf, 'application/pdf')), 'no extension at all');
    }

    public function test_kinds_sort_in_the_order_of_the_config_and_an_unknown_one_last(): void
    {
        $this->assertSame([0, 1, 2, 999], array_map([HelpGuides::class, 'contentTypeRank'], ['start_here', 'task', 'reference', 'banana']));
        $this->assertSame(['Start here', 'How to', 'Reference', 'banana'], array_map([HelpGuides::class, 'contentTypeLabel'], ['start_here', 'task', 'reference', 'banana']));
    }

    public function test_the_config_says_what_the_contract_says(): void
    {
        $this->assertSame(6, (int) config('help_guides.master_sub_institute_id'), 'the owner\'s own company, unless the environment says otherwise');
        $this->assertSame('help_guide', config('help_guides.document_type'));
        $this->assertSame([['link' => '/platform-services', 'label' => 'Platform Services', 'sort' => 900], ['link' => '/documents', 'label' => 'Document Library', 'sort' => 910]], config('help_guides.extra_modules'));
        $this->assertSame(['start_here' => 'Start here', 'task' => 'How to', 'reference' => 'Reference'], config('help_guides.content_types'));
        $this->assertSame((int) config('documents.max_upload_kb'), HelpGuides::maxUploadKb(), 'the library\'s own limit unless Help sets its own');
        $this->assertArrayNotHasKey('help_guide', config('documents.types.organization') + config('documents.types.personnel'), 'contract 5.6: not a suggested type of the generic upload');
    }

    public function test_the_key_of_a_slug_is_a_stable_unsigned_number(): void
    {
        $this->assertSame(HelpGuideManifest::sourceId('create-a-task'), HelpGuideManifest::sourceId('create-a-task'));
        $this->assertSame((int) sprintf('%u', crc32('create-a-task')), HelpGuideManifest::sourceId('create-a-task'));
        $this->assertNotSame(HelpGuideManifest::sourceId('create-a-task'), HelpGuideManifest::sourceId('create-a-ticket'));

        foreach (['a', 'create-a-task', 'org-start-here', 'zzzzzz'] as $slug) {
            $this->assertGreaterThanOrEqual(0, HelpGuideManifest::sourceId($slug));
            $this->assertLessThanOrEqual(4294967295, HelpGuideManifest::sourceId($slug));
        }
    }
}
