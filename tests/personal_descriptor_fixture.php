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
 * Shared course, enrolment and descriptor fixtures for the personal descriptor tests.
 *
 * @package    block_exacomp
 * @copyright  2026 GTN - Global Training Network GmbH <office@gtn-solutions.com>
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace block_exacomp;

use core_external\external_api;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once __DIR__ . '/../lib/lib.php';

trait personal_descriptor_fixture {
    private \stdClass $student;
    private \stdClass $teacher;
    private \stdClass $course;
    private int $subject;
    private int $topic;
    private int $personal;
    private int $regular;

    /** Start with one regular descriptor and one private goal, signed in as its owner. */
    private function set_up_descriptors(array $courseoptions = []): void {
        global $DB, $COURSE;
        $this->redirectMessages();
        $this->redirectEmails();
        $this->redirectEvents();
        set_config('enable_personal_descriptors', 1, 'exacomp');
        set_config('example_upload_global', 0, 'exacomp');
        set_config('assessment_comp_scheme', BLOCK_EXACOMP_ASSESSMENT_TYPE_POINTS, 'exacomp');
        set_config('assessment_points_limit', 3, 'exacomp');
        $gen = $this->getDataGenerator();

        $this->student = $gen->create_user();
        $this->teacher = $gen->create_user();
        $this->course = $gen->create_course($courseoptions);
        $this->enrol_users($this->course);
        $COURSE = $this->course;
        $this->subject = $DB->insert_record('block_exacompsubjects', [
            'title' => 'Test subject', 'sourceid' => 0, 'source' => 0, 'isglobal' => 0,
        ]);
        $this->topic = $this->topic($this->course);
        $this->setUser($this->teacher);
        $this->regular = descriptor::insertInCourse($this->course->id, ['topicid' => $this->topic, 'title' => 'Regular'])->id;
        $this->personal = $this->goal($this->course, $this->topic, 'Personal A');
    }

    private function enrol_users(\stdClass $course): void {
        $gen = $this->getDataGenerator();
        $gen->enrol_user($this->teacher->id, $course->id, 'editingteacher');
        $gen->enrol_user($this->student->id, $course->id, 'student');
        $this->assertTrue(is_enrolled(\context_course::instance($course->id), $this->student, 'block/exacomp:student', true));
    }

    private function another_student(): \stdClass {
        $gen = $this->getDataGenerator();
        $student = $gen->create_user();
        $gen->enrol_user($student->id, $this->course->id, 'student');
        return $student;
    }

    private function topic(\stdClass $course): int {
        global $DB;
        $id = $DB->insert_record('block_exacomptopics', ['title' => 'Topic ' . $course->id,
            'subjid' => $this->subject, 'source' => 0]);
        $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $id, 'courseid' => $course->id]);
        return $id;
    }

    private function goal(\stdClass $course, int $topic, string $title, ?\stdClass $owner = null): int {
        global $COURSE;
        $COURSE = $course;
        $this->setUser($owner ?? $this->student);
        return competence_grid::add_student_descriptor($course->id, $topic, $title)->id;
    }

    private function assess(\stdClass $course, int $id, int $grade = 2, ?\stdClass $owner = null): void {
        global $COURSE;
        $COURSE = $course;
        $owner ??= $this->student;
        foreach ([[BLOCK_EXACOMP_ROLE_STUDENT, $owner, 1], [BLOCK_EXACOMP_ROLE_TEACHER, $this->teacher, $grade]] as
                [$role, $actor, $value]) {
            $this->setUser($actor);
            block_exacomp_set_user_competence($owner->id, $id, BLOCK_EXACOMP_TYPE_DESCRIPTOR, $course->id,
                $role, $value, null, $this->subject);
        }
        $this->assertSame([1, $grade], $this->grades($course, $id, $owner));
    }

    /** Return the self grade and teacher grade in that order. Zero is a real grade. */
    private function grades(\stdClass $course, int $id, ?\stdClass $owner = null): array {
        global $DB;
        $owner ??= $this->student;
        $values = [];
        foreach ([BLOCK_EXACOMP_ROLE_STUDENT, BLOCK_EXACOMP_ROLE_TEACHER] as $role) {
            $value = $DB->get_field('block_exacompcompuser', 'value', ['courseid' => $course->id,
                'userid' => $owner->id, 'comptype' => BLOCK_EXACOMP_TYPE_DESCRIPTOR, 'compid' => $id, 'role' => $role],
                IGNORE_MISSING);
            $values[] = $value === false || $value === null ? null : (int)$value;
        }
        return $values;
    }

    /** Use the installed service definition and a valid session, without a network request. */
    private function dispatch(string $function, array $params): array {
        global $CFG, $DB;
        require_once $CFG->dirroot . '/blocks/exaport/lib/lib.php';
        $service = $DB->get_record('external_services', ['shortname' => 'exacompservices', 'enabled' => 1], '*', MUST_EXIST);
        $this->assertTrue($DB->record_exists('external_services_functions',
            ['externalserviceid' => $service->id, 'functionname' => $function]), $function);
        $post = $_POST;
        try {
            $_POST = ['courseid' => $params['courseid'] ?? $this->course->id, 'sesskey' => sesskey()];
            return external_api::call_external_function($function, $params);
        } finally {
            $_POST = $post;
        }
    }

    private function service(string $function, array $params): array {
        $response = $this->dispatch($function, $params);
        $this->assertFalse($response['error'], $function . ' ' . ($response['exception']->message ?? ''));
        return (array)$response['data'];
    }

    private function links(int $example): array {
        global $DB;
        return array_map(fn($id) => $DB->count_records('block_exacompdescrexamp_mm', [
            'exampid' => $example, 'descrid' => $id,
        ]), [$this->personal, $this->regular]);
    }

    private function create_material(array $ids, string $service = 'block_exacomp_create_or_update_example'): int {
        $example = $this->service($service, [
            'courseid' => $this->course->id, 'name' => 'Practice material', 'description' => 'Sample',
            'comps' => implode(',', $ids), 'newtaxonomy' => 'Practice',
        ])['exampleid'];
        return (int)$example;
    }

    private function revise_material(int $example, string $editor, string $name = 'Revised'): void {
        global $DB;
        $params = ['exampleid' => $example, 'name' => $name, 'description' => 'Edited',
            'externalurl' => 'https://example.test/material', 'comps' => (string)$this->regular];
        if ($editor === 'block_exacomp_update_example') {
            $params['filename'] = '';
            $params['fileitemid'] = 0;
        } else {
            $params += ['courseid' => $this->course->id, 'newtaxonomy' => 'Revision'];
        }
        $this->service($editor, $params);
        $title = $DB->get_field('block_exacompexamples', 'title', ['id' => $example], MUST_EXIST);
        $this->assertSame($name, $title);
    }

    private function material(): int {
        $this->setUser($this->student);
        $example = $this->create_material([$this->personal, $this->regular]);
        $this->assertSame([1, 1], $this->links($example));
        return $example;
    }

    private function submission(int $id, int $type = BLOCK_EXACOMP_TYPE_EXAMPLE): int {
        $result = $this->service('diggrplus_submit_item', [
            'courseid' => $this->course->id, 'compid' => $id, 'comptype' => $type,
            'itemid' => 0, 'url' => 'https://example.test/work', 'filenames' => '', 'fileitemids' => '',
            'studentcomment' => 'Test', 'submit' => 1, 'itemtitle' => 'Submission', 'removefiles' => '',
            'solutiondescription' => 'Sample',
        ]);
        $this->assertTrue($result['success']);
        return $result['itemid'];
    }

    /** Refuse invalid access without committing a partial assessment, item change or comment. */
    private function assert_grading_denied(string $function, array $params, ?string $code = null): void {
        $tables = ['block_exacompcompuser', 'block_exacompitem_mm', 'block_exacompexameval', 'block_exaportitemcomm'];
        $before = $this->snapshot($tables);
        $response = $this->dispatch($function, $params);
        $after = $this->snapshot($tables);
        $this->assertSame(['denied' => true] + $before, ['denied' => $response['error']] + $after);
        // Distinguish a permission denial from a broken fixture or a parameter validation error.
        $this->assertContains($response['exception']->errorcode, $code === null
            ? ['nopermissions', 'Not allowed', 'User is no teacher', 'No course descriptor'] : [$code]);
    }

    /** Submit an unauthorized topic through the same controller for permission and batch integrity checks. */
    private function assert_foreign_topic_rejected(bool $includevalid = false): void {
        global $CFG, $DB, $PAGE, $USER, $COURSE, $OUTPUT;
        $other = $this->getDataGenerator()->create_course();
        $this->enrol_users($other);
        $foreign = $this->topic($other);
        $this->setUser($this->student);
        $entry = ['parentid' => 0, 'niveauid' => 0];
        $entries = [];
        if ($includevalid) {
            $entries[] = $entry + ['topicid' => $this->topic, 'title' => 'In course'];
        }
        $entries[] = $entry + ['topicid' => $foreign, 'title' => 'Other course'];
        $post = $_POST;
        try {
            $_POST = ['courseid' => $this->course->id, 'action' => 'multi', 'sesskey' => sesskey(),
                'data' => json_encode(['new_descriptors' => $entries], JSON_THROW_ON_ERROR)];
            require __DIR__ . '/../ajax.php';
            $this->fail('A topic outside this course must be rejected');
        } catch (\block_exacomp_permission_exception $exception) {
            $this->assertSame('No course topic', $exception->errorcode);
        } finally {
            $_POST = $post;
        }
        $this->assertFalse($DB->record_exists('block_exacompdescrtopic_mm', ['topicid' => $foreign]));
    }

    /** The production global grading query joins a literal mdl_user. Never read a non-test table. */
    private function with_global_subject(callable $grade): void {
        global $DB;
        if ($DB->get_dbfamily() !== 'mysql') {
            $this->markTestSkipped('Global grading uses MySQL-specific SQL.');
        }
        $DB->set_field('block_exacompsubjects', 'isglobal', 1, ['id' => $this->subject]);
        set_config('assessment_topic_scheme', BLOCK_EXACOMP_ASSESSMENT_TYPE_POINTS, 'exacomp');
        $DB->execute('CREATE TEMPORARY TABLE mdl_user AS SELECT id, firstname, lastname FROM {user} WHERE id = ?',
            [$this->teacher->id]);
        try {
            $grade();
        } finally {
            $DB->execute('DROP TEMPORARY TABLE mdl_user');
        }
    }

    /** Compare persisted rows, including reviewer IDs and previous comments, even on a reported error. */
    private function snapshot(array $tables): array {
        global $DB;
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = array_map(fn($row) => (array)$row, $DB->get_records($table, null, 'id'));
        }
        return $rows;
    }

    /** Make the regular topic available to course users and the submission notification renderer. */
    private function show_course_topic(): void {
        $this->setUser($this->teacher);
        block_exacomp_set_topic_visibility($this->topic, $this->course->id, 1, 0);
        set_config('show_teacherdescriptors_global', 1, 'exacomp');
    }
}
