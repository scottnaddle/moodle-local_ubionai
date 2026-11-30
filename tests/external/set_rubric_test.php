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
use local_ubionai\local\helper;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for local_ubionai_set_rubric on the per-user service.
 *
 * @covers \local_ubionai\external\set_rubric
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\local_ubionai\external\set_rubric::class)]
final class set_rubric_test extends \advanced_testcase {
    /**
     * Reset state before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * A rubric is stored on an assignment and echoed with its max score.
     */
    public function test_saves_rubric_on_assign(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $criteria = json_encode([
            ['description' => 'Alignment', 'levels' => [
                ['definition' => 'weak', 'score' => 5],
                ['definition' => 'strong', 'score' => 25],
            ]],
            ['description' => 'Ethics', 'levels' => [
                ['definition' => 'none', 'score' => 0],
                ['definition' => 'clear', 'score' => 25],
            ]],
        ]);

        $result = set_rubric::execute((int) $course->id, (int) $assign->cmid, 'Rubric', $criteria);
        $result = external_api::clean_returnvalue(set_rubric::execute_returns(), $result);

        $this->assertTrue($result['changed']);
        $this->assertGreaterThan(0, $result['definitionid']);
        $this->assertSame('rubric', $result['method']);
        $this->assertSame(2, $result['criteria']);
        $this->assertEqualsWithDelta(50.0, $result['maxscore'], 0.00001);

        $record = $DB->get_record('grading_definitions', ['id' => $result['definitionid']], '*', MUST_EXIST);
        $this->assertSame('Rubric', $record->name);
    }

    /**
     * A rubric replaces the assessment form of a workshop with the rubric strategy.
     */
    public function test_saves_workshop_rubric(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id, 'strategy' => 'rubric']);
        $criteria = json_encode([
            ['description' => 'Quality', 'levels' => [
                ['definition' => 'poor', 'score' => 0],
                ['definition' => 'good', 'score' => 100],
            ]],
        ]);

        $result = set_rubric::execute((int) $course->id, (int) $workshop->cmid, 'W', $criteria);
        $result = external_api::clean_returnvalue(set_rubric::execute_returns(), $result);

        $this->assertSame('workshopform_rubric', $result['method']);
        $this->assertEqualsWithDelta(100.0, $result['maxscore'], 0.00001);

        $dimensions = $DB->count_records('workshopform_rubric', ['workshopid' => $workshop->id]);
        $this->assertSame(1, $dimensions);
    }

    /**
     * A second identical call changes nothing and leaves no new audit event.
     */
    public function test_identical_rubric_reports_changed_false_without_audit(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $criteria = json_encode([
            ['description' => 'Alignment', 'levels' => [
                ['definition' => 'weak', 'score' => 5],
                ['definition' => 'strong', 'score' => 25],
            ]],
        ]);

        $first = set_rubric::execute((int) $course->id, (int) $assign->cmid, 'R', $criteria, '', 'submissions', 'req-1');
        external_api::clean_returnvalue(set_rubric::execute_returns(), $first);
        $this->assertTrue($first['changed']);

        $sink = $this->redirectEvents();
        $second = set_rubric::execute((int) $course->id, (int) $assign->cmid, 'R', $criteria, '', 'submissions', 'req-2');
        $second = external_api::clean_returnvalue(set_rubric::execute_returns(), $second);
        $events = $sink->get_events();
        $sink->close();

        $this->assertFalse($second['changed']);
        $this->assertSame($first['definitionid'], $second['definitionid']);
        $audits = array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\grade_structure_write_audited
        );
        $this->assertCount(0, $audits);
    }

    /**
     * A cmid from another course is refused before any write.
     */
    public function test_cross_course_cmid_is_rejected(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $other->id]);
        $criteria = json_encode([
            ['description' => 'X', 'levels' => [
                ['definition' => 'a', 'score' => 1],
                ['definition' => 'b', 'score' => 2],
            ]],
        ]);

        $this->expectException(\invalid_parameter_exception::class);
        try {
            set_rubric::execute((int) $course->id, (int) $assign->cmid, 'Hijack', $criteria);
        } finally {
            // The foreign activity stays untouched.
            $contextid = \context_module::instance($assign->cmid)->id;
            $this->assertSame(0, (int) $DB->count_records('grading_areas', ['contextid' => $contextid]));
        }
    }

    /**
     * An editing teacher of the course may set the rubric.
     */
    public function test_editing_teacher_can_set_rubric(): void {
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $criteria = json_encode([
            ['description' => 'T', 'levels' => [
                ['definition' => 'a', 'score' => 1],
                ['definition' => 'b', 'score' => 2],
            ]],
        ]);
        $result = set_rubric::execute((int) $course->id, (int) $assign->cmid, 'By teacher', $criteria);
        $result = external_api::clean_returnvalue(set_rubric::execute_returns(), $result);

        $this->assertTrue($result['changed']);
    }

    /**
     * A user without the grading capability gets the standard capability exception.
     */
    public function test_student_is_refused(): void {
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $student->id, (int) $course->id, 'student');
        $this->setUser($student);

        $criteria = json_encode([
            ['description' => 'X', 'levels' => [
                ['definition' => 'a', 'score' => 1],
                ['definition' => 'b', 'score' => 2],
            ]],
        ]);
        $this->expectException(\required_capability_exception::class);
        set_rubric::execute((int) $course->id, (int) $assign->cmid, 'Nope', $criteria);
    }

    /**
     * A changed rubric leaves exactly one plugin audit event with the $params hash.
     */
    public function test_audit_event_on_change(): void {
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $criteria = json_encode([
            ['description' => 'A', 'levels' => [
                ['definition' => 'a', 'score' => 1],
                ['definition' => 'b', 'score' => 2],
            ]],
        ]);

        $sink = $this->redirectEvents();
        set_rubric::execute((int) $course->id, (int) $assign->cmid, 'R', $criteria, 'desc', 'submissions', 'req-9');
        $events = $sink->get_events();
        $sink->close();

        $audits = array_values(array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\grade_structure_write_audited
        ));
        $this->assertCount(1, $audits);
        $audit = $audits[0];
        $this->assertSame('local_ubionai_set_rubric', $audit->other['tool']);
        $this->assertSame('req-9', $audit->other['requestid']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $audit->other['arghash']);
        $this->assertSame(
            helper::audit_arg_hash([(int) $course->id, (int) $assign->cmid, 'R', $criteria, 'desc', 'submissions']),
            $audit->other['arghash']
        );
        // No argument value may leak into the event.
        $this->assertStringNotContainsString('Alignment', json_encode($audit->other));
    }

    /**
     * The same arguments always produce the same audit hash (dry-run == apply).
     */
    public function test_audit_hash_is_stable(): void {
        $first = helper::audit_arg_hash([5, 12, 'R', '[]', '', 'submissions']);
        $second = helper::audit_arg_hash([5, 12, 'R', '[]', '', 'submissions']);
        $this->assertSame($first, $second);
        $this->assertNotSame($first, helper::audit_arg_hash([5, 12, 'R2', '[]', '', 'submissions']));
    }
}
