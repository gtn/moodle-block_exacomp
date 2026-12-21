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
 * Tests for personal descriptor visibility in grids, cross-subjects and reports.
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
final class personal_descriptor_visibility_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors();
    }

    /** Read actual descriptor rows rather than comparing generated SQL. */
    private function grid_ids(int $studentid = 0): array {
        $rows = block_exacomp_get_descriptors($this->course->id, true, include_childs: false, teacherstudentid: $studentid);
        return array_map('intval', array_column($rows, 'id'));
    }

    #[RunInSeparateProcess]
    public function test_grid_and_topic_cache_are_scoped_to_the_current_student(): void {
        $peer = $this->another_student();
        $other = $this->goal($this->course, $this->topic, 'Peer goal', $peer);
        $topic = topic::get($this->topic);
        // Keep the topic and the request alive across user changes to exercise the static cache.
        foreach ([[$this->student, $this->personal], [$peer, $other], [$this->student, $this->personal]] as [$user, $id]) {
            $this->setUser($user);
            $expected = [$this->regular, $id];
            $this->assertEqualsCanonicalizing($expected, $this->grid_ids());
            $layer = new db_layer_course($this->course->id);
            $this->assertEqualsCanonicalizing($expected, array_keys($layer->get_descriptor_records_for_topic($topic)));
        }

        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->assertSame([$this->regular], $this->grid_ids());
        $this->assertEquals([$this->regular], array_keys($layer->get_descriptor_records_for_topic($topic)));
        set_config('enable_personal_descriptors', 1, 'exacomp');
        $this->assertEqualsCanonicalizing([$this->regular, $this->personal], $this->grid_ids());
    }

    public function test_teacher_grid_includes_only_the_selected_enrolled_students_goals(): void {
        $peer = $this->another_student();
        $other = $this->goal($this->course, $this->topic, 'Peer goal', $peer);
        $this->setUser($this->teacher);
        $this->assertSame([$this->regular], $this->grid_ids());
        $this->assertEqualsCanonicalizing([$this->regular, $this->personal], $this->grid_ids($this->student->id));
        $this->assertEqualsCanonicalizing([$this->regular, $other], $this->grid_ids($peer->id));
        competence_grid::require_can_access_descriptor($this->personal);
        competence_grid::require_can_assess_descriptor($this->personal, $this->student->id);
        try {
            competence_grid::require_can_assess_descriptor($this->personal, $peer->id);
            $this->fail('A teacher must only assess a personal goal for its owner');
        } catch (\block_exacomp_permission_exception $exception) {
            $this->assertSame('Student descriptor of another student', $exception->errorcode);
        }

        $manual = enrol_get_plugin('manual');
        foreach (enrol_get_instances($this->course->id, true) as $instance) {
            if ($instance->enrol === 'manual') {
                $manual->unenrol_user($instance, $peer->id);
            }
        }
        $this->assertFalse(is_enrolled(\context_course::instance($this->course->id), $peer));
        $this->assertSame([$this->regular], $this->grid_ids($peer->id));
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->assertSame([$this->regular], $this->grid_ids($this->student->id));
    }

    public function test_assigned_trainer_can_read_but_cannot_modify_a_goal(): void {
        global $DB;
        $trainer = $this->getDataGenerator()->create_user();
        $DB->insert_record('block_exacompexternaltrainer', [
            'trainerid' => $trainer->id, 'studentid' => $this->student->id,
        ]);
        $this->setUser($trainer);
        competence_grid::require_can_access_descriptor($this->personal);
        $this->expectException(\block_exacomp_permission_exception::class);
        competence_grid::require_can_modify_descriptor($this->personal);
    }

    public function test_data_export_excludes_personal_descriptors_and_topic_references(): void {
        global $DB;
        $this->setAdminUser();
        data::prepare();
        // do_export() streams the ZIP and exits. Exercise its two XML builders directly.
        $descriptors = new \ReflectionMethod(data_exporter::class, 'export_descriptors');
        $topics = new \ReflectionMethod(data_exporter::class, 'export_topics');
        $subject = subject::get($this->subject);
        // A full export covers the whole site, including regular descriptors outside this course.
        $regularids = $DB->get_fieldset_select('block_exacompdescriptors', 'id', 'parentid = 0 AND studentid = 0');
        $this->assertContains($this->regular, array_map('intval', $regularids));
        $this->assertNotContains($this->personal, array_map('intval', $regularids));
        $previous = data_exporter::$filter_descriptors;
        try {
            foreach (['full' => null, 'filtered' => [$this->regular, $this->personal]] as $case => $filter) {
                data_exporter::$filter_descriptors = $filter;
                $xml = SimpleXMLElement::create('exacomp');
                $descriptors->invoke(null, $xml);
                $references = $topics->invoke(null, $subject);
                $ids = array_map('intval', $xml->xpath('/exacomp/descriptors/descriptor/@id'));
                $expected = $filter === null ? array_map('intval', $regularids) : [$this->regular];
                $this->assertEqualsCanonicalizing($expected, $ids, $case);
                $this->assertNotContains($this->personal, array_map('intval', $xml->xpath('//descriptor/@id')), $case);
                $titles = $xml->xpath("/exacomp/descriptors/descriptor[@id='$this->regular']/title");
                $this->assertSame(['Regular'], array_map('strval', $titles), $case);
                $this->assertSame($this->topic, (int)$references->topic['id'], $case);
                $links = $references->xpath('/topics/topic/descriptors/descriptorid/@id');
                $this->assertSame([$this->regular], array_map('intval', $links), $case);
            }
        } finally {
            data_exporter::$filter_descriptors = $previous;
        }
    }

    public function test_cross_subject_accepts_only_regular_descriptors(): void {
        global $DB;
        $this->setUser($this->teacher);
        // Global cross-subject drafts use course 0. PHPUnit course IDs exceed the legacy SMALLINT field.
        $id = block_exacomp_create_crosssub(0, 'Shared work', '', $this->teacher->id);
        block_exacomp_set_cross_subject_descriptor($id, $this->regular);
        $this->expectException(\block_exacomp_permission_exception::class);
        try {
            block_exacomp_set_cross_subject_descriptor($id, $this->personal);
        } finally {
            $this->assertEquals($this->regular, $DB->get_field(BLOCK_EXACOMP_DB_DESCCROSS, 'descrid',
                ['crosssubjid' => $id], MUST_EXIST));
        }
    }

    #[RunInSeparateProcess]
    public function test_personal_descriptors_do_not_shift_regular_numbering(): void {
        global $DB;
        set_config('usenumbering', 1, 'exacomp');
        $DB->set_field('block_exacompsubjects', 'titleshort', 'A', ['id' => $this->subject]);
        $DB->set_field('block_exacomptopics', 'numb', 1, ['id' => $this->topic]);
        $this->setUser($this->teacher);
        $last = descriptor::insertInCourse($this->course->id, ['topicid' => $this->topic, 'title' => 'Second']);
        $this->setUser($this->student);
        $topic = topic::get($this->topic);
        $topic->descriptors = (new db_layer_course($this->course->id))->get_descriptors_for_topic($topic);
        $this->assertSame('A.1.1', block_exacomp_get_descriptor_numbering($topic->descriptors[$this->regular]));
        $this->assertSame('', block_exacomp_get_descriptor_numbering($topic->descriptors[$this->personal]));
        $this->assertSame('A.1.2', block_exacomp_get_descriptor_numbering($topic->descriptors[$last->id]));
    }

    public function test_radar_counts_only_assessments_of_visible_descriptors(): void {
        $this->show_course_topic();
        set_config('assessment_points_negativ', 0, 'exacomp');
        $this->assess($this->course, $this->personal, 3);
        $this->setUser($this->student);
        block_exacomp_set_user_competence($this->student->id, $this->personal, BLOCK_EXACOMP_TYPE_DESCRIPTOR,
            $this->course->id, BLOCK_EXACOMP_ROLE_STUDENT, 3);
        // Only the personal descriptor is assessed. The regular one remains in the denominator.
        foreach ([1 => 50, 0 => 0] as $enabled => $percentage) {
            set_config('enable_personal_descriptors', $enabled, 'exacomp');
            $rows = block_exacomp_get_topics_for_radar_graph($this->course->id, $this->student->id, $this->subject);
            $this->assertArrayHasKey($this->topic, $rows);
            $this->assertEquals($percentage, $rows[$this->topic]->teacher);
            $this->assertEquals($percentage, $rows[$this->topic]->student);
        }
        $this->assertSame([3, 3], $this->grades($this->course, $this->personal));
    }
}
