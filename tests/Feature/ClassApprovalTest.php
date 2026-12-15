<?php

namespace Tests\Feature;

use App\Helpers\Qs;
use App\Models\Exam;
use App\Support\Assessment;
use App\Support\MarkApprovals;
use App\Support\SchoolConfig;
use App\Support\TeacherScope;
use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Marks are submitted by the class teacher and approved by the HOD for the whole class; one student can be returned. */
class ClassApprovalTest extends TestCase
{
    private $t;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        SchoolConfig::flush();
        SchoolConfig::set('features', ['hod_marks_approval', 'departments_by_class_type', 'subject_teachers_per_section', 'multiple_class_teachers']);
        $year = Qs::getCurrentSession();
        $base = User::where('user_type', 'teacher')->first();
        $mk = function ($n) use ($base) {
            $u = $base->replicate();
            $u->fill(['name' => "Approval $n", 'email' => "approval-$n@example.test", 'username' => "approval-$n"]);
            $u->code = "APPR$n";
            $u->save();
            return $u;
        };
        $type = DB::table('class_types')->insertGetId(['name' => 'Approval type', 'code' => 'AT']);
        $class = DB::table('my_classes')->insertGetId(['name' => 'Approval class', 'class_type_id' => $type]);
        $t = ['year' => $year, 'class' => $class, 'lead' => $mk('lead'), 'maths' => $mk('maths'), 'english' => $mk('english'), 'hod' => $mk('hod')];
        foreach (['a', 'b'] as $s) $t[$s] = DB::table('sections')->insertGetId(['name' => "Approval $s", 'my_class_id' => $class, 'active' => 0, 'teacher_id' => $s === 'a' ? $t['lead']->id : null]);
        DB::table('departments')->insert(['name' => 'Approval dept', 'hod_id' => $t['hod']->id, 'class_type_ids' => json_encode([$type])]);
        // Maths: its own teacher in section A, the whole-class teacher (English) everywhere else. English: whole class.
        $t['s1'] = DB::table('subjects')->insertGetId(['name' => 'Maths', 'slug' => 'M', 'my_class_id' => $class, 'teacher_id' => $t['english']->id]);
        $t['s2'] = DB::table('subjects')->insertGetId(['name' => 'English', 'slug' => 'E', 'my_class_id' => $class, 'teacher_id' => $t['english']->id]);
        DB::table('subject_teachers')->insert(['subject_id' => $t['s1'], 'section_id' => $t['a'], 'user_id' => $t['maths']->id]);
        $t['exam'] = Exam::firstOrCreate(['term' => 1, 'year' => $year], ['name' => 'Approval exam']);
        $sr = DB::table('student_records')->first();
        foreach ([0, 1] as $i) {
            $u = $mk("pupil$i");
            $u->update(['user_type' => 'student']);
            $row = (array) $sr;
            unset($row['id']);
            DB::table('student_records')->insert(array_merge($row, ['user_id' => $u->id, 'my_class_id' => $class, 'section_id' => $t['a'], 'session' => $year, 'grad' => 0, 'status' => 'active', 'adm_no' => "APPR-$i"]));
            $t['p'][$i] = $u->id;
        }
        $this->t = $t;
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        SchoolConfig::flush();
        parent::tearDown();
    }

    private function enter(User $by, int $subject, array $scores, bool $ok = true): void
    {
        $t = $this->t;
        $this->actingAs($by);
        $this->post(route('marks.selector'), ['exam_id' => $t['exam']->id, 'my_class_id' => $t['class'], 'section_id' => $t['a'], 'subject_id' => $subject]);
        $in = [];
        foreach ($scores as $i => $v) {
            $id = DB::table('marks')->where(['student_id' => $t['p'][$i], 'subject_id' => $subject, 'exam_id' => $t['exam']->id])->value('id');
            foreach (Assessment::scheme()['parts'] as $b) $in[$b['key'].'_'.$id] = $v;
        }
        $this->put(route('marks.update', [$t['exam']->id, $t['class'], $t['a'], $subject]), $in)->assertJson(['ok' => $ok]);
    }

    private function step(User $by, string $action, bool $ok = true, array $more = []): void
    {
        $t = $this->t;
        $this->actingAs($by)->post(route('marks.approval', [$t['exam']->id, $t['class'], $t['a']]), ['action' => $action] + $more)->assertJson(['ok' => $ok]);
    }

    private function exm(int $subject, int $i)
    {
        $v = DB::table('marks')->where(['student_id' => $this->t['p'][$i], 'subject_id' => $subject, 'exam_id' => $this->t['exam']->id])->value('exm');
        return $v === null ? null : (int) $v;
    }

    private function waits(): bool
    {
        return MarkApprovals::unapproved($this->t['exam']->id, $this->t['class'], $this->t['a'], $this->t['year']);
    }

    public function testTeachersOnlyMarkWhatTheyTeach()
    {
        $t = $this->t;
        Auth::login($t['english']);
        $this->assertFalse(TeacherScope::canMark($t['class'], $t['a'], $t['s1']));   // section A's Maths has its own teacher
        $this->assertTrue(TeacherScope::canMark($t['class'], $t['b'], $t['s1']));
        $this->assertTrue(TeacherScope::canMark($t['class'], $t['a'], $t['s2']));
        Auth::login($t['maths']);
        $this->assertTrue(TeacherScope::canMark($t['class'], $t['a'], $t['s1']));
        $this->assertFalse(TeacherScope::canMark($t['class'], $t['b'], $t['s1']));
        $this->assertFalse(TeacherScope::canMark($t['class'], $t['a'], $t['s2']));
        Auth::login($t['lead']);   // the class teacher teaches neither
        $this->assertFalse(TeacherScope::canMark($t['class'], $t['a'], $t['s1']));
    }

    public function testClassIsSubmittedReturnedCorrectedAndApproved()
    {
        $t = $this->t;
        $this->step($t['lead'], 'submit', false);               // nothing entered yet
        $this->enter($t['maths'], $t['s1'], [5, 6]);
        $missing = MarkApprovals::missing($t['exam']->id, $t['class'], $t['a'], $t['year']);
        $this->assertSame(['English'], array_column($missing, 'subject'));
        $this->assertTrue($missing[0]['none']);
        $this->enter($t['english'], $t['s2'], [7, 8]);
        $this->assertSame([], MarkApprovals::missing($t['exam']->id, $t['class'], $t['a'], $t['year']));

        $this->step($t['maths'], 'submit', false);              // a subject teacher cannot submit the class
        $this->step($t['hod'], 'approve', false);               // not submitted yet
        $this->step($t['lead'], 'submit');
        $this->enter($t['maths'], $t['s1'], [1, 1], false);     // locked
        $this->assertSame([5, 6], [$this->exm($t['s1'], 0), $this->exm($t['s1'], 1)]);
        $this->step($t['lead'], 'approve', false);              // the class teacher cannot approve

        // One student goes back: only that student's marks open, in every subject.
        $this->step($t['hod'], 'return', false, ['student_id' => $t['p'][0]]);   // needs a reason
        $this->step($t['hod'], 'return', true, ['student_id' => $t['p'][0], 'note' => 'Check Maths']);
        $this->enter($t['maths'], $t['s1'], [9, 1]);
        $this->assertSame([9, 6], [$this->exm($t['s1'], 0), $this->exm($t['s1'], 1)]);
        $this->assertSame(1, (int) DB::table('marks')->where(['student_id' => $t['p'][0], 'subject_id' => $t['s1']])->value('sub_pos'));
        $this->assertTrue($this->waits());
        $this->step($t['lead'], 'submit');
        $this->step($t['hod'], 'approve');
        $this->assertFalse($this->waits());
        $this->enter($t['maths'], $t['s1'], [2, 2], false);

        // Approved, then reopened for a student: the reports wait again.
        $this->step($t['hod'], 'return', true, ['student_id' => $t['p'][1], 'note' => 'Wrong score']);
        $this->assertTrue($this->waits());
        $this->assertCount(6 - 1, (array) MarkApprovals::classSheet($t['exam']->id, $t['class'], $t['a'], $t['year'])->history);
    }

    public function testWithdrawOpensTheWholeClass()
    {
        $t = $this->t;
        $this->enter($t['maths'], $t['s1'], [5, 6]);
        $this->step($t['lead'], 'submit');
        $this->step($t['lead'], 'withdraw');
        $this->enter($t['maths'], $t['s1'], [4, 3]);
        $this->assertSame([4, 3], [$this->exm($t['s1'], 0), $this->exm($t['s1'], 1)]);
        $this->step($t['hod'], 'approve', false);
    }

    /** Subjects approved one by one before: complete marks stay locked, a student with a missing score stays open. */
    public function testEarlierSubjectApprovalsAreKept()
    {
        $t = $this->t;
        $this->enter($t['maths'], $t['s1'], [5, 6]);
        $where = ['student_id' => $t['p'][1], 'subject_id' => $t['s1'], 'exam_id' => $t['exam']->id];
        DB::table('marks')->where($where)->update(['exm' => null]);
        $sheet = ['exam_id' => $t['exam']->id, 'my_class_id' => $t['class'], 'section_id' => $t['a'], 'year' => $t['year'], 'status' => 'approved', 'reviewed_by' => $t['hod']->id, 'reviewed_at' => now(), 'history' => '[]'];
        DB::table('mark_approvals')->insert($sheet + ['subject_id' => $t['s1']]);
        $this->enter($t['maths'], $t['s1'], [1, 7]);
        $this->assertSame([5, 7], [$this->exm($t['s1'], 0), $this->exm($t['s1'], 1)]);

        // The HOD opens it again when a complete mark must change.
        $this->step($t['maths'], 'return', false, ['subject_id' => $t['s1'], 'note' => 'x']);
        $this->step($t['hod'], 'return', true, ['subject_id' => $t['s1'], 'note' => 'Wrong score']);
        $this->enter($t['maths'], $t['s1'], [2, 7]);
        $this->assertSame(2, $this->exm($t['s1'], 0));

        // Every subject approved and nothing missing: the class counts as approved.
        $this->enter($t['english'], $t['s2'], [7, 8]);
        DB::table('mark_approvals')->where('section_id', $t['a'])->update(['status' => 'approved']);
        $this->assertTrue($this->waits());
        DB::table('mark_approvals')->insert($sheet + ['subject_id' => $t['s2']]);
        MarkApprovals::adoptSubjectApprovals();
        $this->assertFalse($this->waits());
    }

    public function testPagesOpenForEachPerson()
    {
        $t = $this->t;
        $this->enter($t['maths'], $t['s1'], [5, 6]);
        $page = route('marks.tabulation', [$t['exam']->id, $t['class'], $t['a']]);
        $this->actingAs($t['lead'])->get($page)->assertOk()->assertSee('canSubmit');
        $this->actingAs($t['hod'])->get($page)->assertOk();
        $this->actingAs($t['maths'])->get($page)->assertRedirect();   // not their class
        foreach (['lead', 'hod'] as $who) $this->actingAs($t[$who])->get(route('marks.approvals', ['status' => 'all']))->assertOk()->assertSee('Approval class');
        $this->actingAs($t['hod'])->get(route('marks.manage', [$t['exam']->id, $t['class'], $t['a'], $t['s1']]))->assertOk();
    }

    public function test_the_department_made_for_the_level_comes_before_head_of_all_departments()
    {
        $t = $this->t;
        $type = (int) DB::table('my_classes')->where('id', $t['class'])->value('class_type_id');
        $own = DB::table('departments')->where('hod_id', $t['hod']->id)->value('id');
        DB::table('departments')->where('id', $own)->update(['id' => 99999]);   // listed after the head of all departments
        DB::table('departments')->insert(['id' => 99990, 'name' => 'Head of all', 'hod_id' => $t['lead']->id, 'class_type_ids' => json_encode([$type, 990, 991])]);

        $this->assertSame($t['hod']->id, (int) \App\Support\MarkApprovals::departmentFor((object) ['my_class_id' => $t['class']])->hod_id);
    }
}
