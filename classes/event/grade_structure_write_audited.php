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

namespace local_ubionai\event;

/**
 * Event fired when the UBION AI per-user web service writes a grading structure.
 *
 * Covers set_rubric (grading form / workshop assessment form) and set_grade_categories
 * (gradebook categories). The standard core events (grading_definition_created and the
 * grade history) already record the change itself; this event adds the agent provenance
 * (tool name, argument hash, request id) without recording any argument value, so rubric
 * or category content never lands in the logs.
 *
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class grade_structure_write_audited extends \core\event\base {
    /**
     * Initialise the event data.
     */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        // The rubric and the grade categories both write inside one course, so the
        // objectid is always the course id.
        $this->data['objecttable'] = 'course';
    }

    /**
     * Create the event from the written structure.
     *
     * @param \context $context course (or module) context of the written structure
     * @param int $objectid course id the written structure belongs to
     * @param string $tool external function name, e.g. local_ubionai_set_rubric
     * @param string $arghash sha256 hex of the canonicalised argument JSON (no values in clear)
     * @param string $requestid caller request id, or '' when the request did not carry one
     * @return self
     */
    public static function create_from_grade_structure(
        \context $context,
        int $objectid,
        string $tool,
        string $arghash,
        string $requestid = ''
    ): self {
        return static::create([
            'context' => $context,
            'objectid' => $objectid,
            'other' => [
                'tool' => $tool,
                'arghash' => $arghash,
                'requestid' => $requestid,
            ],
        ]);
    }

    /**
     * Get the event name.
     *
     * @return string
     */
    public static function get_name(): string {
        return get_string('event_grade_structure_write_audited', 'local_ubionai');
    }

    /**
     * Get the event description.
     *
     * @return string|null
     */
    public function get_description(): ?string {
        return get_string('event_grade_structure_write_audited_desc', 'local_ubionai', (object) [
            'tool' => $this->other['tool'],
            'objectid' => $this->objectid,
        ]);
    }

    /**
     * Validate the extra data.
     *
     * @throws \coding_exception
     */
    protected function validate_data(): void {
        parent::validate_data();
        foreach (['tool', 'arghash', 'requestid'] as $key) {
            if (!isset($this->other[$key])) {
                throw new \coding_exception("The 'other' data must contain the '{$key}' key.");
            }
        }
        if (!preg_match('/^[0-9a-f]{64}$/', (string) $this->other['arghash'])) {
            throw new \coding_exception('The arghash must be a sha256 hex string.');
        }
    }
}
