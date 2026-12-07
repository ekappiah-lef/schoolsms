<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * The report-card design for a class type. Each class type (Creche, Nursery, KG, Primary, JHS …) has
 * its own: title, which subject-table columns show and what they are called, the rating tables and
 * their items (e.g. no "Alertness" for the creche), attendance, comments, next-term lines, signatures.
 *
 * The defaults reproduce the original report card, so nothing changes until someone edits a design.
 * Ratings are stored per exam record in the order of the items, so the rating screen and the report
 * card both read the items from here.
 */
class ReportTemplate
{
    const COLUMNS = [
        'ca1' => 'CA1 (20)', 'ca2' => 'CA2 (20)', 'ca_total' => 'TOTAL (40)', 'exam' => 'EXAM (60)',
        'total' => 'FINAL MARKS (100%)', 'grade' => 'GRADE', 'position' => 'SUBJECT POSITION', 'remark' => 'REMARKS',
    ];

    public static function defaults(): array
    {
        $skills = function ($type) {
            return DB::table('skills')->where('skill_type', $type)->whereNull('class_type')->orderBy('name')->pluck('name')->all();
        };

        return [
            'title' => 'REPORT SHEET',
            'layout' => 'standard',   // standard, or detailed (school header, student details in columns, general remarks, grading explanation)
            'head_id' => null,        // detailed layout: the headteacher (a staff user), whose name is printed
            // The assessment scheme may rename or hide score columns (e.g. CLASS SCORE (50%) instead of CA1 / CA2).
            'columns' => collect(self::COLUMNS)->map(function ($label, $key) {
                $r = Assessment::scheme()['report'][$key] ?? null;
                return ['key' => $key, 'label' => is_string($r) ? $r : $label, 'show' => $r !== false];
            })->values()->all(),
            'summary' => true,
            'groups' => [
                ['key' => 'af', 'title' => 'AFFECTIVE TRAITS', 'show' => true, 'items' => $skills('AF')],
                ['key' => 'ps', 'title' => 'PSYCHOMOTOR', 'show' => true, 'items' => $skills('PS')],
            ],
            'key' => ['show' => true, 'scale' => ['5 - Excellent', '4 - Very Good', '3 - Good', '2 - Fair', '1 - Poor']],
            'grading' => false,   // key to the grading: each grade band's range and remark
            'attendance' => false,
            'comments' => [
                'conduct' => false, 'conduct_label' => 'CONDUCT',
                'interests' => false, 'interests_label' => 'INTEREST(S)',
                'teacher' => true, 'teacher_label' => "CLASS TEACHER'S COMMENT",
                'head' => true, 'head_label' => "PRINCIPAL'S COMMENT",
                'next_term_begins' => true, 'next_term_fees' => true,
            ],
            'signatures' => [],
            'assessments' => [],
            'benchmarks' => [],       // benchmarks layout: statement lists as text ("all", or by class id); see Benchmarks
            'conduct_options' => [],     // conduct to pick from in the remarks (one each); none: typed
            'interest_options' => [],    // interests to pick from; none: typed
            'remark_options' => '',      // teacher's and headteacher's remarks to pick from: one per line, "#" starts a group
            'benchmark_options' => [],   // remarks offered for each statement (teachers may also type their own)      // written assessments (e.g. WELL-BEING ASSESSMENT): the class teacher writes a paragraph for each
            'footer' => '',
        ];
    }

    /** Staff who can be chosen as headteacher on the detailed report card. */
    const HEAD_TYPES = ['super_admin', 'admin', 'academic_admin', 'academic_head', 'teacher'];

    /** Who can be picked as headteacher in the design: HODs only where the design is for the academic leads. */
    public static function headChoices(): array
    {
        return School::has('report_design_leads_only') ? ['academic_head'] : self::HEAD_TYPES;
    }

    public static function headName(array $t): string
    {
        return !empty($t['head_id']) ? (string) DB::table('users')->where('id', (int) $t['head_id'])->whereIn('user_type', self::HEAD_TYPES)->value('name') : '';
    }

    /** Schools with the detailed_reports switch: detailed and benchmarks layouts, and the Report remarks page. */
    public static function detailedOn(): bool
    {
        return School::has('detailed_reports');
    }

    /** Ids of the classes whose report is benchmarks only (creche, nursery): no marks are entered for them. */
    public static function benchmarkClassIds(): array
    {
        if (!self::detailedOn()) return [];
        $types = \App\Models\MyClass::distinct()->pluck('class_type_id')->filter()->filter(function ($t) {
            return (self::for((int) $t)['layout'] ?? '') === 'benchmarks';
        })->all();
        $ids = \App\Models\MyClass::whereIn('class_type_id', $types)->pluck('id')->map(function ($id) { return (int) $id; })->all();
        foreach (self::ownDesigns() as $d) {
            $ids = ($d->settings['layout'] ?? '') === 'benchmarks' ? array_merge($ids, $d->class_ids) : array_diff($ids, $d->class_ids);
        }

        return array_values(array_unique($ids));
    }

    /** Designs that belong to some classes only (e.g. Reception inside Preschool): id, name, class_ids, settings. */
    public static function ownDesigns()
    {
        return DB::table('report_templates')->whereNull('class_type_id')->whereNotNull('class_ids')->orderBy('id')->get(['id', 'name', 'class_ids', 'settings'])
            ->map(function ($d) {
                $d->class_ids = array_map('intval', (array) json_decode($d->class_ids, true));
                $d->settings = (array) json_decode($d->settings, true);
                return $d;
            });
    }

    public static function ownDesign(int $id)
    {
        return self::ownDesigns()->firstWhere('id', $id);
    }

    /** A class's own design, if it has one. */
    public static function ownDesignOf(int $classId)
    {
        return self::ownDesigns()->first(function ($d) use ($classId) { return in_array($classId, $d->class_ids, true); });
    }

    /** The design for a class (its own, else its class type's): what was saved, with anything missing filled from the defaults. */
    public static function for(?int $classTypeId, ?int $classId = null): array
    {
        $own = $classId ? self::ownDesignOf($classId) : null;
        if ($own) return self::filled($own->settings);
        $saved = $classTypeId ? DB::table('report_templates')->where('class_type_id', $classTypeId)->value('settings') : null;

        return self::filled($saved ? (array) json_decode($saved, true) : []);
    }

    public static function filled(array $saved): array
    {
        $t = array_replace(self::defaults(), $saved);
        $defaultCols = collect(self::defaults()['columns']);
        // keep every known column, in the saved order, adding any new ones at the end
        $known = collect($t['columns'])->keyBy('key');
        $t['columns'] = collect(self::COLUMNS)->keys()->sortBy(function ($k) use ($known) { $i = $known->keys()->search($k); return $i === false ? 99 : $i; })
            ->map(function ($k) use ($known, $defaultCols) {
                $d = $defaultCols->firstWhere('key', $k);
                return array_replace($d, (array) ($known[$k] ?? []));
            })->values()->all();
        $t['comments'] = array_replace(self::defaults()['comments'], (array) ($t['comments'] ?? []));
        $t['key'] = array_replace(self::defaults()['key'], (array) ($t['key'] ?? []));
        if (!self::detailedOn()) $t['layout'] = 'standard';

        return $t;
    }

    public static function save(int $classTypeId, array $t): void
    {
        DB::table('report_templates')->updateOrInsert(['class_type_id' => $classTypeId], [
            'settings' => json_encode($t), 'updated_by' => Auth::id(), 'updated_at' => now(), 'created_at' => now(),
        ]);
    }

    /** The design's lists to pick remarks from: conduct, and the grouped remarks [['label' => ..., 'items' => [...]]]. */
    public static function choices(array $t): array
    {
        $groups = collect(Benchmarks::parse((string) ($t['remark_options'] ?? '')))->map(function ($a) {
            return ['label' => $a['area'], 'items' => array_column($a['items'], 'text')];
        })->values()->all();
        $list = function ($k) use ($t) {
            $items = array_values(array_filter(array_map('trim', (array) ($t[$k] ?? []))));
            return $items ? [['label' => '', 'items' => $items]] : [];
        };

        return ['conduct' => $list('conduct_options'), 'interests' => $list('interest_options'), 'remarks' => $groups];
    }

    public static function saveOwn(int $id, array $t): void
    {
        DB::table('report_templates')->where('id', $id)->whereNull('class_type_id')->update(['settings' => json_encode($t), 'updated_by' => Auth::id(), 'updated_at' => now()]);
    }

    /** Rating items for a group (af / ps) of a class, in the order ratings are stored. */
    public static function items(?int $classTypeId, string $group, ?int $classId = null): array
    {
        $g = collect(self::for($classTypeId, $classId)['groups'])->firstWhere('key', $group);

        return $g && ($g['show'] ?? true) ? array_values($g['items'] ?? []) : [];
    }
}
