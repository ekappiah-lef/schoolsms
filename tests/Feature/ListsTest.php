<?php

namespace Tests\Feature;

use App\Support\Lists;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Dropdown lists: the school adds and removes what people pick from. */
class ListsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        \App\Support\SchoolConfig::flush();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        \App\Support\SchoolConfig::flush();
        parent::tearDown();
    }

    public function testAdminEditsASchoolList()
    {
        $admin = User::where('user_type', 'admin')->first();
        $this->actingAs($admin)->get(route('lists.index'))->assertOk();
        $this->actingAs($admin)->putJson(route('lists.save'), ['key' => 'expense_categories', 'items' => json_encode(['Salaries', 'Fuel', ' fuel ', ''])])->assertJson(['ok' => true]);
        $this->assertSame(['Salaries', 'Fuel'], Lists::get('expense_categories'));
        $this->actingAs(User::where('user_type', 'teacher')->first())->get(route('lists.index'))->assertRedirect();
    }

    public function testTypedValueIsKeptForNextTime()
    {
        Lists::set('break_names', ['Break']);
        Lists::add('break_names', 'Prep');
        Lists::add('break_names', 'prep');
        $this->assertSame(['Break', 'Prep'], Lists::get('break_names'));
    }

    public function testReportDesignListsAreSaved()
    {
        $admin = User::where('user_type', 'admin')->first();
        $type = DB::table('class_types')->value('id');
        $this->actingAs($admin)->putJson(route('lists.design'), ['design' => 't'.$type, 'field' => 'interest_options', 'items' => json_encode(['Singing', 'Reading'])])->assertJson(['ok' => true]);
        $this->actingAs($admin)->putJson(route('lists.design'), ['design' => 't'.$type, 'field' => 'remark_options', 'items' => json_encode([['label' => 'A', 'items' => ['Keep it up!']], ['label' => '', 'items' => []]])])->assertJson(['ok' => true]);
        $t = \App\Support\ReportTemplate::for($type);
        $this->assertSame(['Singing', 'Reading'], $t['interest_options']);
        $c = \App\Support\ReportTemplate::choices($t);
        $this->assertSame('Singing', $c['interests'][0]['items'][0]);
        $this->assertSame([['label' => 'A', 'items' => ['Keep it up!']]], $c['remarks']);
    }
}
