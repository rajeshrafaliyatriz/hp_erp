<?php

namespace Tests\Unit\Social;

use App\Domain\Social\LinkedInPublisher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The words of a LinkedIn post. LinkedIn reads | { } @ [ ] ( ) < > # \ * _ ~ as structure (mentions, hashtags, formats) unless each has a backslash in front of it;
 * left bare, they cut a post short or garble it. (little text format, learn.microsoft.com/en-us/linkedin/marketing/community-management/shares/little-text-format)
 */
class LinkedInTextTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'nothing to escape' => ['Admissions are open.', 'Admissions are open.'],
            'round brackets' => ['Call us (today) now', 'Call us \\(today\\) now'],
            'square brackets' => ['See [details] here', 'See \\[details\\] here'],
            'curly brackets' => ['Use {name}', 'Use \\{name\\}'],
            'angle brackets' => ['a <b> c', 'a \\<b\\> c'],
            'at sign' => ['Mail a@b.com or @school', 'Mail a\\@b.com or \\@school'],
            // A # that starts a word and is followed by a letter or a digit is a real hashtag and stays bare; any other # is just a character and is escaped.
            'hash' => ['Join #admissions, C# too, page#top', 'Join #admissions, C\\# too, page\\#top'],
            'a hashtag at the start of the text and of a line' => ["#open\n#day2027 #नमस्ते", "#open\n#day2027 #नमस्ते"],
            'a hash that is not followed by a letter or a digit' => ['# alone, #(x), #_y', '\\# alone, \\#\\(x\\), \\#\\_y'],
            'backslash' => ['C:\\temp\\file', 'C:\\\\temp\\\\file'],
            'pipe' => ['a | b', 'a \\| b'],
            'format characters' => ['*bold* _it_ ~gone~', '\\*bold\\* \\_it\\_ \\~gone\\~'],
            'emoji and accents stay as they are' => ["Café ☕ 🎓 नमस्ते\nSecond line", "Café ☕ 🎓 नमस्ते\nSecond line"],
            'an emoji next to a bracket' => ['Open 🎓(2027)', 'Open 🎓\\(2027\\)'],
            'an address with several' => ['https://example.com/a_b~c?x=(1)#top', 'https://example.com/a\\_b\\~c?x=\\(1\\)\\#top'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('cases')]
    public function test_every_reserved_character_gets_a_backslash_and_nothing_else_changes(string $words, string $escaped): void
    {
        $this->assertSame($escaped, LinkedInPublisher::escape($words));
    }

    #[DataProvider('cases')]
    public function test_what_was_escaped_reads_back_as_the_same_words(string $words): void
    {
        $this->assertSame($words, LinkedInPublisher::plain(LinkedInPublisher::escape($words)));
    }

    public function test_all_fifteen_reserved_characters_are_covered(): void
    {
        foreach (str_split('|{}@[]()<>#\\*_~') as $character) {
            $this->assertSame('\\' . $character, LinkedInPublisher::escape($character), 'unescaped: ' . $character);
        }
        $this->assertSame(15, strlen('|{}@[]()<>#\\*_~'));
    }

    public function test_a_hashtag_as_linkedin_returns_it_reads_back_as_the_typed_words(): void
    {
        $this->assertSame('Follow best practices #coding', LinkedInPublisher::plain('Follow best practices {hashtag|\\#|coding}'));
        $this->assertSame('#back_to_school', LinkedInPublisher::plain('{hashtag|\\#|back\\_to\\_school}'));
    }

    public function test_the_address_of_a_post_is_built_only_from_a_post_id(): void
    {
        $linkedin = new LinkedInPublisher();
        $this->assertSame('https://www.linkedin.com/feed/update/urn:li:share:123/', $linkedin->permalink('urn:li:share:123'));
        $this->assertSame('https://www.linkedin.com/feed/update/urn:li:ugcPost:456/', $linkedin->permalink('urn:li:ugcPost:456'));
        $this->assertNull($linkedin->permalink('urn:li:person:123'));
        $this->assertNull($linkedin->permalink('https://evil.example/'));
    }
}
