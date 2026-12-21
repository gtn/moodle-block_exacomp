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

/**
 * Tests for personal and regular assessments through Exacomp, Dakora and Diggr+.
 *
 * @package    block_exacomp
 * @copyright  2026 GTN - Global Training Network GmbH <office@gtn-solutions.com>
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_exacomp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

defined('MOODLE_INTERNAL') || die();

require_once __DIR__ . '/personal_descriptor_fixture.php';

#[RunTestsInSeparateProcesses]
#[Group('exacomp_personal_descriptors')]
final class personal_descriptor_assessment_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors();
    }

    private function itemstate(int $id): array {
        global $DB;
        $row = $DB->get_record('block_exacompitem_mm', ['itemid' => $id], '*', MUST_EXIST);
        return ['status' => (int)$row->status, 'grade' => $row->teachervalue === null ? null : (int)$row->teachervalue,
            'personal' => $this->grades($this->course, $this->personal),
            'regular' => $this->grades($this->course, $this->regular)];
    }

    public function test_grading_only_negates_available_omitted_descriptors(): void {
        global $DB;
        $example = $this->material();
        $item = $this->submission($example);
        $this->assess($this->course, $this->regular, 3);
        $this->assess($this->course, $this->personal);
        // Regrade the same submission. Omission becomes intentional only when the goal is available.
        $steps = [
            'Hidden goal preserved' => [false, $this->regular, 2, 1],
            'Available goal omitted' => [true, $this->regular, 0, 1],
            'Regular descriptor omitted' => [true, $this->personal, 1, 0],
        ];
        foreach ($steps as $case => [$enabled, $selected, $personalgrade, $regulargrade]) {
            set_config('enable_personal_descriptors', (int)$enabled, 'exacomp');
            $result = $this->service('block_exacomp_grade_item', [
                'courseid' => $this->course->id, 'userid' => $this->student->id, 'itemid' => $item, 'value' => 2,
                'status' => 2, 'comment' => 'Reviewed', 'comps' => (string)$selected,
            ]);
            $this->assertTrue($result['success'], $case);
            $this->assertEquals(1, $DB->get_field('block_exacompexameval', 'teacher_evaluation', [
                'exampleid' => $example, 'courseid' => $this->course->id, 'studentid' => $this->student->id,
            ], MUST_EXIST), $case);
            $this->assertSame(['status' => 2, 'grade' => 2, 'personal' => [1, $personalgrade],
                'regular' => [1, $regulargrade]], $this->itemstate($item), $case);
        }
    }

    public function test_grading_another_students_submission_preserves_the_owners_link_and_grades(): void {
        $example = $this->material();
        $this->assess($this->course, $this->personal);
        $peer = $this->another_student();
        $this->setUser($peer);
        // The regular link makes this course material available independently of its owner's personal goal.
        $this->assertArrayHasKey($example, block_exacomp_get_examples_by_course($this->course->id));
        $item = $this->submission($example);
        $this->setUser($this->teacher);
        $result = $this->service('block_exacomp_grade_item', [
            'courseid' => $this->course->id, 'userid' => $peer->id, 'itemid' => $item, 'value' => 2,
            'status' => 2, 'comment' => 'Reviewed', 'comps' => (string)$this->regular,
        ]);
        $this->assertTrue($result['success']);
        $this->assertSame([1, 1], $this->links($example));
        $this->assertSame([1, 2], $this->grades($this->course, $this->personal));
        $this->assertSame([null, null], $this->grades($this->course, $this->personal, $peer));
        $this->assertSame(1, $this->grades($this->course, $this->regular, $peer)[1]);
    }

    public function test_diggrplus_validates_descriptors_before_updating_submission_and_grades(): void {
        global $DB;
        // Do not mistake the PHPUnit transaction for an unfinished service transaction.
        $this->preventResetByRollback();
        $item = $this->submission($this->material());
        $this->assess($this->course, $this->personal);
        $before = $this->itemstate($item);
        $this->assertSame(1, $before['status']);
        // The teacher's grading selection predates the feature being switched off.
        $params = ['itemid' => $item, 'teachervalue' => 2, 'descriptorgradings' => [
            ['descriptorid' => $this->regular, 'teachervalue' => 1],
            ['descriptorid' => $this->personal, 'teachervalue' => 3],
        ]];
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $result = $this->dispatch('diggrplus_grade_item', $params);
        $after = $this->itemstate($item);
        $transaction = $DB->is_transaction_started();
        $this->assertFalse($transaction);
        $this->assertTrue($result['error']);
        $this->assertSame('Personal competencies are disabled', $result['exception']->errorcode);
        $this->assertSame($before, $after);

        set_config('enable_personal_descriptors', 1, 'exacomp');
        $this->assertTrue($this->service('diggrplus_grade_item', $params)['success']);
        $this->assertSame(['status' => 2, 'grade' => 2, 'personal' => [1, 3], 'regular' => [null, 1]],
            $this->itemstate($item));
    }

    public static function grading_services(): array {
        return [
            'Exacomp with personal grade' => ['block_exacomp_grade_item'],
            'Diggr+ with descriptor grade' => ['diggrplus_grade_item'],
        ];
    }

    #[Group('exacomp_personal_security')]
    #[DataProvider('grading_services')]
    public function test_student_cannot_grade_own_submission_as_teacher(string $function): void {
        $item = $this->submission($this->material());
        $this->assess($this->course, $this->personal);
        $this->setUser($this->student);
        $this->assertFalse(block_exacomp_is_teacher($this->course->id));
        if ($function === 'block_exacomp_grade_item') {
            $params = ['courseid' => $this->course->id, 'userid' => $this->student->id, 'itemid' => $item,
                'value' => 2, 'status' => 2, 'comment' => 'Reviewed', 'comps' => (string)$this->personal];
        } else {
            $params = ['itemid' => $item, 'teachervalue' => 2, 'descriptorgradings' => [
                ['descriptorid' => $this->personal, 'teachervalue' => 3],
            ]];
        }
        $this->assert_grading_denied($function, $params);
    }

    #[Group('exacomp_personal_security')]
    public function test_student_cannot_save_teacher_evaluation_in_grading_grid(): void {
        $this->show_course_topic();
        $this->assess($this->course, $this->personal);
        $this->setUser($this->student);
        $this->assert_grading_denied('diggrplus_v_save_student_grading', [
            'userid' => $this->student->id, 'courseid' => $this->course->id, 'subjects' => [],
            'descriptors' => [['id' => $this->personal, 'teacherevaluation' => 3, 'personalisedtext' => 'Reviewed']],
        ]);
    }

    #[Group('exacomp_personal_security')]
    public function test_self_assessment_requires_a_shared_course_topic(): void {
        global $DB, $COURSE;
        $this->assess($this->course, $this->personal);
        $target = $this->getDataGenerator()->create_course();
        $this->enrol_users($target);
        $this->topic($target);
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $this->topic, 'courseid' => $target->id]);
        $COURSE = $target;
        $this->setUser($this->student);
        $this->assertCount(1, competence_grid::get_student_descriptors($target->id, $this->student->id));
        $params = ['courseid' => $target->id, 'descriptorid' => $this->personal, 'value' => 3];
        $this->assertTrue($this->service('block_exacomp_set_competence', $params)['success']);
        $this->assertSame([3, null], $this->grades($target, $this->personal));
        $this->assertSame([1, 2], $this->grades($this->course, $this->personal));

        // Enrolment in another course with an unrelated topic grants no right to assess this goal there.
        $other = $this->getDataGenerator()->create_course();
        $this->enrol_users($other);
        $this->topic($other);
        $COURSE = $other;
        $this->assertSame([], competence_grid::get_student_descriptors($other->id, $this->student->id));
        $params['courseid'] = $other->id;
        $this->assert_grading_denied('block_exacomp_set_competence', $params);
    }

    #[Group('exacomp_personal_security')]
    public function test_self_assessment_respects_ownership_and_the_feature_setting(): void {
        $this->assess($this->course, $this->personal);
        $params = ['courseid' => $this->course->id, 'descriptorid' => $this->personal, 'value' => 3];
        $this->setUser($this->another_student());
        $this->assert_grading_denied('block_exacomp_set_competence', $params, 'Student descriptor of another student');

        $this->setUser($this->student);
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->assert_grading_denied('block_exacomp_set_competence', $params, 'Personal competencies are disabled');
        $params = ['courseid' => $this->course->id, 'descriptorid' => $this->regular];
        foreach ([2, 0] as $value) {
            $result = $this->service('block_exacomp_set_competence', $params + ['value' => $value]);
            $this->assertTrue($result['success']);
            // This service clears a self-assessment when given zero.
            $this->assertSame([$value ?: null, null], $this->grades($this->course, $this->regular));
            $this->assertSame([1, 2], $this->grades($this->course, $this->personal));
        }
    }

    #[Group('exacomp_personal_security')]
    public function test_teacher_assessment_requires_topic_in_selected_course(): void {
        global $COURSE;
        $this->assess($this->course, $this->personal);
        $other = $this->getDataGenerator()->create_course();
        $this->enrol_users($other);
        $this->topic($other);
        $COURSE = $other;
        $this->setUser($this->teacher);
        $this->assertTrue(block_exacomp_is_teacher($other->id));
        $this->assertSame([], competence_grid::get_student_descriptors($other->id, $this->student->id));
        $this->assert_grading_denied('dakora_set_competence', [
            'courseid' => $other->id, 'userid' => $this->student->id, 'compid' => $this->personal,
            'comptype' => BLOCK_EXACOMP_TYPE_DESCRIPTOR, 'role' => BLOCK_EXACOMP_ROLE_TEACHER,
            'value' => 3, 'additionalinfo' => 3, 'evalniveauid' => -1, 'subjectid' => $this->subject,
        ]);
    }

    #[Group('exacomp_personal_security')]
    public function test_grade_history_is_limited_to_courses_the_teacher_can_access(): void {
        global $DB, $COURSE;
        $firstteacher = $this->teacher;
        $this->assess($this->course, $this->personal);
        $other = $this->getDataGenerator()->create_course();
        // A separate reviewer in B keeps the first teacher outside that course.
        $this->teacher = $this->getDataGenerator()->create_user();
        $this->enrol_users($other);
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $this->topic, 'courseid' => $other->id]);
        $this->assess($other, $this->personal, 3);
        $COURSE = $this->course;
        $this->setUser($firstteacher);
        $this->assertTrue(block_exacomp_is_teacher($this->course->id));
        $this->assertFalse(is_enrolled(\context_course::instance($other->id), $firstteacher));
        $history = $this->service('diggrplus_get_all_competency_gradings', [
            'compid' => $this->personal, 'comptype' => BLOCK_EXACOMP_TYPE_DESCRIPTOR, 'userid' => $this->student->id,
        ]);
        $results = [];
        foreach ($history as $row) {
            $results[] = [(int)$row['courseid'], (int)$row['grading'], (int)$row['reviewer']['userid']];
        }
        $this->assertSame([[(int)$this->course->id, 2, (int)$firstteacher->id]], $results);
    }

    public function test_profile_comparison_returns_only_the_selected_students_visible_grades(): void {
        $this->show_course_topic();
        $this->goal($this->course, $this->topic, 'Peer goal', $this->another_student());
        $this->assess($this->course, $this->personal);
        $this->assess($this->course, $this->regular, 3);
        foreach ([true, false] as $enabled) {
            set_config('enable_personal_descriptors', (int)$enabled, 'exacomp');
            $result = $this->service('dakora_get_competence_profile_comparison', [
                'courseid' => $this->course->id, 'userid' => $this->student->id, 'topicid' => $this->topic,
            ]);
            $rows = $result['descriptors'];
            $expected = $enabled ? [$this->regular, $this->personal] : [$this->regular];
            $this->assertEqualsCanonicalizing($expected, array_column($rows, 'descriptorid'));
            $indexed = array_column($rows, null, 'descriptorid');
            $this->assertEquals(3, $indexed[$this->regular]['teacherevaluation']);
            if ($enabled) {
                $this->assertEquals(1, $indexed[$this->personal]['studentevaluation']);
                $this->assertEquals(2, $indexed[$this->personal]['teacherevaluation']);
            }
        }
    }
}
