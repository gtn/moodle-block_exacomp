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
 * Tests for personal descriptor edits, submissions and material selection in Moodle.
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
final class personal_descriptor_forms_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors();
    }

    /** Run the real save controller. Stop at its final popup response before it calls exit. */
    private function save_popup(string $script, array $fields): void {
        global $CFG, $DB, $PAGE, $USER, $COURSE, $OUTPUT;
        require_once $CFG->dirroot . '/blocks/exacomp/renderer.php';
        $original = [$PAGE, $OUTPUT, $_POST, $_FILES, $_SERVER];
        $done = new \RuntimeException('Popup saved');
        $PAGE = new class extends \moodle_page {
            public $done;

            public function get_renderer($component, $subtype = null, $target = null) {
                if ($component !== 'block_exacomp') {
                    return parent::get_renderer($component, $subtype, $target);
                }
                // Initialise the renderer only after require_login() has set the page course.
                return new class($this, 'general') extends \block_exacomp_renderer {
                    public function header($context = null, $courseid = 0, $page_identifier = '', $tabtree = null) {
                        return '';
                    }

                    public function popup_close_and_reload() {
                        throw $this->page->done;
                    }
                };
            }
        };
        $PAGE->done = $done;
        $depth = ob_get_level();
        ob_start();
        try {
            $_SERVER['REQUEST_URI'] = '/blocks/exacomp/' . $script . '.php';
            $fields += ['courseid' => $this->course->id, 'sesskey' => sesskey()];
            if ($script === 'descriptor' && isset($fields['title'])) {
                // The controller declares its own form class after checking access.
                require_once $CFG->libdir . '/formslib.php';
                \moodleform::mock_submit($fields, [], 'post', 'block_exacomp_local_item_form');
            } else if ($script === 'competence_associations' || $script === 'descriptor') {
                $_POST = $fields;
            } else {
                require_once __DIR__ . '/../' . $script . '_form.php';
                $formclass = 'block_exacomp_' . $script . '_form';
                $formclass::mock_submit($fields);
            }
            require __DIR__ . '/../' . $script . '.php';
            $this->fail('Save did not reach the popup response');
        } catch (\RuntimeException $error) {
            if ($error !== $done) {
                throw $error;
            }
        } finally {
            while (ob_get_level() > $depth) {
                ob_end_clean();
            }
            [$PAGE, $OUTPUT, $_POST, $_FILES, $_SERVER] = $original;
        }
    }

    public function test_owner_can_edit_only_the_title_of_a_personal_descriptor(): void {
        global $DB;
        $where = ['id' => $this->personal];
        $before = $DB->get_record('block_exacompdescriptors', $where, '*', MUST_EXIST);
        $this->save_popup('descriptor', [
            'id' => $this->personal, 'title' => '  Updated goal  ', 'studentid' => $this->teacher->id,
            'creatorid' => $this->teacher->id, 'parentid' => $this->regular, 'niveauid' => 42,
        ]);
        $after = $DB->get_record('block_exacompdescriptors', $where, '*', MUST_EXIST);
        $before->title = 'Updated goal';
        $before->editor = fullname($this->student);
        $this->assertEquals($before, $after);
    }

    public function test_regular_descriptor_remains_editable_by_its_teacher_while_disabled(): void {
        global $DB;
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->setUser($this->teacher);
        $level = $DB->insert_record('block_exacompniveaus', ['title' => 'Intermediate']);
        $category = $DB->insert_record('block_exacompcategories', ['title' => 'Reading', 'sourceid' => 0]);
        $this->save_popup('descriptor', [
            'id' => $this->regular, 'title' => 'Revised regular', 'niveauid' => $level, 'categories' => [$category],
        ]);
        $row = $DB->get_record('block_exacompdescriptors', ['id' => $this->regular], '*', MUST_EXIST);
        $this->assertSame('Revised regular', $row->title);
        $this->assertEquals($level, $row->niveauid);
        $this->assertTrue($DB->record_exists('block_exacompdescrcat_mm', ['descrid' => $row->id, 'catid' => $category]));
        $this->assertEquals(0, $row->studentid);
    }

    public function test_student_cannot_edit_a_regular_descriptor(): void {
        global $DB;
        $this->expectException(\required_capability_exception::class);
        try {
            $this->save_popup('descriptor', ['id' => $this->regular, 'title' => 'Changed']);
        } finally {
            $this->assertSame('Regular', $DB->get_field('block_exacompdescriptors', 'title', ['id' => $this->regular]));
        }
    }

    public function test_personal_edit_denials_preserve_the_descriptor_and_links(): void {
        $tables = ['block_exacompdescriptors', 'block_exacompdescrtopic_mm'];
        $before = $this->snapshot($tables);
        // Each request stops at the ownership check before the controller declares its form class.
        foreach ([$this->another_student(), $this->teacher, $this->student] as $actor) {
            $owner = $actor->id == $this->student->id;
            set_config('enable_personal_descriptors', (int)!$owner, 'exacomp');
            $this->setUser($actor);
            try {
                $this->save_popup('descriptor', ['id' => $this->personal, 'title' => 'Changed']);
                $this->fail('Unauthorized edit by user ' . $actor->id);
            } catch (\block_exacomp_permission_exception $exception) {
                $this->assertSame($owner ? 'Personal descriptor modification is not available'
                    : 'Student descriptor of another student', $exception->errorcode);
            }
            $this->assertSame($before, $this->snapshot($tables));
        }
    }

    public function test_rejected_title_does_not_replace_the_original(): void {
        global $DB;
        $this->expectException(\invalid_parameter_exception::class);
        try {
            $this->save_popup('descriptor', ['id' => $this->personal, 'title' => str_repeat('x', 1334)]);
        } finally {
            $this->assertSame('Personal A', $DB->get_field('block_exacompdescriptors', 'title', ['id' => $this->personal]));
        }
    }

    public static function submission_paths(): array {
        return ['External service' => [false], 'Moodle submission form' => [true]];
    }

    #[Group('exacomp_personal_security')]
    #[DataProvider('submission_paths')]
    public function test_peer_submission_copies_only_regular_competencies(bool $form): void {
        global $DB;
        $this->show_course_topic();
        $example = $this->material();
        $peer = $this->another_student();
        $this->setUser($peer);
        $this->assertArrayHasKey($example, block_exacomp_get_examples_by_course($this->course->id));
        $this->assertFalse($DB->record_exists('block_exaportitem', ['userid' => $peer->id]));
        $fields = ['exampleid' => $example, 'url' => 'https://example.test/work'];
        if ($form) {
            $this->save_popup('example_submission', $fields + ['name' => 'Submission', 'intro' => 'Test', 'file' => 0]);
        } else {
            set_config('block_exaport_app_externaleportfolio', 0);
            $result = $this->service('block_exacomp_submit_example', $fields + [
                'courseid' => $this->course->id, 'studentvalue' => 1, 'effort' => 'Test', 'filename' => '',
                'fileitemid' => 0, 'studentcomment' => 'Submitted', 'title' => 'Submission', 'itemid' => 0,
            ]);
            $this->assertTrue($result['success']);
        }
        $item = $DB->get_record('block_exaportitem', ['userid' => $peer->id], '*', MUST_EXIST);
        $this->assertSame([1, 1], $this->links($example));
        $ids = $DB->get_fieldset_select('block_exacompcompactiv_mm', 'compid',
            'activityid = ? AND eportfolioitem = 1 AND comptype = ?', [$item->id, BLOCK_EXACOMP_TYPE_DESCRIPTOR]);
        $item->compids_array = array_map('intval', $ids);
        $picker = new \block_exaport\output\item_competences($item, true);
        $summary = json_encode($picker->export_summary_for_template(), JSON_THROW_ON_ERROR);
        $this->assertSame(['ids' => [$this->regular], 'private title' => false, 'regular title' => true],
            ['ids' => $item->compids_array, 'private title' => str_contains($summary, 'Personal A'),
                'regular title' => str_contains($summary, 'Regular')]);
    }

    public static function edit_paths(): array {
        return [
            'Association form' => ['competence_associations'],
            'Material form' => ['example_upload'],
        ];
    }

    #[Group('exacomp_personal_security')]
    #[DataProvider('edit_paths')]
    public function test_teacher_form_preserves_unavailable_material_link(string $script): void {
        $this->show_course_topic();
        // Use separate materials so a lost link in one save cannot change the other request.
        $examples = ['non-owner' => $this->material(), 'disabled' => $this->material()];
        $this->setUser($this->teacher);
        $results = [];
        foreach ($examples as $case => $example) {
            set_config('enable_personal_descriptors', (int)($case === 'non-owner'), 'exacomp');
            $this->edit_regular_selection($script, $example);
            $results[$case] = $this->links($example);
        }
        $this->assertSame(['non-owner' => [1, 1], 'disabled' => [1, 1]], $results);
    }

    private function edit_regular_selection(string $script, int $example): void {
        global $DB;
        $links = $DB->get_records('block_exacompdescrexamp_mm', ['exampid' => $example], '', 'descrid');
        $tree = block_exacomp_build_example_association_tree($this->course->id, $links, $example);
        $choices = $tree[$this->subject]->topics[$this->topic]->descriptors ?? [];
        $this->assertArrayHasKey($this->regular, $choices);
        $this->assertArrayNotHasKey($this->personal, $choices);
        $fields = ['exampleid' => $example, 'descriptor' => [$this->regular], 'action' => 'save', 'editmode' => 1];
        if ($script === 'example_upload') {
            $fields += ['descrid' => $this->regular, 'topicid' => $this->topic, 'title' => 'Edited',
                'description' => 'Revised', 'timeframe' => '10', 'isTeacherexample' => 1,
                'files' => file_get_unused_draft_itemid(), 'solution' => file_get_unused_draft_itemid(),
                'completefile' => file_get_unused_draft_itemid()];
        }
        $this->save_popup($script, $fields);
        if ($script === 'example_upload') {
            $this->assertSame('Edited', $DB->get_field('block_exacompexamples', 'title', ['id' => $example]));
        }
    }

    public function test_owner_cannot_delete_with_an_invalid_session_key(): void {
        $tables = ['block_exacompdescriptors', 'block_exacompdescrtopic_mm', 'block_exacompdescrvisibility'];
        $before = $this->snapshot($tables);
        try {
            $this->save_popup('descriptor', ['action' => 'delete', 'id' => $this->personal, 'sesskey' => 'invalid']);
            $this->fail('Deletion must require the current session key');
        } catch (\moodle_exception $exception) {
            $this->assertSame('invalidsesskey', $exception->errorcode);
        }
        $this->assertSame($before, $this->snapshot($tables));
    }

    #[Group('exacomp_personal_security')]
    public function test_ajax_creation_rejects_an_unrelated_topic_without_writing_rows(): void {
        $tables = ['block_exacompdescriptors', 'block_exacompdescrtopic_mm', 'block_exacompdescrvisibility'];
        $before = $this->snapshot($tables);
        $this->assert_foreign_topic_rejected();
        $this->assertSame($before, $this->snapshot($tables));
    }
}
