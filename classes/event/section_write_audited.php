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
 * Event fired when the UBION AI per-user web service writes to a course section.
 *
 * course_update_section() already logs the standard core\event\course_section_updated; this
 * event adds the agent provenance (tool name, argument hash, request id) without recording any
 * argument value, so section content never lands in the logs.
 *
 * Design note (applies-engine, not implemented in this phase): a later apply step should only
 * run when its dry-run result hash matches and must be idempotent for the same idnumber. The
 * per-site daily write budget (200/day) is counted hub-side; rollback prefers snapshots over
 * hide. Neither path is wired here.
 *
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class section_write_audited extends \core\event\base {
    /**
     * Initialise the event data.
     */
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'course_sections';
    }

    /**
     * Create the event from the updated section.
     *
     * @param \section_info $sectioninfo section that was written
     * @param string $tool external function name, e.g. local_ubionai_update_section
     * @param string $arghash sha256 hex of the canonicalised argument JSON (no values in clear)
     * @param string $requestid caller request id, or '' when the request did not carry one
     * @return self
     */
    public static function create_from_section(
        \section_info $sectioninfo,
        string $tool,
        string $arghash,
        string $requestid = ''
    ): self {
        return static::create([
            'context' => \context_course::instance((int) $sectioninfo->course),
            'objectid' => (int) $sectioninfo->id,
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
        return get_string('event_section_write_audited', 'local_ubionai');
    }

    /**
     * Get the event description.
     *
     * @return string|null
     */
    public function get_description(): ?string {
        return get_string('event_section_write_audited_desc', 'local_ubionai', (object) [
            'tool' => $this->other['tool'],
            'sectionid' => $this->objectid,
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
