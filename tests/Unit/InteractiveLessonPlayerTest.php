<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\InteractiveLessonController as P;
use PHPUnit\Framework\TestCase;

class InteractiveLessonPlayerTest extends TestCase
{
    public function test_the_writers_text_is_split_into_its_parts(): void
    {
        $l = P::parse("Intro line.\nKey points:\n- one\n- two\nExample:\nA case.\nSummary:\nDone.");

        $this->assertSame('Intro line.', $l['intro']);
        $this->assertSame(['one', 'two'], $l['points']);
        $this->assertSame('A case.', $l['example']);
        $this->assertSame('Done.', $l['summary']);
    }

    public function test_text_without_labels_is_all_introduction(): void
    {
        $this->assertSame('Just text', P::parse('Just text')['intro']);
    }

    public function test_the_page_has_slides_checklist_resources_and_escapes_everything(): void
    {
        $html = P::page('C <b>', 'M', '<script>alert(1)</script>', P::parse("Hi\nKey points:\n- <img src=x onerror=1>\nSummary:\nS"), ['Secure <i>Coding</i>'], 9);

        $this->assertStringContainsString('Interactive lesson', $html);
        $this->assertStringContainsString('Checklist', $html);
        $this->assertStringContainsString('Secure &lt;i&gt;Coding&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('Slide ', $html);
    }
}
