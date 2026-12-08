<?php

namespace Tests\Feature;

use App\Support\Signature;
use App\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Staff signatures: uploaded from a photo on paper, printed on report signature lines. */
class SignatureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!function_exists('imagecreatetruecolor')) $this->markTestSkipped('GD is not installed.');
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    /** A "photo" of a signature: blue strokes on greyish paper with a shadow and a speck of dirt. */
    protected function photo(): UploadedFile
    {
        $im = imagecreatetruecolor(800, 600);
        for ($x = 0; $x < 800; $x++) {
            $g = 225 - (int) ($x / 20);   // light falling off across the page
            imageline($im, $x, 0, $x, 599, imagecolorallocate($im, $g, $g, $g - 5));
        }
        imagesetthickness($im, 4);
        $ink = imagecolorallocate($im, 40, 40, 160);
        imageline($im, 250, 320, 520, 260, $ink);
        imagearc($im, 330, 290, 120, 80, 0, 360, $ink);
        imagefilledellipse($im, 40, 40, 5, 5, imagecolorallocate($im, 60, 60, 60));
        $path = tempnam(sys_get_temp_dir(), 'sig').'.jpg';
        imagejpeg($im, $path, 90);

        return new UploadedFile($path, 'signature.jpg', 'image/jpeg', null, true);
    }

    public function testUploadKeepsTheInkOnly()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        $teacher = User::where('user_type', 'teacher')->first();

        $r = $this->actingAs($admin)->post(route('users.signature', $teacher->id), ['signature' => $this->photo()], ['Accept' => 'application/json']);
        $r->assertJson(['ok' => true]);
        $png = $teacher->fresh()->signature;
        $this->assertStringStartsWith('data:image/png;base64,', $png);

        $im = imagecreatefromstring(base64_decode(substr($png, 22)));
        // Cropped to the strokes (not the whole page, not out to the speck in the corner) …
        $this->assertLessThan(400, imagesx($im));
        $this->assertLessThan(200, imagesy($im));
        // … and the paper is see-through.
        $this->assertSame(127, (imagecolorat($im, 0, 0) >> 24) & 0x7F);
    }

    public function testReportLinesUseTheHeadAndClassTeacher()
    {
        $head = User::where('user_type', 'admin')->first();
        DB::table('users')->where('id', $head->id)->update(['signature' => 'data:image/png;base64,HEAD']);
        $section = DB::table('sections')->whereNotNull('teacher_id')->first() ?? DB::table('sections')->first();
        $teacher = User::where('user_type', 'teacher')->first();
        DB::table('sections')->where('id', $section->id)->update(['teacher_id' => $teacher->id]);
        DB::table('users')->where('id', $teacher->id)->update(['signature' => 'data:image/png;base64,TEACHER']);
        $exr = (object) ['section_id' => $section->id];
        $tpl = ['head_id' => $head->id];

        $this->assertSame('data:image/png;base64,HEAD', Signature::forLine("HEADTEACHER ACADEMICS' SIGNATURE", $tpl, $exr));
        $this->assertSame('data:image/png;base64,HEAD', Signature::forLine("Preschool head's signature", $tpl, $exr));
        $this->assertSame('data:image/png;base64,TEACHER', Signature::forLine('Class teacher', $tpl, $exr));
        $this->assertNull(Signature::forLine('Parent', $tpl, $exr));
        $this->assertNull(Signature::forLine('Head teacher', [], $exr));
    }

    public function testRemoveAndOnlyStaff()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        $teacher = User::where('user_type', 'teacher')->first();
        DB::table('users')->where('id', $teacher->id)->update(['signature' => 'data:image/png;base64,X']);

        $this->actingAs($admin)->deleteJson(route('users.signature.remove', $teacher->id))->assertJson(['ok' => true]);
        $this->assertNull($teacher->fresh()->signature);

        $student = User::where('user_type', 'student')->first();
        $this->actingAs($admin)->post(route('users.signature', $student->id), ['signature' => $this->photo()], ['Accept' => 'application/json'])->assertJson(['ok' => false]);
        $this->actingAs($teacher)->post(route('users.signature', $teacher->id), ['signature' => $this->photo()], ['Accept' => 'application/json'])->assertStatus(302);
    }
}
