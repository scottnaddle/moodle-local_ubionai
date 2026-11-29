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
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for local_ubionai_update_section on the per-user service.
 *
 * @covers \local_ubionai\external\update_section
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\local_ubionai\external\update_section::class)]
final class update_section_test extends \advanced_testcase {
    /**
     * Reset state before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * The section name and summary are updated and the section id is returned.
     */
    public function test_updates_name_and_summary(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $sectionid = (int) $DB->get_field('course_sections', 'id', [
            'course' => $course->id,
            'section' => 1,
        ], MUST_EXIST);

        $result = update_section::execute((int) $course->id, 1, 'Week 1', '<p>Intro</p>');
        $result = external_api::clean_returnvalue(update_section::execute_returns(), $result);

        $this->assertSame($sectionid, $result['sectionid']);
        $this->assertTrue($result['updated']);

        $record = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        $this->assertSame('Week 1', $record->name);
        $this->assertSame('<p>Intro</p>', $record->summary);
    }

    /**
     * Omitted fields stay unchanged; an empty name restores the default name.
     */
    public function test_partial_update_and_default_name(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $DB->set_field('course_sections', 'name', 'Old name', ['course' => $course->id, 'section' => 1]);
        $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1], MUST_EXIST);

        // Summary only: the name stays.
        update_section::execute((int) $course->id, 1, null, '<p>S</p>');
        $record = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        $this->assertSame('Old name', $record->name);
        $this->assertSame('<p>S</p>', $record->summary);

        // Empty name restores the default name.
        update_section::execute((int) $course->id, 1, '', null);
        $record = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        $this->assertNull($record->name);
    }

    /**
     * Nothing to change reports updated=false.
     */
    public function test_no_change_reports_updated_false(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);

        $result = update_section::execute((int) $course->id, 1, null, null);
        $result = external_api::clean_returnvalue(update_section::execute_returns(), $result);

        $this->assertFalse($result['updated']);
    }

    /**
     * A section of another course is refused (cross-course check).
     */
    public function test_section_of_another_course_is_rejected(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $other = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $othersectionid = (int) $DB->get_field('course_sections', 'id', [
            'course' => $other->id,
            'section' => 1,
        ], MUST_EXIST);

        $this->expectException(\invalid_parameter_exception::class);
        try {
            update_section::execute((int) $course->id, 99, 'Hijack');
        } finally {
            $record = $DB->get_record('course_sections', ['id' => $othersectionid], '*', MUST_EXIST);
            $this->assertNotSame('Hijack', $record->name);
        }
    }

    /**
     * An editing teacher of the course may update its sections.
     */
    public function test_editing_teacher_can_update(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $result = update_section::execute((int) $course->id, 1, 'By teacher');
        $result = external_api::clean_returnvalue(update_section::execute_returns(), $result);

        $this->assertTrue($result['updated']);
        $record = $DB->get_record('course_sections', ['id' => $result['sectionid']], '*', MUST_EXIST);
        $this->assertSame('By teacher', $record->name);
    }

    /**
     * A user without moodle/course:update gets the standard capability exception.
     */
    public function test_user_without_capability_is_refused(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $student->id, (int) $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        update_section::execute((int) $course->id, 1, 'Nope');
    }

    /**
     * The write leaves the standard core event and the plugin audit event.
     */
    public function test_events_are_triggered(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);

        $sink = $this->redirectEvents();
        update_section::execute((int) $course->id, 1, 'Audited', null, 'req-1');
        $events = $sink->get_events();
        $sink->close();

        $core = array_filter($events, fn(\core\event\base $e): bool => $e instanceof \core\event\course_section_updated);
        $this->assertNotEmpty($core);

        $audits = array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\section_write_audited
        );
        $this->assertCount(1, $audits);
        $audit = reset($audits);
        $this->assertSame('local_ubionai_update_section', $audit->other['tool']);
        $this->assertSame('req-1', $audit->other['requestid']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $audit->other['arghash']);
        // No argument value may leak into the event.
        $this->assertStringNotContainsString('Audited', json_encode($audit->other));
    }

    /**
     * The same arguments always produce the same audit hash (dry-run == apply).
     */
    public function test_audit_hash_is_stable(): void {
        $first = helper_stub::audit_hash_for_test([5, 1, 'Week 1', null]);
        $second = helper_stub::audit_hash_for_test([5, 1, 'Week 1', null]);
        $this->assertSame($first, $second);
        $this->assertNotSame($first, helper_stub::audit_hash_for_test([5, 1, 'Week 2', null]));
    }
}

/**
 * Test-only accessor for the helper's audit hash.
 *
 * Keeps the hash function internal to the plugin while letting the test pin its stability.
 *
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class helper_stub {
    /**
     * Compute the audit argument hash through the plugin helper.
     *
     * @param array $args arguments
     * @return string sha256 hex
     */
    public static function audit_hash_for_test(array $args): string {
        return \local_ubionai\local\helper::audit_arg_hash($args);
    }
}
