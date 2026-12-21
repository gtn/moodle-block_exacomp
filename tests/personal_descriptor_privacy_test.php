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
 * Tests for personal descriptor discovery, export and course retention.
 *
 * @package    block_exacomp
 * @copyright  2026 GTN - Global Training Network GmbH <office@gtn-solutions.com>
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_exacomp;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use PHPUnit\Framework\Attributes\DataProvider;
use tool_dataprivacy as dp;
use PHPUnit\Framework\Attributes\Group;

defined('MOODLE_INTERNAL') || die();

require_once __DIR__ . '/personal_descriptor_fixture.php';

#[Group('exacomp_personal_descriptors')]
final class personal_descriptor_privacy_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors(['startdate' => time() - 2 * YEARSECS, 'enddate' => time() - YEARSECS]);
    }

    public function test_unassessed_owner_is_discoverable_in_each_linked_course_while_disabled(): void {
        global $DB;
        $shared = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $this->enrol_users($shared);
        $this->enrol_users($other);
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $this->topic, 'courseid' => $shared->id]);
        $this->topic($other);
        $peer = $this->another_student();
        $this->assertSame([null, null], $this->grades($this->course, $this->personal));

        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->setAdminUser();
        $contexts = privacy\provider::get_contexts_for_userid($this->student->id)->get_contextids();
        foreach ([$this->course, $shared] as $course) {
            $context = \context_course::instance($course->id);
            $this->assertContains((int)$context->id, array_map('intval', $contexts));
            $users = new userlist($context, 'block_exacomp');
            privacy\provider::get_users_in_context($users);
            $ids = array_map('intval', $users->get_userids());
            $this->assertContains((int)$this->student->id, $ids);
            $this->assertNotContains((int)$peer->id, $ids);
        }
        $this->assertNotContains((int)\context_course::instance($other->id)->id, array_map('intval', $contexts));
    }

    public function test_privacy_export_preserves_assessments_regardless_of_setting(): void {
        $this->show_course_topic();
        $this->goal($this->course, $this->topic, 'Private peer goal', $this->another_student());
        $ungraded = $this->goal($this->course, $this->topic, 'Unassessed');
        $this->assertSame([null, null], $this->grades($this->course, $ungraded));
        set_config('assessment_comp_diffLevel', 1, 'exacomp');
        $this->assess($this->course, $this->regular, 3);
        // A zero assessment must survive the removal of empty fields from the export.
        $negative = $this->goal($this->course, $this->topic, 'Negative');
        $this->assess($this->course, $this->personal, 2);
        $this->assess($this->course, $negative, 0);
        $this->setAdminUser();
        foreach ([1, 0] as $enabled) {
            set_config('enable_personal_descriptors', $enabled, 'exacomp');
            $this->assert_exported_assessments();
        }
    }

    private function assert_exported_assessments(): void {
        writer::reset();
        $context = \context_course::instance($this->course->id);
        privacy\provider::export_user_data(new approved_contextlist($this->student, 'block_exacomp', [$context->id]));
        $writer = writer::with_context($context);
        $personal = $writer->get_data(['Exacomp/student descriptors'])->student_descriptors ?? [];
        $overview = $writer->get_data(['Exacomp/gradings'])->competences_overview ?? [];
        $control = $overview[$this->subject]['topics'][$this->topic]['descriptors'][$this->regular] ?? [];
        $this->assertEquals('3', $control['assessment_grade'] ?? null, 'Regular teacher grade control');
        $this->assertNotEmpty($control['assessment_selfgrade'] ?? null);
        $this->assertEqualsCanonicalizing(['Personal A', 'Negative', 'Unassessed'], array_column($personal, 'title'));
        $bytitle = array_column($personal, null, 'title');
        $this->assertArrayNotHasKey('assessment_grade', $bytitle['Unassessed']);
        $this->assertArrayNotHasKey('assessment_selfgrade', $bytitle['Unassessed']);
        foreach (['Personal A' => 2, 'Negative' => 0] as $title => $grade) {
            $record = $bytitle[$title];
            $this->assertSame('Topic ' . $this->course->id, $record['topic']);
            $this->assertSame($control['assessment_selfgrade'], $record['assessment_selfgrade'] ?? null);
            $this->assertEquals((string)$grade, $record['assessment_grade'] ?? null, 'Personal teacher grade');
        }
    }

    /** Configure synthetic retention rules following tool_dataprivacy's expired_contexts_test. */
    private function expire(bool $partial): void {
        global $DB;
        $periods = [CONTEXT_SYSTEM => 'P5Y', CONTEXT_USER => 'P5Y', CONTEXT_COURSE => $partial ? 'P5Y' : 'PT1H'];
        foreach ($periods as $level => $period) {
            $purpose = new dp\purpose(0, (object)['name' => 'Retention ' . $level,
                'retentionperiod' => $period, 'lawfulbases' => 'gdpr_art_6_1_a']);
            $purpose->create();
            $category = new dp\category(0, (object)['name' => 'Category ' . $level]);
            $category->create();
            if ($level <= CONTEXT_USER) {
                dp\api::set_contextlevel((object)['purposeid' => $purpose->get('id'),
                    'categoryid' => $category->get('id'), 'contextlevel' => $level]);
            } else {
                [$key] = dp\data_registry::var_names_from_context(\context_helper::get_class_for_level($level));
                set_config($key, $purpose->get('id'), 'tool_dataprivacy');
            }
        }
        if ($partial) {
            $role = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
            $override = new dp\purpose_override(0, (object)['purposeid' => $purpose->get('id'),
                'roleid' => $role, 'retentionperiod' => 'PT1M']);
            $override->save();
        }
        $manager = new dp\expired_contexts_manager();
        $this->assertEquals([1, 0], $manager->flag_expired_contexts());
        $contextid = \context_course::instance($this->course->id)->id;
        $record = dp\expired_context::get_record(['contextid' => $contextid]);
        $this->assertNotFalse($record);
        $this->assertSame(!$partial, (bool)$record->is_fully_expired());
        dp\api::set_expired_context_status($record, dp\expired_context::STATUS_APPROVED);
        // Moodle uses a separate progress reporter when processing approved deletions.
        $manager->set_progress(new \null_progress_trace());
        $this->assertEquals([1, 0], $manager->process_approved_deletions());
        $record = dp\expired_context::get_record(['contextid' => $contextid]);
        $this->assertEquals(dp\expired_context::STATUS_CLEANED, $record->get('status'));
    }

    public static function retention_cases(): array {
        return [
            'Approved individual request' => [false],
            'Approved student role expiry' => [true],
        ];
    }

    #[DataProvider('retention_cases')]
    public function test_course_erasure_deletes_shared_goals_but_preserves_unrelated_topics(bool $expiry): void {
        global $DB;
        $other = $this->getDataGenerator()->create_course(['enddate' => time() + YEARSECS]);
        $this->enrol_users($other);
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $this->topic, 'courseid' => $other->id]);
        $independent = $this->goal($other, $this->topic($other), 'Separate topic');
        $this->assess($other, $independent, 3);
        $this->assess($this->course, $this->personal);
        $this->assess($other, $this->personal, 3);
        $this->assertCount(2, competence_grid::get_student_descriptors($other->id, $this->student->id));

        $this->setAdminUser();
        if ($expiry) {
            $this->expire(true);
        } else {
            set_config('enable_personal_descriptors', 0, 'exacomp');
            $context = \context_course::instance($this->course->id);
            privacy\provider::delete_data_for_user(new approved_contextlist($this->student, 'block_exacomp', [$context->id]));
        }

        // Descriptor ownership follows the topic. Grades are stored separately per course.
        $this->assertFalse($DB->record_exists('block_exacompdescriptors', ['id' => $this->personal]));
        $this->assertFalse($DB->record_exists('block_exacompdescrtopic_mm', ['descrid' => $this->personal]));
        $this->assertSame([null, null], $this->grades($this->course, $this->personal));
        $this->assertSame([null, null], $this->grades($other, $this->personal));
        $remaining = competence_grid::get_student_descriptors($other->id, $this->student->id);
        $this->assertEquals([$independent], array_column($remaining, 'id'));
        $this->assertSame([1, 3], $this->grades($other, $independent));
        $this->assertTrue($DB->record_exists('block_exacompdescriptors', ['id' => $this->regular]));
    }

    public function test_bulk_erasure_removes_only_approved_students_goals_while_disabled(): void {
        global $DB;
        $peer = $this->another_student();
        $other = $this->goal($this->course, $this->topic, 'Peer goal', $peer);
        $this->assess($this->course, $other, 3, $peer);
        $this->assess($this->course, $this->personal);
        $this->setAdminUser();
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $context = \context_course::instance($this->course->id);
        privacy\provider::delete_data_for_users(new approved_userlist($context, 'block_exacomp', [$this->student->id]));

        $this->assertFalse($DB->record_exists('block_exacompdescriptors', ['id' => $this->personal]));
        $this->assertFalse($DB->record_exists('block_exacompdescrtopic_mm', ['descrid' => $this->personal]));
        $this->assertSame([null, null], $this->grades($this->course, $this->personal));
        $this->assertTrue($DB->record_exists('block_exacompdescriptors', ['id' => $other, 'studentid' => $peer->id]));
        $this->assertTrue($DB->record_exists('block_exacompdescrtopic_mm', ['descrid' => $other, 'topicid' => $this->topic]));
        $this->assertSame([1, 3], $this->grades($this->course, $other, $peer));
        $this->assertTrue($DB->record_exists('block_exacompdescriptors', ['id' => $this->regular]));
    }

    public function test_full_expiry_removes_unassessed_and_shared_goals_for_all_students_while_disabled(): void {
        global $DB;
        $othercourse = $this->getDataGenerator()->create_course(['enddate' => time() + YEARSECS]);
        $this->enrol_users($othercourse);
        $peer = $this->another_student();
        $this->getDataGenerator()->enrol_user($peer->id, $othercourse->id, 'student');
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $this->topic, 'courseid' => $othercourse->id]);

        // This student has no assessments in the expiring course. Discovery must also use ownership.
        $this->assertSame([null, null], $this->grades($this->course, $this->personal));
        $shared = $this->goal($this->course, $this->topic, 'Shared goal', $peer);
        $this->assess($this->course, $shared, 2, $peer);
        $this->assess($othercourse, $shared, 3, $peer);
        $independent = $this->goal($othercourse, $this->topic($othercourse), 'Other topic', $peer);
        $this->assess($othercourse, $independent, 2, $peer);
        $this->assess($othercourse, $this->regular, 3);

        $this->setAdminUser();
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->expire(false);
        foreach ([$this->personal, $shared] as $id) {
            $this->assertFalse($DB->record_exists('block_exacompdescriptors', ['id' => $id]));
            $this->assertFalse($DB->record_exists('block_exacompdescrtopic_mm', ['descrid' => $id]));
            $this->assertFalse($DB->record_exists('block_exacompcompuser',
                ['compid' => $id, 'comptype' => BLOCK_EXACOMP_TYPE_DESCRIPTOR]));
        }
        $this->assertTrue($DB->record_exists('block_exacompdescriptors', ['id' => $independent, 'studentid' => $peer->id]));
        $this->assertSame([1, 2], $this->grades($othercourse, $independent, $peer));
        $this->assertSame([1, 3], $this->grades($othercourse, $this->regular));
    }
}
