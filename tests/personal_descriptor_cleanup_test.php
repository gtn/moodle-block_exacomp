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
 * Tests for descriptor association cleanup and global grading retention.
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
final class personal_descriptor_cleanup_test extends \advanced_testcase {
    use personal_descriptor_fixture;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->set_up_descriptors();
    }

    public static function cleanup_cases(): array {
        // Owner deletion has its own SQL. Maintenance and account deletion must work while disabled.
        return [
            'Owner deletion' => ['owner'],
            'Descriptor maintenance' => ['helper'],
            'Account deletion including authored materials' => ['api'],
        ];
    }

    private function counts(array $queries): array {
        global $DB;
        $counts = [];
        foreach ($queries as $name => [$table, $where]) {
            $counts[$name] = $DB->count_records($table, $where);
        }
        return $counts;
    }

    /** Grade the matching topic separately to catch deletion by numeric ID alone. */
    private function grade_global_subject(int $peerid, int $peergoal): void {
        $this->setUser($this->teacher);
        $this->with_global_subject(function() use ($peerid, $peergoal) {
            $type = BLOCK_EXACOMP_TYPE_DESCRIPTOR;
            $grades = [
                [$this->student->id, $this->personal, $type],
                [$peerid, $this->personal, BLOCK_EXACOMP_TYPE_TOPIC],
                [$peerid, $peergoal, $type],
                [$peerid, $this->regular, $type],
            ];
            foreach ($grades as [$owner, $id, $kind]) {
                $this->assertEquals(1, block_exacomp_set_user_competence($owner, $id, $kind, $this->course->id,
                    BLOCK_EXACOMP_ROLE_TEACHER, 1, null, $this->subject));
            }
        });
    }

    #[Group('exacomp_personal_cleanup')]
    #[DataProvider('cleanup_cases')]
    public function test_cleanup_deletes_only_target_associations_and_grades(string $path): void {
        global $DB;
        $cid = $this->course->id;
        $student = $this->student;
        $uid = $student->id;
        $id = $this->personal;
        $regular = $this->regular;
        $type = BLOCK_EXACOMP_TYPE_DESCRIPTOR;
        $topictype = BLOCK_EXACOMP_TYPE_TOPIC;
        $target = ['compid' => $id, 'comptype' => $type];
        $links = ['descrid' => $id];
        $queries = [
            'descriptor' => ['block_exacompdescriptors', ['id' => $id]],
            'topic' => ['block_exacompdescrtopic_mm', $links],
            'visibility' => ['block_exacompdescrvisibility', $links],
            'category' => ['block_exacompdescrcat_mm', $links],
            'examples' => ['block_exacompdescrexamp_mm', $links],
            'submission' => ['block_exacompitem_mm', ['exacomp_record_id' => $id, 'competence_type' => $type]],
            'portfolio association' => ['block_exacompcompactiv_mm', $target + ['eportfolioitem' => 1]],
            'global' => ['block_exacompglobalgradings', $target],
            'teacher' => ['block_exacompcompuser', $target + ['role' => BLOCK_EXACOMP_ROLE_TEACHER]],
            'self' => ['block_exacompcompuser', $target + ['role' => BLOCK_EXACOMP_ROLE_STUDENT]],
        ];
        $this->assertTrue($DB->record_exists('block_exacompdescriptors', ['id' => $id, 'studentid' => $uid]));
        $category = $this->service('block_exacomp_update_descriptor_category', [
            'courseid' => $cid, 'descriptorid' => $id, 'newcategory' => 'Practice category',
        ])['newCategory']['id'];
        $this->assertTrue($DB->record_exists('block_exacompdescrcat_mm', $links + ['catid' => $category]));
        $examples = [];
        foreach (['block_exacomp_create_or_update_example', 'diggrplus_create_or_update_example'] as $name) {
            $example = $this->create_material([$id], $name);
            $this->assertTrue($DB->record_exists('block_exacompdescrexamp_mm', $links + ['exampid' => $example]));
            $this->assertTrue($DB->record_exists(BLOCK_EXACOMP_DB_EXAMPLES, ['id' => $example, 'creatorid' => $uid]));
            $examples[] = $example;
        }
        $this->assertNotEquals($examples[0], $examples[1]);
        $item = $this->submission($id, $type);
        $this->assertTrue($DB->record_exists('block_exacompitem_mm', $queries['submission'][1] + ['itemid' => $item]));
        block_exacomp_set_user_competence($uid, $id, $type, $cid, BLOCK_EXACOMP_ROLE_STUDENT, 1);

        $other = $this->another_student();
        $peer = $this->goal($this->course, $this->topic, 'Peer goal', $other);
        $peermaterial = $this->create_material([$peer]);
        // A topic with the same numeric ID must keep its own submission and assessments.
        if ($this->topic != $id) {
            $DB->import_record('block_exacomptopics', ['id' => $id, 'title' => 'Matching topic',
                'subjid' => $this->subject, 'source' => 0]);
            $DB->insert_record('block_exacompcoutopi_mm', ['topicid' => $id, 'courseid' => $cid]);
        }
        $topicitem = $this->submission($id, $topictype);
        $this->grade_global_subject($other->id, $peer);
        $collision = ['compid' => $id, 'comptype' => $topictype, 'userid' => $other->id];
        $controls = [
            'peer' => ['block_exacompdescriptors', ['id' => $peer, 'studentid' => $other->id]],
            'regular' => ['block_exacompdescriptors', ['id' => $regular, 'studentid' => 0]],
            'peergrade' => ['block_exacompcompuser', ['compid' => $peer, 'comptype' => $type]],
            'regulargrade' => ['block_exacompcompuser', ['compid' => $regular, 'comptype' => $type]],
            'category' => [BLOCK_EXACOMP_DB_CATEGORIES, ['id' => $category]],
            'material1' => [BLOCK_EXACOMP_DB_EXAMPLES, ['id' => $examples[0]]],
            'material2' => [BLOCK_EXACOMP_DB_EXAMPLES, ['id' => $examples[1]]],
            'portfolio' => ['block_exaportitem', ['id' => $item, 'userid' => $uid]],
            'peermaterial' => [BLOCK_EXACOMP_DB_EXAMPLES, ['id' => $peermaterial, 'creatorid' => $other->id]],
            'peerlink' => ['block_exacompdescrexamp_mm', ['descrid' => $peer, 'exampid' => $peermaterial]],
            'topic association' => ['block_exacompcompactiv_mm', [
                'compid' => $id, 'comptype' => $topictype, 'activityid' => $topicitem, 'eportfolioitem' => 1,
            ]],
            'topicgrade' => ['block_exacompcompuser', $collision + ['role' => BLOCK_EXACOMP_ROLE_TEACHER]],
            'topicself' => ['block_exacompcompuser', $collision + ['role' => BLOCK_EXACOMP_ROLE_STUDENT]],
            'topicglobal' => ['block_exacompglobalgradings', $collision],
            'topicitem' => ['block_exacompitem_mm', ['exacomp_record_id' => $id,
                'competence_type' => $topictype, 'itemid' => $topicitem]],
        ];
        $enabled = $path === 'owner';
        set_config('enable_personal_descriptors', (int)$enabled, 'exacomp');
        $this->assertSame($enabled, (bool)get_config('exacomp', 'enable_personal_descriptors'));
        $initialcontrols = $this->counts($controls);
        $this->assertSame(array_fill_keys(array_keys($controls), 1), $initialcontrols);
        $expected = array_fill_keys(array_keys($queries), 1);
        $expected['examples'] = 2;
        $before = $this->counts($queries);
        $this->assertSame($expected, $before);
        $this->setAdminUser();
        switch ($path) {
            case 'owner':
                $this->setUser($student);
                block_exacomp_delete_personal_descriptor(descriptor::get($id, null, MUST_EXIST), $cid);
                break;
            case 'helper':
                competence_grid::delete_student_descriptors($uid);
                break;
            case 'api':
                api::delete_user_data($uid);
                break;
            default:
                $this->fail('Unknown cleanup path');
        }
        $after = $this->counts($queries);
        $kept = $this->counts($controls);
        $this->assertSame(array_fill_keys(array_keys($queries), 0), $after);
        $expectedcontrols = $initialcontrols;
        // Full account cleanup independently deletes examples authored by the departing user.
        if ($path === 'api') {
            $expectedcontrols['material1'] = $expectedcontrols['material2'] = 0;
        }
        $this->assertSame($expectedcontrols, $kept);
    }
}
