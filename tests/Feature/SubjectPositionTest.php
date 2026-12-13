<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Repositories\MarkRepo;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A subject position is within the student's own section, never across the whole grade. */
class SubjectPositionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function testPositionIsWithinTheSection()
    {
        $class = DB::table('my_classes')->value('id');
        $a = DB::table('sections')->insertGetId(['name' => 'Pos A', 'my_class_id' => $class, 'active' => 0]);
        $b = DB::table('sections')->insertGetId(['name' => 'Pos B', 'my_class_id' => $class, 'active' => 0]);
        $subject = DB::table('subjects')->where('my_class_id', $class)->value('id') ?: DB::table('subjects')->value('id');
        $exam = Exam::create(['name' => 'Pos exam', 'term' => 1, 'year' => '2090-2091']);
        $users = DB::table('users')->limit(6)->pluck('id')->all();
        $ids = [];
        // Section A: 90, 80, 80, 70 and one without a mark. Section B holds the highest mark of the grade.
        foreach ([[$a, 90], [$a, 80], [$a, 80], [$a, 70], [$a, null], [$b, 99]] as $i => [$section, $score]) {
            $ids[] = DB::table('marks')->insertGetId(['student_id' => $users[$i], 'exam_id' => $exam->id, 'my_class_id' => $class, 'section_id' => $section,
                'subject_id' => $subject, 'year' => '2090-2091', 'tex1' => $score, 'sub_pos' => 33]);
        }
        $expected = [1, 2, 2, 4, null, 1];

        foreach ($ids as $i => $id) {
            $m = DB::table('marks')->find($id);
            $this->assertSame($expected[$i], (new MarkRepo())->getSubPos($m->student_id, $exam, $class, $m->section_id, $subject, '2090-2091'));
        }

        $this->artisan('marks:positions', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(33, (int) DB::table('marks')->where('id', $ids[0])->value('sub_pos'));
        $this->artisan('marks:positions')->assertExitCode(0);
        foreach ($ids as $i => $id) {
            $pos = DB::table('marks')->where('id', $id)->value('sub_pos');
            $this->assertSame($expected[$i], $pos === null ? null : (int) $pos);
        }
    }

    /** Marks entered on the marks page, section by section, then corrected: positions stay right, in any term. */
    public function testEnteringMarksKeepsEverySectionRight()
    {
        $admin = \App\User::where('user_type', 'super_admin')->first();
        $year = \App\Helpers\Qs::getCurrentSession();
        $class = DB::table('my_classes')->value('id');
        $subject = DB::table('subjects')->insertGetId(['name' => 'Pos subject', 'slug' => 'POS', 'my_class_id' => $class, 'teacher_id' => $admin->id]);
        $users = DB::table('users')->limit(6)->pluck('id')->all();
        $boxes = \App\Support\Assessment::scheme()['parts'];

        foreach ([1, 2] as $term) {
            $exam = Exam::firstOrCreate(['term' => $term, 'year' => $year], ['name' => 'Pos exam '.$term]);
            $ids = $sections = [];
            foreach (['A', 'B'] as $k => $name) {
                $sections[$name] = DB::table('sections')->insertGetId(['name' => "Pos $name $term", 'my_class_id' => $class, 'active' => 0]);
                for ($i = 0; $i < 3; $i++) {
                    $row = ['student_id' => $users[$k * 3 + $i], 'exam_id' => $exam->id, 'my_class_id' => $class, 'section_id' => $sections[$name], 'year' => $year];
                    $ids[$name][] = DB::table('marks')->insertGetId($row + ['subject_id' => $subject]);
                    DB::table('exam_records')->insert($row);
                }
            }
            $enter = function ($name, array $scores) use ($admin, $exam, $class, $sections, $subject, $ids, $boxes) {
                $in = [];
                foreach ($scores as $i => $v) foreach ($boxes as $b) $in[$b['key'].'_'.$ids[$name][$i]] = $v;
                $this->actingAs($admin)->put(route('marks.update', [$exam->id, $class, $sections[$name], $subject]), $in)->assertOk();
            };
            $pos = function ($name) use ($ids) {
                return array_map(function ($id) { $p = DB::table('marks')->where('id', $id)->value('sub_pos'); return $p === null ? null : (int) $p; }, $ids[$name]);
            };

            $enter('A', [3, 2, 1]);
            $this->assertSame([1, 2, 3], $pos('A'));
            $enter('B', [9, 9, 8]);   // all above section A
            $this->assertSame([1, 1, 3], $pos('B'));
            $this->assertSame([1, 2, 3], $pos('A'));
            $enter('A', [3, 2, 5]);   // a corrected mark
            $this->assertSame([2, 3, 1], $pos('A'));
            $enter('A', [3, null, 5]); // a mark taken out
            $this->assertSame([2, null, 1], $pos('A'));
        }
    }
}
