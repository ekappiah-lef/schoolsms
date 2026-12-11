<?php

namespace Tests\Feature;

use App\Support\MarkApprovals;
use App\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** With teachers per section, a head may approve a subject's marks in the sections she does not teach. */
class MarkApprovalSectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        \App\Support\SchoolConfig::flush();
        \App\Support\SchoolConfig::set('features', ['hod_marks_approval']);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        \App\Support\SchoolConfig::flush();
        parent::tearDown();
    }

    public function testHeadApprovesOtherSectionsOfASubjectSheTeaches()
    {
        $head = User::where('user_type', 'teacher')->first();
        DB::table('users')->where('id', $head->id)->update(['user_type' => 'academic_head']);
        $other = User::where('user_type', 'teacher')->where('id', '!=', $head->id)->first();
        $subject = DB::table('subjects')->first();
        $sections = DB::table('sections')->limit(2)->pluck('id')->all();
        DB::table('subjects')->where('id', $subject->id)->update(['teacher_id' => null]);
        DB::table('subject_teachers')->where('subject_id', $subject->id)->delete();
        DB::table('subject_teachers')->insert([
            ['subject_id' => $subject->id, 'section_id' => $sections[0], 'user_id' => $head->id],
            ['subject_id' => $subject->id, 'section_id' => $sections[1], 'user_id' => $other->id],
        ]);

        Auth::login(User::find($head->id));
        $this->assertFalse(MarkApprovals::canReview($subject->id, $sections[0]));   // her own marks
        $this->assertTrue(MarkApprovals::canReview($subject->id, $sections[1]));    // another teacher's

        // With heads_approve_own_marks she approves her own too.
        \App\Support\SchoolConfig::set('features', ['hod_marks_approval', 'heads_approve_own_marks']);
        $this->assertTrue(MarkApprovals::canReview($subject->id, $sections[0]));
    }
}
