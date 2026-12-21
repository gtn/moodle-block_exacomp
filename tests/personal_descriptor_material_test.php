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
 * Tests for material and quiz associations and portfolio visibility.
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
final class personal_descriptor_material_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors();
    }

    public static function descriptor_sources(): array {
        return [
            'Learning material' => ['example'],
            'Quiz activity' => ['quiz'],
        ];
    }

    #[DataProvider('descriptor_sources')]
    public function test_descriptor_list_respects_owner_and_setting(string $source): void {
        if ($source === 'example') {
            $params = ['exampleid' => $this->material()];
        } else {
            $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id]);
            $this->setUser($this->teacher);
            block_exacomp_set_compactivity($quiz->cmid, $this->regular, BLOCK_EXACOMP_TYPE_DESCRIPTOR);
            $this->setUser($this->student);
            block_exacomp_set_compactivity($quiz->cmid, $this->personal, BLOCK_EXACOMP_TYPE_DESCRIPTOR);
            $params = ['quizid' => $quiz->id];
        }
        $peer = $this->another_student();
        $both = [$this->regular, $this->personal];
        $cases = [
            [$this->student, true, $both],
            [$peer, true, [$this->regular]],
            [$this->student, false, [$this->regular]],
            [$this->student, true, $both],
        ];
        foreach ($cases as [$user, $enabled, $expected]) {
            $this->setUser($user);
            set_config('enable_personal_descriptors', (int)$enabled, 'exacomp');
            $rows = $this->service('block_exacomp_get_descriptors_for_' . $source, $params + [
                'courseid' => $this->course->id, 'userid' => $user->id,
            ]);
            $this->assertEqualsCanonicalizing($expected, array_column($rows, 'descriptorid'));
        }
    }

    public function test_owner_can_remove_a_personal_link_only_while_enabled(): void {
        $example = $this->material();
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->revise_material($example, 'block_exacomp_update_example');
        $this->assertSame([1, 1], $this->links($example));

        set_config('enable_personal_descriptors', 1, 'exacomp');
        $this->revise_material($example, 'block_exacomp_update_example', 'Removed my goal');
        $this->assertSame([0, 1], $this->links($example));
    }

    public function test_teacher_material_updates_preserve_student_owned_links(): void {
        $example = $this->material();
        $this->setUser($this->teacher);
        // The course-aware editor makes the teacher the material author. The goal still belongs to the student.
        $this->revise_material($example, 'block_exacomp_create_or_update_example', 'Teacher revision');
        $this->assertSame(1, $this->links($example)[0]);
        $this->revise_material($example, 'block_exacomp_update_example');
        $this->assertSame([1, 1], $this->links($example));
    }

    public function test_material_author_cannot_add_another_students_goal(): void {
        $foreign = $this->goal($this->course, $this->topic, 'Peer goal', $this->another_student());
        $example = $this->material();
        $tables = ['block_exacompexamples', 'block_exacompdescrexamp_mm'];
        $before = $this->snapshot($tables);
        $response = $this->dispatch('block_exacomp_update_example', [
            'exampleid' => $example, 'name' => 'Revision', 'description' => 'Changed',
            'externalurl' => 'https://example.test/material', 'comps' => $this->regular . ',' . $foreign,
            'filename' => '', 'fileitemid' => 0,
        ]);
        $this->assertTrue($response['error']);
        $this->assertSame('Student descriptor of another student', $response['exception']->errorcode);
        $this->assertSame($before, $this->snapshot($tables));
    }

    public static function create_or_update_services(): array {
        return [
            'Exacomp' => ['block_exacomp_create_or_update_example'],
            'Diggr+' => ['diggrplus_create_or_update_example'],
        ];
    }

    #[DataProvider('create_or_update_services')]
    public function test_create_or_update_preserves_unavailable_personal_link(string $editor): void {
        $example = $this->material();
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $this->revise_material($example, $editor);
        $this->assertSame(1, $this->links($example)[0]);
    }

    public function test_exaport_checks_ownership_even_for_already_assigned_descriptors(): void {
        $item = $this->submission($this->personal, BLOCK_EXACOMP_TYPE_DESCRIPTOR);
        api::require_can_access_descriptors_for_exaport([$this->personal], $item);
        $before = $this->snapshot(['block_exacompcompactiv_mm']);
        $this->setUser($this->another_student());
        $this->expectException(\block_exacomp_permission_exception::class);
        $this->expectExceptionMessage('Student descriptor of another student');
        try {
            api::require_can_access_descriptors_for_exaport([$this->personal], $item);
        } finally {
            $this->assertSame($before, $this->snapshot(['block_exacompcompactiv_mm']));
        }
    }

    public static function portfolio_cases(): array {
        return ['Direct assignment' => [true], 'Material assignment' => [false]];
    }

    #[Group('exacomp_personal_security')]
    #[DataProvider('portfolio_cases')]
    public function test_portfolio_respects_viewer_and_feature_setting(bool $direct): void {
        global $DB;
        $id = $direct ? $this->submission($this->personal, BLOCK_EXACOMP_TYPE_DESCRIPTOR)
            : $this->submission($this->material());
        $item = $DB->get_record('block_exaportitem', ['id' => $id, 'userid' => $this->student->id], '*', MUST_EXIST);
        $tables = ['block_exacompcompactiv_mm', 'block_exacompdescrexamp_mm', 'block_exacompitem_mm'];
        $before = $this->snapshot($tables);
        $read = static function() use ($item) {
            $rows = block_exaport_get_active_comps_for_item($item)['descriptors'];
            return array_map(fn($row) => $row->title, $rows);
        };
        // Read both restricted views before the enabled owner can populate a cache.
        $this->setUser($this->another_student());
        $peer = $read();
        $this->setUser($this->student);
        set_config('enable_personal_descriptors', 0, 'exacomp');
        $disabled = $read();
        set_config('enable_personal_descriptors', 1, 'exacomp');
        $this->assertSame($before, $this->snapshot($tables));
        $owner = $read();
        $this->assertSame('Personal A', $owner[$this->personal] ?? null);
        if (!$direct) {
            $this->assertSame('Regular', $owner[$this->regular] ?? null);
        }
        unset($owner[$this->personal]);
        $this->assertSame(['peer' => $owner, 'disabled' => $owner], ['peer' => $peer, 'disabled' => $disabled]);
    }
}
