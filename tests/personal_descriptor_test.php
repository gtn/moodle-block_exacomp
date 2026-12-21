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
 * Tests for personal descriptor creation, ownership and deletion.
 *
 * @package    block_exacomp
 * @copyright  2026 GTN - Global Training Network GmbH <office@gtn-solutions.com>
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_exacomp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

defined('MOODLE_INTERNAL') || die();

require_once __DIR__ . '/personal_descriptor_fixture.php';

#[Group('exacomp_personal_descriptors')]
final class personal_descriptor_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors();
    }

    public function test_creation_validates_the_title_and_records_ownership(): void {
        global $DB;
        $title = str_repeat('ä', 1333);
        $id = $this->goal($this->course, $this->topic, '  ' . $title . '  ');
        $row = $DB->get_record('block_exacompdescriptors', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame($title, $row->title);
        $this->assertEquals($this->student->id, $row->studentid);
        $this->assertEquals($this->student->id, $row->creatorid);
        $this->assertEquals(0, $row->parentid);
        $this->assertNull($row->niveauid);
        $this->assertEquals($this->topic, $DB->get_field('block_exacompdescrtopic_mm', 'topicid',
            ['descrid' => $id], MUST_EXIST));
        $this->assertSame(0, competence_grid::get_descriptor_studentid((object)['id' => $this->regular]));
        $this->assertSame((int)$this->student->id, competence_grid::get_descriptor_studentid((object)['id' => $id]));

        $tables = ['block_exacompdescriptors', 'block_exacompdescrtopic_mm', 'block_exacompdescrvisibility'];
        $before = $this->snapshot($tables);
        foreach (['blank' => " \t\n", 'too long' => $title . 'ä'] as $case => $invalid) {
            try {
                competence_grid::add_student_descriptor($this->course->id, $this->topic, $invalid);
                $this->fail('Accepted a title that was ' . $case);
            } catch (\invalid_parameter_exception $exception) {
                $this->assertSame($before, $this->snapshot($tables), $case);
            }
        }
    }

    public function test_creation_requires_an_enrolled_student_and_enabled_feature(): void {
        $this->setUser($this->teacher);
        $this->assert_creation_denied('Only students can add student descriptors');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assert_creation_denied('Student is not enrolled in the course');
        $this->setUser($this->student);
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->assert_creation_denied('Personal competencies are disabled');
    }

    private function assert_creation_denied(string $reason, ?int $topic = null, int $level = 0): void {
        $tables = ['block_exacompdescriptors', 'block_exacompdescrtopic_mm', 'block_exacompdescrvisibility'];
        $before = $this->snapshot($tables);
        try {
            competence_grid::add_student_descriptor($this->course->id, $topic ?? $this->topic, 'Practice', $level);
            $this->fail('Expected creation to be denied for ' . $reason);
        } catch (\block_exacomp_permission_exception $exception) {
            $this->assertSame($reason, $exception->errorcode);
        }
        $this->assertSame($before, $this->snapshot($tables), $reason);
    }

    // Topic visibility is cached for the request, while PHPUnit may reuse course and user IDs.
    #[RunInSeparateProcess]
    public function test_creation_requires_a_visible_course_topic(): void {
        $foreign = $this->topic($this->getDataGenerator()->create_course());
        $this->assert_creation_denied('No course topic', $foreign);

        $peer = $this->another_student();
        $this->setUser($this->teacher);
        block_exacomp_set_topic_visibility($this->topic, $this->course->id, 0, $peer->id);
        $this->setUser($peer);
        $this->assert_creation_denied('Topic is not visible');
    }

    #[RunInSeparateProcess]
    public function test_creation_accepts_only_visible_levels_used_in_the_subject(): void {
        global $DB;
        $this->setUser($this->teacher);
        $visible = $DB->insert_record('block_exacompniveaus', ['title' => 'Available']);
        $hidden = $DB->insert_record('block_exacompniveaus', ['title' => 'Unavailable']);
        foreach ([$visible, $hidden] as $level) {
            descriptor::insertInCourse($this->course->id, [
                'title' => 'Practice ' . $level, 'topicid' => $this->topic, 'niveauid' => $level,
            ]);
        }
        block_exacomp_set_niveau_visibility($this->topic, $this->course->id, 0, $this->student->id, $hidden);
        $this->setUser($this->student);
        $goal = competence_grid::add_student_descriptor($this->course->id, $this->topic, 'Practice', $visible);
        $this->assertEquals($visible, $DB->get_field('block_exacompdescriptors', 'niveauid', ['id' => $goal->id]));
        $this->assert_creation_denied('Invalid difficulty level', level: $hidden);
        $unused = $DB->insert_record('block_exacompniveaus', ['title' => 'Unused']);
        $this->assert_creation_denied('Invalid difficulty level', level: $unused);
    }

    public function test_teacher_cannot_attach_children_to_a_personal_descriptor(): void {
        global $DB;
        $this->setUser($this->teacher);
        $child = descriptor::insertInCourse($this->course->id, ['parentid' => $this->regular, 'title' => 'Child']);
        $this->assertEquals(0, $DB->get_field('block_exacompdescriptors', 'studentid', ['id' => $child->id], MUST_EXIST));
        $this->expectException(\block_exacomp_permission_exception::class);
        descriptor::insertInCourse($this->course->id, ['parentid' => $this->personal, 'title' => 'Child']);
    }

    #[Group('exacomp_personal_security')]
    public function test_only_owner_can_modify_and_delete_a_shared_descriptor_when_enabled(): void {
        global $DB, $COURSE;
        $other = $this->getDataGenerator()->create_course();
        $this->enrol_users($other);
        $this->topic($other);
        $goal = descriptor::get($this->personal, null, MUST_EXIST);
        block_exacomp_require_personal_descriptor_modification($goal, $this->course->id);
        try {
            block_exacomp_require_personal_descriptor_modification($goal, $other->id);
            $this->fail('Enrolment alone must not grant access to an unrelated topic');
        } catch (\block_exacomp_permission_exception $exception) {
            $this->assertSame('Not allowed to modify this personal descriptor', $exception->errorcode);
        }

        // Sharing the topic makes the same descriptor available in the second course.
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $this->topic, 'courseid' => $other->id]);
        block_exacomp_require_personal_descriptor_modification($goal, $other->id);
        $this->assess($this->course, $this->personal);
        $this->assess($other, $this->personal, 3);
        $COURSE = $this->course;
        $tables = ['block_exacompdescriptors', 'block_exacompdescrtopic_mm', 'block_exacompdescrvisibility',
            'block_exacompcompuser'];
        $before = $this->snapshot($tables);
        foreach ([$this->another_student(), $this->teacher, $this->student] as $actor) {
            $enabled = $actor->id != $this->student->id;
            set_config('enable_personal_descriptors', (int)$enabled, 'exacomp');
            $this->setUser($actor);
            try {
                block_exacomp_delete_personal_descriptor($goal, $this->course->id);
                $this->fail('Deletion must be denied');
            } catch (\block_exacomp_permission_exception $exception) {
                $this->assertSame($enabled ? 'Student descriptor of another student'
                    : 'Personal descriptor modification is not available', $exception->errorcode);
            }
            $this->assertSame($before, $this->snapshot($tables));
        }
        set_config('enable_personal_descriptors', 1, 'exacomp');
        $this->setUser($this->student);
        block_exacomp_delete_personal_descriptor($goal, $this->course->id);
        $this->assertFalse($DB->record_exists('block_exacompdescriptors', ['id' => $this->personal]));
        $this->assertSame([null, null], $this->grades($this->course, $this->personal));
        $this->assertSame([null, null], $this->grades($other, $this->personal));
        $this->assertTrue($DB->record_exists('block_exacompdescriptors', ['id' => $this->regular]));
    }

    #[Group('exacomp_personal_security')]
    public function test_teacher_reordering_regular_descriptors_preserves_personal_sorting(): void {
        global $DB;
        $this->setUser($this->teacher);
        $sorting = fn(int $id) => (int)$DB->get_field('block_exacompdescriptors', 'sorting', ['id' => $id], MUST_EXIST);
        $before = $sorting($this->personal);
        $this->assertLessThan($before, $sorting($this->regular));
        block_exacomp_descriptor_order($this->regular, 'down', $this->course->id, $this->topic);
        $this->assertSame($before, $sorting($this->personal));
    }
}
