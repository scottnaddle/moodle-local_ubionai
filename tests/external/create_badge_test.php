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
 * Tests for local_ubionai_create_badge on the per-user service.
 *
 * @covers \local_ubionai\external\create_badge
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(\local_ubionai\external\create_badge::class)]
final class create_badge_test extends \advanced_testcase {
    /**
     * Reset state before each test.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * An editing teacher creates a draft badge: awards stays 0 and nobody is awarded.
     */
    public function test_teacher_creates_draft_badge(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $criteria = json_encode(['activities' => [], 'min_course_grade' => 50]);

        $sink = $this->redirectEvents();
        $result = create_badge::execute((int) $course->id, 'Finisher', 'Finish the course', $criteria);
        $result = external_api::clean_returnvalue(create_badge::execute_returns(), $result);
        $events = $sink->get_events();
        $sink->close();

        $this->assertGreaterThan(0, $result['badgeid']);
        $this->assertSame(0, $result['awards']);

        // The badge stays inactive (a draft never becomes active here): nobody is awarded
        // and review_all_criteria() never runs.
        $this->assertSame(0, (int) $DB->count_records('badge_issued', ['badgeid' => $result['badgeid']]));
        $record = $DB->get_record('badge', ['id' => $result['badgeid']], '*', MUST_EXIST);
        $this->assertSame(BADGE_STATUS_INACTIVE, (int) $record->status);

        // Exactly one plugin audit event, and no argument value inside it.
        $audits = array_values(array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\badge_write_audited
        ));
        $this->assertCount(1, $audits);
        $this->assertStringNotContainsString('Finisher', json_encode($audits[0]->other));
    }

    /**
     * Site badges (front page course) are refused.
     */
    public function test_site_course_is_refused(): void {
        global $SITE;

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $this->expectException(\invalid_parameter_exception::class);
        create_badge::execute((int) $SITE->id, 'Site badge', 'Nope', json_encode(['min_course_grade' => 1]));
    }

    /**
     * Badges disabled on the site is refused.
     */
    public function test_badges_disabled_is_refused(): void {
        global $CFG;

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $CFG->enablebadges = 0;
        $this->expectException(\invalid_parameter_exception::class);
        create_badge::execute((int) $course->id, 'B', 'd', json_encode(['min_course_grade' => 1]));
    }

    /**
     * Course badges disabled on the site is refused.
     */
    public function test_course_badges_disabled_is_refused(): void {
        global $CFG;

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $CFG->badges_allowcoursebadges = 0;
        $this->expectException(\invalid_parameter_exception::class);
        create_badge::execute((int) $course->id, 'B', 'd', json_encode(['min_course_grade' => 1]));
    }

    /**
     * A student (and any user without the badge capabilities) is refused.
     */
    public function test_student_is_refused(): void {
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $student->id, (int) $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        create_badge::execute((int) $course->id, 'B', 'd', json_encode(['min_course_grade' => 1]));
    }

    /**
     * A teacher of another course is refused on this course.
     */
    public function test_other_course_teacher_is_refused(): void {
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $other->id, 'editingteacher');
        $this->setUser($teacher);

        $this->expectException(\require_login_exception::class);
        create_badge::execute((int) $course->id, 'B', 'd', json_encode(['min_course_grade' => 1]));
    }

    /**
     * A cmid from another course is refused.
     */
    public function test_cross_course_cmid_is_refused(): void {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $other = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $other->id]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $criteria = json_encode(['activities' => [(int) $assign->cmid]]);
        $this->expectException(\invalid_parameter_exception::class);
        $this->expectExceptionMessage('is not an activity of this course');
        create_badge::execute((int) $course->id, 'Hijack', 'd', $criteria);
    }

    /**
     * enable=true is refused and never awards anything.
     */
    public function test_enable_true_is_refused(): void {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $this->expectException(\invalid_parameter_exception::class);
        try {
            create_badge::execute((int) $course->id, 'B', 'd', json_encode(['min_course_grade' => 1]), true);
        } finally {
            // No badge was created and no award happened.
            $this->assertSame(0, (int) $DB->count_records('badge'));
            $this->assertSame(0, (int) $DB->count_records('badge_issued'));
        }
    }

    /**
     * The ubionai_user service function list contains local_ubionai_create_badge.
     */
    public function test_ubionai_user_service_includes_create_badge(): void {
        global $DB;

        $service = $DB->get_record('external_services', ['shortname' => 'ubionai_user'], '*', MUST_EXIST);
        $functions = $DB->get_fieldset_select(
            'external_services_functions',
            'functionname',
            'externalserviceid = ?',
            [$service->id]
        );
        $this->assertContains('local_ubionai_create_badge', $functions);
    }

    /**
     * The audit event carries the $params hash and only fires when a badge was created.
     */
    public function test_audit_event_uses_params_hash(): void {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user((int) $teacher->id, (int) $course->id, 'editingteacher');
        $this->setUser($teacher);

        $criteria = json_encode(['min_course_grade' => 50]);

        $sink = $this->redirectEvents();
        $result = create_badge::execute((int) $course->id, 'R', 'Finish', $criteria, false, 'req-7');
        external_api::clean_returnvalue(create_badge::execute_returns(), $result);
        $events = $sink->get_events();
        $sink->close();

        $audits = array_values(array_filter(
            $events,
            fn(\core\event\base $e): bool => $e instanceof \local_ubionai\event\badge_write_audited
        ));
        $this->assertCount(1, $audits);
        $audit = $audits[0];
        $this->assertSame('local_ubionai_create_badge', $audit->other['tool']);
        $this->assertSame('req-7', $audit->other['requestid']);
        $this->assertSame('badge', $audit->objecttable);
        $this->assertSame($result['badgeid'], $audit->objectid);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $audit->other['arghash']);
        $this->assertSame(
            helper::audit_arg_hash([(int) $course->id, 'R', 'Finish', $criteria]),
            $audit->other['arghash']
        );
    }

    /**
     * The same validated parameters always produce the same audit hash.
     */
    public function test_audit_hash_is_stable(): void {
        $first = helper::audit_arg_hash([5, 'R', 'Finish', '{"min_course_grade":50}']);
        $second = helper::audit_arg_hash([5, 'R', 'Finish', '{"min_course_grade":50}']);
        $this->assertSame($first, $second);
        $this->assertNotSame($first, helper::audit_arg_hash([5, 'R2', 'Finish', '{"min_course_grade":50}']));
    }
}
