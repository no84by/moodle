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

use core\exception\moodle_exception;
use core\exception\response_aware_exception;
use core\router\response\access_denied_response;
use core\router\response\conflict_response;
use core\router\response\invalid_parameter_response;
use core\router\response\not_found_response;

/**
 * Domain exception raised by the Course Content API.
 *
 * Maps content error codes to HTTP response classes for REST v2 Problem Details.
 *
 * @package    core_course
 * @copyright  2026 no84by
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class content_exception extends moodle_exception implements response_aware_exception {
    /** @var string Short content error code. */
    public readonly string $contentcode;

    /** @var string|null Current field or block hash attached on conflict. */
    public readonly ?string $currenthash;

    /**
     * Constructor.
     *
     * @param string $code Short error code (for example conflict, invalidfield, itemnotfound).
     * @param array $a Placeholders for the language string.
     * @param string|null $currenthash Current hash to surface on conflict.
     */
    public function __construct(string $code, array $a = [], ?string $currenthash = null) {
        parent::__construct('contentapi_' . $code, 'core_course', '', (object) $a);
        $this->errorcode = $code;
        $this->contentcode = $code;
        $this->currenthash = $currenthash;
    }

    #[\Override]
    public function get_response_classname(): string {
        return match ($this->contentcode) {
            'conflict', 'locktimeout' => conflict_response::class,
            'nocapability', 'notwritablecourse' => access_denied_response::class,
            'itemnotfound', 'revisionnotfound', 'batchnotfound' => not_found_response::class,
            default => invalid_parameter_response::class,
        };
    }
}
