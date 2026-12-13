<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Support\Positions;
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

    /** Three pupils in a section with marks 90, 80, 70 in one exam; the pupil with 90 is a real student record. */
    protected function ranked(int $term): array
    {
        $year = \App\Helpers\Qs::getCurrentSession();
        $sr = \App\Models\StudentRecord::where('grad', 0)->with('user')->first();
        [$from, $to] = DB::table('my_classes')->limit(2)->pluck('id')->all();
        $exam = Exam::firstOrCreate(['term' => $term, 'year' => $year], ['name' => 'Move exam']);
        DB::table('marks')->where('student_id', $sr->user_id)->delete();
        DB::table('exam_records')->where('student_id', $sr->user_id)->delete();
        $sec = function ($n, $c) use ($term) { return DB::table('sections')->insertGetId(['name' => $n.' '.$term, 'my_class_id' => $c, 'active' => 0]); };
        $t = ['sr' => $sr, 'exam' => $exam, 'year' => $year, 'from' => $from, 'to' => $to,
            'a' => $sec('Move A', $from), 'b' => $sec('Move B', $from), 'other' => $sec('Move other', $to),
            'subject' => DB::table('subjects')->insertGetId(['name' => 'Move subject '.$term, 'slug' => 'MV', 'my_class_id' => $from, 'teacher_id' => DB::table('users')->value('id')])];
        DB::table('student_records')->where('id', $sr->id)->update(['my_class_id' => $from, 'section_id' => $t['a'], 'session' => $year]);
        $others = DB::table('users')->where('id', '!=', $sr->user_id)->limit(2)->pluck('id')->all();
        $t['pupils'] = array_merge([$sr->user_id], $others);
        foreach ($t['pupils'] as $i => $u) {
            $row = ['student_id' => $u, 'exam_id' => $exam->id, 'my_class_id' => $from, 'section_id' => $t['a'], 'year' => $year];
            DB::table('marks')->insert($row + ['subject_id' => $t['subject'], 'tex'.$term => 90 - $i * 10]);
            DB::table('exam_records')->insert($row + ['t_comment' => 'Kept']);
        }
        Positions::section($exam, $from, $t['a'], $year);
        $this->assertSame([1, 2, 3], $this->positions($t));

        return $t;
    }

    protected function positions(array $t): array
    {
        return array_map(function ($u) use ($t) {
            return (int) DB::table('marks')->where(['student_id' => $u, 'exam_id' => $t['exam']->id, 'subject_id' => $t['subject']])->value('sub_pos');
        }, $t['pupils']);
    }

    /** Move the pupil on the student edit page, as staff do. */
    protected function move(array $t, int $class, int $section): void
    {
        $this->actingAs(\App\User::where('user_type', 'super_admin')->first())->withoutExceptionHandling()
            ->put(route('students.update', \App\Helpers\Qs::hash($t['sr']->id)), [
                'name' => 'Moved Pupil', 'gender' => 'Male', 'address' => 'Some address', 'my_class_id' => $class, 'section_id' => $section,
                'state_id' => DB::table('states')->value('id'), 'nal_id' => DB::table('nationalities')->value('id'), 'my_parent_id' => $t['sr']->my_parent_id ? \App\Helpers\Qs::hash($t['sr']->my_parent_id) : null,
            ])->assertOk();
        $this->assertSame($section, (int) DB::table('student_records')->where('id', $t['sr']->id)->value('section_id'));
    }

    public function testMovingToAnotherSectionTakesTheResultAlongAndRanksBoth()
    {
        $t = $this->ranked(3);
        $this->move($t, $t['from'], $t['b']);
        $this->assertSame([1, 1, 2], $this->positions($t));
        $this->assertSame($t['b'], (int) DB::table('marks')->where('student_id', $t['sr']->user_id)->value('section_id'));
        $this->assertSame('Kept', DB::table('exam_records')->where(['student_id' => $t['sr']->user_id, 'section_id' => $t['b']])->value('t_comment'));
        $this->move($t, $t['from'], $t['a']);
        $this->assertSame([1, 2, 3], $this->positions($t));
    }

    public function testMovingToAnotherClassDeletesNoResult()
    {
        foreach ([1, 3] as $term) {
            $t = $this->ranked($term);
            $before = DB::table('marks')->where('student_id', $t['sr']->user_id)->get(['id', 'tex1', 'tex3', 'my_class_id'])->toArray();
            $this->move($t, $t['to'], $t['other']);
            $this->assertEquals($before, DB::table('marks')->where('student_id', $t['sr']->user_id)->get(['id', 'tex1', 'tex3', 'my_class_id'])->toArray());
            $this->assertSame('Kept', DB::table('exam_records')->where('student_id', $t['sr']->user_id)->value('t_comment'));

            // Marks are opened for the same exam in the new class: the old class is ranked without the pupil at once.
            $new = DB::table('subjects')->insertGetId(['name' => 'New subject '.$term, 'slug' => 'NW', 'my_class_id' => $t['to'], 'teacher_id' => DB::table('users')->value('id')]);
            $this->post(route('marks.selector'), ['exam_id' => $t['exam']->id, 'my_class_id' => $t['to'], 'section_id' => $t['other'], 'subject_id' => $new])
                ->assertRedirect(route('marks.manage', [$t['exam']->id, $t['to'], $t['other'], $new]));
            $this->assertSame([1, 1, 2], $this->positions($t));
            $this->assertTrue(DB::table('marks')->where(['student_id' => $t['sr']->user_id, 'my_class_id' => $t['from']])->exists());
            $this->get(route('marks.show', [\App\Helpers\Qs::hash($t['sr']->user_id), $t['year']]))->assertOk();
            $this->artisan('marks:positions')->assertExitCode(0);
            $this->assertSame([1, 1, 2], $this->positions($t));
        }
    }

    public function testNothingWithResultsCanBeDeleted()
    {
        $t = $this->ranked(1);
        $this->actingAs(\App\User::where('user_type', 'super_admin')->first());
        $this->delete(route('subjects.destroy', $t['subject']));
        $this->delete(route('sections.destroy', $t['a']));
        $this->delete(route('classes.destroy', $t['from']));
        $this->delete(route('exams.destroy', $t['exam']->id));
        $this->delete(route('users.destroy', \App\Helpers\Qs::hash($t['sr']->user_id)));
        $this->assertSame([1, 2, 3], $this->positions($t));
        $this->assertTrue(DB::table('users')->where('id', $t['sr']->user_id)->exists());
        // With nothing recorded, deleting still works.
        $empty = DB::table('subjects')->insertGetId(['name' => 'Empty subject', 'slug' => 'EM', 'my_class_id' => $t['from'], 'teacher_id' => DB::table('users')->value('id')]);
        $this->delete(route('subjects.destroy', $empty));
        $this->assertFalse(DB::table('subjects')->where('id', $empty)->exists());
    }
}
