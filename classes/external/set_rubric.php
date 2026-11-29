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
use invalid_parameter_exception;
use local_ubionai\event\grade_structure_write_audited;
use local_ubionai\local\helper;
use stdClass;

/**
 * Define (or replace) the rubric of an activity.
 *
 * Advanced grading areas (assign submissions, forum whole-forum grading, ...) get a ready gradingform_rubric
 * definition; workshops using the rubric grading strategy get their assessment form replaced.
 *
 * The call only touches the grading form structure. Student grades and personal data are
 * neither read nor written.
 *
 * @package    local_ubionai
 * @copyright  2026 scottnaddle
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_rubric extends external_api {
    /** @var int Maximum number of criteria. */
    private const MAX_CRITERIA = 30;

    /** @var int Maximum number of levels per criterion. */
    private const MAX_LEVELS = 10;

    /**
     * Describes the parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id the activity belongs to'),
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'name' => new external_value(PARAM_TEXT, 'Rubric name'),
            'criteria' => new external_value(
                PARAM_RAW,
                'JSON array: [{"description": "...", "levels": [{"definition": "...", "score": 0}]}]'
            ),
            'description' => new external_value(PARAM_RAW, 'Rubric description (HTML)', VALUE_DEFAULT, ''),
            'areaname' => new external_value(
                PARAM_AREA,
                'Grading area (ignored for workshops)',
                VALUE_DEFAULT,
                'submissions'
            ),
            'requestid' => new external_value(
                PARAM_ALPHANUMEXT,
                'Optional caller request id for audit correlation',
                VALUE_DEFAULT,
                ''
            ),
        ]);
    }

    /**
     * Save the rubric.
     *
     * @param int $courseid course id the activity belongs to
     * @param int $cmid course module id
     * @param string $name rubric name
     * @param string $criteria JSON criteria
     * @param string $description rubric description
     * @param string $areaname grading area
     * @param string $requestid optional caller request id for audit correlation
     * @return array
     */
    public static function execute(
        int $courseid,
        int $cmid,
        string $name,
        string $criteria,
        string $description = '',
        string $areaname = 'submissions',
        string $requestid = ''
    ): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/grade/grading/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'cmid' => $cmid,
            'name' => $name,
            'criteria' => $criteria,
            'description' => $description,
            'areaname' => $areaname,
            'requestid' => $requestid,
        ]);
        $name = trim($params['name']);
        if ($name === '') {
            throw new invalid_parameter_exception('name must not be empty');
        }

        // Cross-course guard: the activity must belong to the requested course.
        $course = $DB->get_record('course', ['id' => $params['courseid']], '*', MUST_EXIST);
        $cm = get_coursemodule_from_id('', $params['cmid'], $course->id, false, IGNORE_MISSING);
        if (!$cm || (int) $cm->course !== (int) $course->id) {
            throw new invalid_parameter_exception(
                "Activity {$params['cmid']} does not belong to course {$course->id}"
            );
        }
        $context = \context_module::instance($cm->id);
        self::validate_context($context);

        // Parse before deciding whether anything changes: an invalid rubric never writes or audits.
        if ($cm->modname === 'workshop') {
            $parsed = self::parse_criteria($params['criteria'], true);
            return self::save_workshop_rubric($course, $cm, $context, $parsed, $params['requestid']);
        }

        $parsed = self::parse_criteria($params['criteria'], false);
        require_capability('moodle/grade:managegradingforms', $context);

        $manager = get_grading_manager($context, 'mod_' . $cm->modname, $params['areaname']);
        $areas = $manager->get_available_areas();
        if (!array_key_exists($params['areaname'], $areas)) {
            $known = $areas ? implode(', ', array_keys($areas)) : 'none';
            throw new invalid_parameter_exception(
                "Activity {$cm->id} ({$cm->modname}) has no grading area '{$params['areaname']}' (available: {$known})"
            );
        }
        if (!array_key_exists('rubric', $manager->get_available_methods(false))) {
            throw new invalid_parameter_exception('The rubric grading method (gradingform_rubric) is not available');
        }

        // Refuse before switching the method, so a used rubric is never touched.
        $controller = $manager->get_controller('rubric');
        if ($controller->has_active_instances()) {
            throw new invalid_parameter_exception('The current rubric has already been used for grading; edit it in Moodle');
        }

        // An identical definition is already stored: nothing changes and nothing is audited.
        $definitionid = self::matching_definition_id($controller, $name, $params['description'], $parsed);
        if ($definitionid !== null) {
            return [
                'definitionid' => $definitionid,
                'method' => 'rubric',
                'criteria' => count($parsed),
                'maxscore' => (float) $controller->get_min_max_score()['maxscore'],
                'changed' => false,
            ];
        }

        $newcriteria = [];
        foreach ($parsed as $i => [$criteriondescription, $levels]) {
            $newlevels = [];
            foreach ($levels as $j => [$definition, $score]) {
                $newlevels['NEWID' . ($j + 1)] = ['definition' => $definition, 'score' => $score];
            }
            $newcriteria['NEWID' . ($i + 1)] = [
                'sortorder' => $i + 1,
                'description' => $criteriondescription,
                'levels' => $newlevels,
            ];
        }
        $options = \gradingform_rubric_controller::get_default_options();
        // Show the rubric (with level scores) to students before and after grading.
        $options['alwaysshowdefinition'] = 1;
        $options['showdescriptionstudent'] = 1;
        $options['showscorestudent'] = 1;
        $options['showremarksstudent'] = 1;

        $definition = (object) [
            'name' => $name,
            // No draft item: the description is stored as it is.
            'description_editor' => ['text' => $params['description'], 'format' => FORMAT_HTML, 'itemid' => 0],
            'rubric' => ['criteria' => $newcriteria, 'options' => $options],
            'status' => \gradingform_controller::DEFINITION_STATUS_READY,
        ];

        $transaction = $DB->start_delegated_transaction();
        $manager->set_active_method('rubric');
        // Existing criteria are not in the new definition, so update_definition() deletes them.
        $controller->update_definition($definition);
        $transaction->allow_commit();
        $saved = $controller->get_definition(true);

        self::audit($course, $cm, $params, [
            $params['courseid'], $params['cmid'], $name, $params['criteria'],
            $params['description'], $params['areaname'],
        ]);

        return [
            'definitionid' => (int) $saved->id,
            'method' => 'rubric',
            'criteria' => count($parsed),
            'maxscore' => (float) $controller->get_min_max_score()['maxscore'],
            'changed' => true,
        ];
    }

    /**
     * Log the write with its agent provenance (tool, argument hash, request id).
     *
     * No argument value is logged - only a sha256 over the canonicalised arguments,
     * so rubric content never lands in the logs.
     *
     * @param stdClass $course course record
     * @param stdClass $cm course module
     * @param array $params validated parameters (only requestid is read)
     * @param array $args arguments to hash
     */
    private static function audit(stdClass $course, stdClass $cm, array $params, array $args): void {
        $event = grade_structure_write_audited::create_from_grade_structure(
            \context_course::instance((int) $course->id),
            (int) $course->id,
            'local_ubionai_set_rubric',
            helper::audit_arg_hash($args),
            (string) ($params['requestid'] ?? '')
        );
        $event->trigger();
    }

    /**
     * Replace the assessment form of a workshop using the rubric grading strategy.
     *
     * @param stdClass $course course record
     * @param stdClass $cm course module
     * @param \context_module $context module context
     * @param array $parsed list of [description, [[definition, score], ...]]
     * @param string $requestid optional caller request id for audit correlation
     * @return array
     */
    private static function save_workshop_rubric(
        stdClass $course,
        stdClass $cm,
        \context_module $context,
        array $parsed,
        string $requestid
    ): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/workshop/locallib.php');

        require_capability('mod/workshop:editdimensions', $context);
        $record = $DB->get_record('workshop', ['id' => $cm->instance], '*', MUST_EXIST);
        if ($record->strategy !== 'rubric') {
            throw new invalid_parameter_exception(
                "Workshop {$cm->id} uses the '{$record->strategy}' grading strategy; set strategy to 'rubric' first"
            );
        }
        $assessed = $DB->record_exists_sql(
            "SELECT 1
               FROM {workshop_assessments} a
               JOIN {workshop_submissions} s ON s.id = a.submissionid
              WHERE s.workshopid = :workshopid AND a.grade IS NOT NULL",
            ['workshopid' => $record->id]
        );
        if ($assessed) {
            throw new invalid_parameter_exception('This workshop already has assessments; edit its form in Moodle');
        }

        $existing = $DB->get_records('workshopform_rubric', ['workshopid' => $record->id], 'sort', 'id');
        // An identical form already stored: nothing changes and nothing is audited.
        if ($existing && self::workshop_form_matches($parsed, $existing)) {
            return [
                'definitionid' => 0,
                'method' => 'workshopform_rubric',
                'criteria' => count($parsed),
                'maxscore' => self::workshop_max_score($parsed),
                'changed' => false,
            ];
        }

        $workshop = new \workshop($record, $cm, $course, $context);
        $strategy = $workshop->grading_strategy_instance();

        // Shape the data like the strategy's edit form: new dimensions first, then the existing ones with an
        // empty description, which save_edit_strategy_form() deletes together with their levels.
        $raw = new stdClass();
        $raw->config_layout = 'grid';
        $i = 0;
        foreach ($parsed as [$description, $levels]) {
            $raw->{'dimensionid__idx_' . $i} = 0;
            $raw->{'description__idx_' . $i . '_editor'} = ['text' => $description, 'format' => FORMAT_HTML, 'itemid' => 0];
            // The strategy expects the levels ordered by grade.
            usort($levels, fn($a, $b) => $a[1] <=> $b[1]);
            foreach ($levels as $j => [$definition, $score]) {
                $raw->{'levelid__idx_' . $i . '__idy_' . $j} = 0;
                $raw->{'grade__idx_' . $i . '__idy_' . $j} = (int) $score;
                $raw->{'definition__idx_' . $i . '__idy_' . $j} = $definition;
            }
            $i++;
        }
        foreach ($existing as $dimensionid) {
            $raw->{'dimensionid__idx_' . $i} = (int) $dimensionid->id;
            $raw->{'description__idx_' . $i . '_editor'} = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
            $levelids = $DB->get_fieldset_select('workshopform_rubric_levels', 'id', 'dimensionid = ?', [$dimensionid->id]);
            foreach (array_values($levelids) as $j => $levelid) {
                $raw->{'levelid__idx_' . $i . '__idy_' . $j} = $levelid;
                $raw->{'grade__idx_' . $i . '__idy_' . $j} = 0;
                $raw->{'definition__idx_' . $i . '__idy_' . $j} = '';
            }
            $i++;
        }
        $raw->norepeats = $i;

        $transaction = $DB->start_delegated_transaction();
        $strategy->save_edit_strategy_form($raw);
        $transaction->allow_commit();

        self::audit($course, $cm, ['requestid' => $requestid], [
            $course->id, $cm->id, $cm->modname, $parsed,
        ]);

        return [
            'definitionid' => 0,
            'method' => 'workshopform_rubric',
            'criteria' => count($parsed),
            'maxscore' => self::workshop_max_score($parsed),
            'changed' => true,
        ];
    }

    /**
     * Whether the stored workshop form already carries exactly the parsed criteria.
     *
     * @param array $parsed list of [description, [[definition, score], ...]]
     * @param array $existing stored workshopform_rubric records, ordered by sort
     * @return bool
     */
    private static function workshop_form_matches(array $parsed, array $existing): bool {
        global $DB;

        $stored = [];
        foreach ($existing as $dimension) {
            $description = trim((string) $dimension->description);
            // Strip the HTML wrapper the editor form leaves around plain descriptions.
            $description = preg_replace('/^<p>(.*)<\/p>$/s', '$1', $description);
            $levels = [];
            foreach ($DB->get_records('workshopform_rubric_levels', ['dimensionid' => $dimension->id], 'sort') as $level) {
                $levels[] = [trim((string) $level->definition), (float) $level->grade];
            }
            $stored[] = [$description, $levels];
        }
        if (count($stored) !== count($parsed)) {
            return false;
        }
        foreach ($parsed as $i => [$description, $levels]) {
            $levels = array_map(fn($l) => [(string) $l[0], (float) $l[1]], $levels);
            usort($levels, fn($a, $b) => $a[1] <=> $b[1]);
            [$storedescription, $storedlevels] = $stored[$i];
            if ($storedescription !== (string) $description || $storedlevels !== $levels) {
                return false;
            }
        }
        return true;
    }

    /**
     * Id of the stored rubric definition when it already carries exactly the requested content.
     *
     * Compares the definition name, description, criterion descriptions, level definitions
     * and level scores, so a repeated identical call is a no-op (no rewrite, no audit).
     *
     * @param \gradingform_rubric_controller $controller rubric controller of the area
     * @param string $name rubric name
     * @param string $description rubric description HTML
     * @param array $parsed list of [description, [[definition, score], ...]]
     * @return int|null definition id, or null when the stored rubric differs
     */
    private static function matching_definition_id(
        \gradingform_rubric_controller $controller,
        string $name,
        string $description,
        array $parsed
    ): ?int {
        $definition = $controller->get_definition();
        if (!$definition || (int) $definition->status !== \gradingform_controller::DEFINITION_STATUS_READY) {
            return null;
        }
        if ((string) $definition->name !== $name || trim((string) $definition->description) !== trim($description)) {
            return null;
        }
        $stored = [];
        foreach ($controller->get_definition_criteria_copy() as $criterion) {
            $levels = [];
            foreach ($criterion['levels'] ?? [] as $level) {
                $levels[] = [trim((string) $level['definition']), (float) $level['score']];
            }
            $stored[] = [trim((string) $criterion['description']), $levels];
        }
        if (count($stored) !== count($parsed)) {
            return null;
        }
        foreach ($parsed as $i => [$criteriondescription, $levels]) {
            $levels = array_map(fn($l) => [(string) $l[0], (float) $l[1]], $levels);
            usort($levels, fn($a, $b) => $a[1] <=> $b[1]);
            [$storedescription, $storedlevels] = $stored[$i];
            if ($storedescription !== (string) $criteriondescription || $storedlevels !== $levels) {
                return null;
            }
        }
        return (int) $definition->id;
    }

    /**
     * Sum of the highest level score of every criterion (already validated > 0).
     *
     * @param array $parsed list of [description, [[definition, score], ...]]
     * @return float
     */
    private static function workshop_max_score(array $parsed): float {
        $maxscore = 0.0;
        foreach ($parsed as [, $levels]) {
            $maxscore += max(array_column($levels, 1));
        }
        return $maxscore;
    }

    /**
     * Decode and validate the criteria JSON (mirrors the rubric editor validation).
     *
     * @param string $json criteria JSON
     * @param bool $workshop whether the rubric is a workshop assessment form (integer scores 0..100)
     * @return array list of [description, [[definition, score], ...]]
     * @throws invalid_parameter_exception
     */
    private static function parse_criteria(string $json, bool $workshop): array {
        $criteria = helper::decode_json_list($json, 'criteria');
        if (!$criteria) {
            throw new invalid_parameter_exception('criteria must not be empty');
        }
        if (count($criteria) > self::MAX_CRITERIA) {
            throw new invalid_parameter_exception('criteria must have at most ' . self::MAX_CRITERIA . ' items');
        }
        $parsed = [];
        $maxtotal = 0.0;
        $mintotal = 0.0;
        foreach ($criteria as $i => $criterion) {
            $where = "criteria[{$i}]";
            if (!is_array($criterion) || array_is_list($criterion)) {
                throw new invalid_parameter_exception("{$where} must be an object");
            }
            $description = trim((string) ($criterion['description'] ?? ''));
            if ($description === '') {
                throw new invalid_parameter_exception("{$where}.description must not be empty");
            }
            $levels = $criterion['levels'] ?? null;
            if (!is_array($levels) || !array_is_list($levels) || count($levels) < 2) {
                throw new invalid_parameter_exception("{$where}.levels must be a list with at least 2 levels");
            }
            if (count($levels) > self::MAX_LEVELS) {
                throw new invalid_parameter_exception("{$where}.levels must have at most " . self::MAX_LEVELS . ' items');
            }
            $parsedlevels = [];
            foreach ($levels as $j => $level) {
                $definition = is_array($level) ? trim((string) ($level['definition'] ?? '')) : '';
                if ($definition === '') {
                    throw new invalid_parameter_exception("{$where}.levels[{$j}].definition must not be empty");
                }
                $score = $level['score'] ?? null;
                if (is_bool($score) || !is_numeric($score) || $score < 0) {
                    throw new invalid_parameter_exception("{$where}.levels[{$j}].score must be a number >= 0");
                }
                $score = (float) $score;
                if ($workshop && ($score != (int) $score || $score > 100)) {
                    throw new invalid_parameter_exception(
                        "{$where}.levels[{$j}].score must be a whole number between 0 and 100 for a workshop"
                    );
                }
                $parsedlevels[] = [$definition, $score];
            }
            $scores = array_column($parsedlevels, 1);
            if (count(array_unique(array_map('strval', $scores))) !== count($scores)) {
                throw new invalid_parameter_exception("{$where}.levels must have different scores");
            }
            $maxtotal += max($scores);
            $mintotal += min($scores);
            $parsed[] = [$description, $parsedlevels];
        }
        if ($maxtotal <= 0 || $maxtotal <= $mintotal) {
            throw new invalid_parameter_exception('The rubric maximum score must be greater than 0 and than its minimum');
        }
        return $parsed;
    }

    /**
     * Describes the return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'definitionid' => new external_value(PARAM_INT, 'grading_definitions id (0 for a workshop assessment form)'),
            'method' => new external_value(PARAM_ALPHANUMEXT, 'rubric or workshopform_rubric'),
            'criteria' => new external_value(PARAM_INT, 'Number of criteria saved'),
            'maxscore' => new external_value(PARAM_FLOAT, 'Sum of the highest level score of every criterion'),
            'changed' => new external_value(PARAM_BOOL, 'Whether the rubric was (re)written'),
        ]);
    }
}
