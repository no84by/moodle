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
 * Parsed multilingual representation of a field value.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class multilang_parse {
    /**
     * Constructor.
     *
     * @param multilang_span[] $spans Ordered spans covering the input byte-for-byte.
     * @param array[] $problems Detected parse problems, each with code, offset and message.
     */
    public function __construct(
        /** @var multilang_span[] Ordered spans. */
        public readonly array $spans,
        /** @var array Detected problems. */
        public readonly array $problems,
    ) {
    }

    /**
     * Return sorted unique language codes present across all blocks.
     *
     * @return string[]
     */
    public function languages(): array {
        $all = [];
        foreach ($this->spans as $span) {
            if ($span->kind === 'block') {
                $all = array_merge($all, $span->langs);
            }
        }
        $all = array_values(array_unique($all));
        sort($all);
        return $all;
    }

    /**
     * Return whether any non-empty text lies outside language blocks.
     *
     * @return bool
     */
    public function has_shared(): bool {
        foreach ($this->spans as $span) {
            if ($span->kind === 'shared' && $span->text !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Return the inner text of the first block matching the given language, or null.
     *
     * @param string $lang Language code.
     * @return string|null
     */
    public function block_text(string $lang): ?string {
        $index = $this->find_block_index($lang);
        return $index === null ? null : $this->spans[$index]->text;
    }

    /**
     * Return the keyed HMAC-SHA256 hash of the block for the given language, or null.
     *
     * @param string $lang Language code.
     * @return string|null
     */
    public function block_hash(string $lang): ?string {
        $text = $this->block_text($lang);
        return $text === null ? null : content_hash::block($text);
    }

    /**
     * Find the span index of the first block carrying the given language.
     *
     * @param string $lang Language code.
     * @return int|null
     */
    public function find_block_index(string $lang): ?int {
        $normalised = str_replace('-', '_', strtolower($lang));
        foreach ($this->spans as $i => $span) {
            if ($span->kind === 'block' && in_array($normalised, $span->langs, true)) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Reconstruct the original text byte-for-byte.
     *
     * @return string
     */
    public function render(): string {
        return implode('', array_map(static fn(multilang_span $span): string => $span->render(), $this->spans));
    }
}
