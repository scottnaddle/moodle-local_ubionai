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
 * Tests for local_ubionai_set_grade_categories on the per-user service.
 *
 * @covers \local_ubionai\external\set_grade_categories
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\local_ubionai\external\set_grade_categories::class)]
final class set_grade_categories_test extends \advanced_testcase {
    /**
     * Reset state before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Weighted categories are created and the activity grade items are moved into them.
     */
    public function test_creates_weighted_categories(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $categories = json_encode([
            ['name' => 'Quizzes', 'weight' => 60, 'cmids' => [(int) $quiz->cmid]],
            ['name' => 'Essays', 'weight' => 40, 'cmids' => [(int) $assign->cmid]],
        ]);

        $result = set_grade_categories::execute((int) $course->id, $categories);
        $result = external_api::clean_returnvalue(set_grade_categories::execute_returns(), $result);

        $this->assertTrue($result['changed']);
        $this->assertSame('weighted_mean', $result['aggregation']);
        $this->assertCount(2, $result['categories']);
        $this->assertTrue($result['categories'][0]['created']);
        $this->assertSame('Quizzes', $result['categories'][0]['name']);
        $this->assertEqualsWithDelta(60.0, $result['categories'][0]['weight'], 0.00001);
        $this->assertCount(1, $result['categories'][0]['itemids']);

        $item = $DB->get_record('grade_items', ['id' => $result['categories'][0]['itemids'][0]], '*', MUST_EXIST);
        $this->assertSame($result['categories'][0]['categoryid'], (int) $item->categoryid);
    }

    /**
     * A second identical call changes nothing and leaves no new audit event.
     */
    public function test_identical_categories_report_changed_false_without_audit(): void {
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $categories = json_encode([
            ['name' => 'Quizzes', 'weight' => 60, 'cmids' => [(int) $quiz->cmid]],
        ]);

        $first = set_grade_categories::execute((int) $course->id, $categories, 'weighted_mean', 'req-1');
        external_api::clean_returnvalue(set_grade_categories::execute_returns(), $first);
        $this->assertTrue($first['changed']);

        $sink = $this->redirectEvents();
        $second = set_grade_categories::execute((int) $course->id, $categories, 'weighted_mean', 'req-2');
        $second = external_api::clean_returnvalue(set_grade_categories::execute_returns(), $second);
        $events = $sink->get_events();
        $sink->close();

        $this->assertFalse($second['changed']);
        $audits = array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\grade_structure_write_audited
        );
        $this->assertCount(0, $audits);
    }

    /**
     * An activity of another course is refused before any write.
     */
    public function test_cross_course_cmid_is_rejected(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $otherquiz = $this->getDataGenerator()->create_module('quiz', ['course' => $other->id]);
        $categories = json_encode([
            ['name' => 'Hijack', 'weight' => 100, 'cmids' => [(int) $otherquiz->cmid]],
        ]);

        $this->expectException(\invalid_parameter_exception::class);
        try {
            set_grade_categories::execute((int) $course->id, $categories);
        } finally {
            // The foreign grade item stays in its course category.
            $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'quiz',
                'iteminstance' => $otherquiz->id, 'courseid' => $other->id]);
            $coursecategory = \grade_category::fetch_course_category($other->id);
            $this->assertSame((int) $coursecategory->id, (int) $item->categoryid);
        }
    }

    /**
     * An editing teacher of the course may build the categories.
     */
    public function test_editing_teacher_can_set_categories(): void {
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $categories = json_encode([
            ['name' => 'By teacher', 'weight' => 100, 'cmids' => [(int) $quiz->cmid]],
        ]);
        $result = set_grade_categories::execute((int) $course->id, $categories);
        $result = external_api::clean_returnvalue(set_grade_categories::execute_returns(), $result);

        $this->assertTrue($result['changed']);
    }

    /**
     * A user without moodle/grade:manage gets the standard capability exception.
     */
    public function test_student_is_refused(): void {
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $student->id, (int) $course->id, 'student');
        $this->setUser($student);

        $categories = json_encode([
            ['name' => 'Nope', 'weight' => 100, 'cmids' => [(int) $quiz->cmid]],
        ]);
        $this->expectException(\required_capability_exception::class);
        set_grade_categories::execute((int) $course->id, $categories);
    }

    /**
     * A change leaves exactly one plugin audit event with the $params hash.
     */
    public function test_audit_event_on_change(): void {
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $categories = json_encode([
            ['name' => 'Quizzes', 'weight' => 60, 'cmids' => [(int) $quiz->cmid]],
        ]);

        $sink = $this->redirectEvents();
        set_grade_categories::execute((int) $course->id, $categories, 'weighted_mean', 'req-9');
        $events = $sink->get_events();
        $sink->close();

        $audits = array_values(array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\grade_structure_write_audited
        ));
        $this->assertCount(1, $audits);
        $audit = $audits[0];
        $this->assertSame('local_ubionai_set_grade_categories', $audit->other['tool']);
        $this->assertSame('req-9', $audit->other['requestid']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $audit->other['arghash']);
        $this->assertSame(
            helper::audit_arg_hash([(int) $course->id, $categories, 'weighted_mean']),
            $audit->other['arghash']
        );
        // No argument value may leak into the event.
        $this->assertStringNotContainsString('Quizzes', json_encode($audit->other));
    }

    /**
     * The same arguments always produce the same audit hash (dry-run == apply).
     */
    public function test_audit_hash_is_stable(): void {
        $first = helper::audit_arg_hash([5, '[]', 'weighted_mean']);
        $second = helper::audit_arg_hash([5, '[]', 'weighted_mean']);
        $this->assertSame($first, $second);
        $this->assertNotSame($first, helper::audit_arg_hash([5, '[]', 'natural']));
    }
}
