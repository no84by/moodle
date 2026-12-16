<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace core_course\local\content;

/**
 * Tests for the core span-based filter_multilang dialect.
 *
 * @package    core_course
 * @category   test
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(span_multilang_dialect::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(multilang_parse::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(multilang_span::class)]
final class span_multilang_dialect_test extends \advanced_testcase {
    /**
     * Return a dialect instance.
     *
     * @return span_multilang_dialect
     */
    private function dialect(): span_multilang_dialect {
        return new span_multilang_dialect();
    }

    /**
     * Shared text and span language blocks are parsed in order.
     */
    public function test_parse_shared_and_blocks(): void {
        $d = $this->dialect();
        $in = 'A<span lang="da" class="multilang">B</span><span class="multilang" lang="en-US">C</span>D';
        $p = $d->parse($in);

        $this->assertSame([], $p->problems);
        $this->assertSame(['shared', 'block', 'block', 'shared'], array_map(static fn($s) => $s->kind, $p->spans));
        $this->assertSame(['da', 'en_us'], $p->languages());
        $this->assertTrue($p->has_shared());
        $this->assertSame('B', $p->block_text('da'));
        $this->assertSame('C', $p->block_text('en-US'));
        $this->assertSame($in, $p->render());
    }

    /**
     * Inner non-multilang HTML spans inside a multilang block do not prematurely close the block.
     */
    public function test_inner_non_multilang_spans_are_preserved(): void {
        $d = $this->dialect();
        $in = '<span lang="en" class="multilang">Hello <span class="badge">1</span>!</span>';
        $p = $d->parse($in);

        $this->assertSame([], $p->problems);
        $this->assertCount(1, $p->spans);
        $this->assertSame('Hello <span class="badge">1</span>!', $p->block_text('en'));
        $out = $d->replace_block($p, 'en', 'Hi <span class="badge">2</span>!');
        $this->assertSame('<span lang="en" class="multilang">Hi <span class="badge">2</span>!</span>', $out);
    }

    /**
     * Legacy lang tags are supported and round-trip byte-identically.
     */
    public function test_legacy_lang_tags_and_byte_identical_render(): void {
        $d = $this->dialect();
        $fixtures = [
            "A  <lang lang=\"da\">B \r\n</lang>\r\n<span lang=\"en\" class=\"multilang\">C </span>  ",
            '<span lang="da" class="multilang">x',
            'plain text',
            '',
        ];
        foreach ($fixtures as $fixture) {
            $this->assertSame($fixture, $d->parse($fixture)->render());
        }
    }

    /**
     * Replacing an existing language block preserves all sibling bytes and appends new languages cleanly.
     */
    public function test_replace_and_append_language_block(): void {
        $d = $this->dialect();
        $in = "A\r\n<span lang=\"da\" class=\"multilang\">old </span><span lang=\"en\" class=\"multilang\">C</span> D";
        $out = $d->replace_block($d->parse($in), 'da', 'new');
        $this->assertSame(
            "A\r\n<span lang=\"da\" class=\"multilang\">new</span><span lang=\"en\" class=\"multilang\">C</span> D",
            $out,
        );

        $appended = $d->replace_block($d->parse('A<span lang="da" class="multilang">B</span>T'), 'de', 'N');
        $this->assertSame(
            'A<span lang="da" class="multilang">B</span><span lang="de" class="multilang">N</span>T',
            $appended,
        );
    }

    /**
     * Blockless text requires createfallback to wrap existing content.
     */
    public function test_blockless_text_requires_createfallback(): void {
        $d = $this->dialect();
        $p = $d->parse('old');

        try {
            $d->replace_block($p, 'de', 'new');
            $this->fail('Expected content_exception for missing multilang blocks.');
        } catch (content_exception $e) {
            $this->assertSame('multilang_nomlangblocks', $e->contentcode);
        }

        $wrapped = $d->replace_block($p, 'de', 'new', true);
        $this->assertSame(
            '<span lang="other" class="multilang">old</span><span lang="de" class="multilang">new</span>',
            $wrapped,
        );
    }

    /**
     * Nested and unbalanced multilang tags are detected with byte offsets and block replacement refuses them.
     */
    public function test_nested_and_unbalanced_problems_are_detected(): void {
        $d = $this->dialect();

        $nested = $d->parse('<span lang="en" class="multilang"><span lang="de" class="multilang">x</span></span>');
        $this->assertSame('nested', $nested->problems[0]['code']);

        $unclosed = $d->parse('ab<span lang="en" class="multilang">x');
        $this->assertSame('unbalanced', $unclosed->problems[0]['code']);
        $this->assertSame(2, $unclosed->problems[0]['offset']);

        $this->expectException(content_exception::class);
        $d->replace_block(
            $d->parse('<span lang="en" class="multilang">x</span>'),
            'en',
            '<span lang="de" class="multilang">y</span>',
        );
    }

    /**
     * Block hashes use the keyed content_hash helper.
     */
    public function test_block_hash_matches_content_hash(): void {
        $this->resetAfterTest();
        $p = $this->dialect()->parse('<span lang="da" class="multilang">hello</span>');

        $this->assertSame(content_hash::block('hello'), $p->block_hash('da'));
        $this->assertNull($p->block_hash('fr'));
    }

    /**
     * Replacement text with a stray closing tag (or an unclosed tag) is refused instead of ending the block early.
     */
    public function test_replace_block_refuses_unbalanced_replacement(): void {
        $d = $this->dialect();
        $p = $d->parse('<span lang="en" class="multilang">Hi</span><span lang="de" class="multilang">Hallo</span>');

        foreach (['foo</span>bar', '<span class="x">open', 'a</lang>b'] as $text) {
            try {
                $d->replace_block($p, 'en', $text);
                $this->fail("Expected multilang_unbalanced for {$text}");
            } catch (content_exception $e) {
                $this->assertSame('multilang_unbalanced', $e->contentcode);
            }
        }

        $ok = $d->replace_block($p, 'en', 'Hi <span class="badge">2</span><br/>');
        $this->assertSame(['de', 'en'], $d->parse($ok)->languages());
    }
}
