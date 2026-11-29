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

namespace local_ubionai\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_ubionai\event\section_write_audited;
use local_ubionai\local\helper;

/**
 * Set the access restrictions (availability tree) of a course section.
 *
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_section_availability extends external_api {
    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'section' => new external_value(PARAM_INT, 'Section number (not id)'),
            'availability' => new external_value(PARAM_RAW, 'core_availability tree as JSON; "" = no restrictions'),
            'requestid' => new external_value(
                PARAM_ALPHANUMEXT,
                'Optional caller request id for audit correlation (dry-run and apply share it)',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Update the section availability.
     *
     * @param int $courseid course id
     * @param int $section section number
     * @param string $availability availability JSON
     * @param string $requestid optional caller request id for audit correlation
     * @return array
     */
    public static function execute(
        int $courseid,
        int $section,
        string $availability,
        string $requestid = ''
    ): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'section' => $section,
            'availability' => $availability,
            'requestid' => $requestid,
        ]);
        $json = helper::normalise_availability($params['availability'], 'availability');

        $course = $DB->get_record('course', ['id' => $params['courseid']], '*', MUST_EXIST);
        $context = \context_course::instance($course->id);
        self::validate_context($context);
        require_capability('moodle/course:update', $context);
        require_capability('moodle/course:manageactivities', $context);

        $sectioninfo = helper::get_section_in_course($course, $params['section']);
        course_update_section($course, (object) ['id' => $sectioninfo->id], ['availability' => $json]);

        self::audit($sectioninfo, $params['requestid'], [$courseid, $section, $json]);

        return [
            'sectionid' => (int) $sectioninfo->id,
            'availability' => $json,
        ];
    }

    /**
     * Log the write with its agent provenance (tool, argument hash, request id).
     *
     * The standard core\event\course_section_updated is already triggered inside
     * course_update_section(); this event only adds the agent fields. No argument
     * value is logged - only a sha256 over the canonicalised arguments.
     *
     * @param \section_info $sectioninfo section that was written
     * @param string $requestid caller request id (may be '')
     * @param array $args arguments to hash
     */
    protected static function audit(\section_info $sectioninfo, string $requestid, array $args): void {
        $event = section_write_audited::create_from_section(
            $sectioninfo,
            'local_ubionai_set_section_availability',
            helper::audit_arg_hash($args),
            $requestid
        );
        $event->trigger();
    }

    /**
     * Describes the return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'sectionid' => new external_value(PARAM_INT, 'Section id'),
            'availability' => new external_value(
                PARAM_RAW,
                'Stored availability JSON, null when unrestricted',
                VALUE_REQUIRED,
                null,
                NULL_ALLOWED
            ),
        ]);
    }
}
