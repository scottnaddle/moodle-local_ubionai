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
 * Tests for local_ubionai_set_section_availability on the per-user service.
 *
 * @covers \local_ubionai\external\set_section_availability
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\local_ubionai\external\set_section_availability::class)]
final class set_section_availability_test extends \advanced_testcase {
    /**
     * Reset state before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A valid availability tree is stored and echoed back.
     */
    public function test_sets_availability_tree(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1], MUST_EXIST);

        // A non-empty tree is required: helper::normalise_availability() treats an
        // empty tree as "no restrictions" (null), so a real condition is stored.
        $tree = json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => 1700000000]],
            'showc' => [true],
        ]);
        $result = set_section_availability::execute((int) $course->id, 1, $tree);
        $result = external_api::clean_returnvalue(set_section_availability::execute_returns(), $result);

        $this->assertSame($sectionid, $result['sectionid']);
        $record = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        $decoded = json_decode($record->availability);
        $this->assertSame('&', $decoded->op);
    }

    /**
     * An empty availability string clears the restrictions.
     */
    public function test_empty_availability_clears_restrictions(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $sectionid = (int) $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1], MUST_EXIST);
        $DB->set_field('course_sections', 'availability', '{"op":"&","c":[],"showc":[]}', ['id' => $sectionid]);

        $result = set_section_availability::execute((int) $course->id, 1, '');
        $result = external_api::clean_returnvalue(set_section_availability::execute_returns(), $result);

        $this->assertNull($result['availability']);
        $record = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
        $this->assertSame('', (string) $record->availability);
    }

    /**
     * Invalid JSON is refused before any write.
     */
    public function test_invalid_json_is_rejected(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);

        $this->expectException(\invalid_parameter_exception::class);
        set_section_availability::execute((int) $course->id, 1, '{not json');
    }

    /**
     * A non-existent section number is refused before any write.
     *
     * The functions take a section number (not a section id), so there is no
     * cross-course reference to reject here; the cross-course guard lives in
     * helper::get_section_in_course() as defence in depth.
     */
    public function test_nonexistent_section_number_is_rejected(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $other = $this->getDataGenerator()->create_course(['numsections' => 2]);
        $othersectionid = (int) $DB->get_field('course_sections', 'id', [
            'course' => $other->id,
            'section' => 1,
        ], MUST_EXIST);

        $this->expectException(\invalid_parameter_exception::class);
        try {
            set_section_availability::execute((int) $course->id, 99, '{"op":"&","c":[],"showc":[]}');
        } finally {
            $record = $DB->get_record('course_sections', ['id' => $othersectionid], '*', MUST_EXIST);
            $this->assertSame('', (string) $record->availability);
        }
    }

    /**
     * An editing teacher of the course may set availability.
     */
    public function test_editing_teacher_can_set_availability(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        // A non-empty tree: an empty tree ("c":[]) is normalised to null
        // ("no restrictions"), so a real date condition is stored instead.
        $tree = json_encode([
            'op' => '&',
            'c' => [['type' => 'date', 'd' => '>=', 't' => 1700000000]],
            'showc' => [true],
        ]);
        $result = set_section_availability::execute((int) $course->id, 1, $tree);
        $result = external_api::clean_returnvalue(set_section_availability::execute_returns(), $result);

        $record = $DB->get_record('course_sections', ['id' => $result['sectionid']], '*', MUST_EXIST);
        $this->assertSame('&', json_decode($record->availability)->op);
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
        set_section_availability::execute((int) $course->id, 1, '{"op":"&","c":[],"showc":[]}');
    }

    /**
     * The write leaves the standard core event and the plugin audit event.
     */
    public function test_events_are_triggered(): void {
        $course = $this->getDataGenerator()->create_course(['numsections' => 1]);

        $sink = $this->redirectEvents();
        set_section_availability::execute((int) $course->id, 1, '{"op":"&","c":[],"showc":[]}', 'req-7');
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
        $this->assertSame('local_ubionai_set_section_availability', $audit->other['tool']);
        $this->assertSame('req-7', $audit->other['requestid']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $audit->other['arghash']);
        // The availability JSON value must not appear in the event.
        $this->assertStringNotContainsString('"op"', json_encode($audit->other));
    }
}
