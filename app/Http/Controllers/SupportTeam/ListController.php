<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Support\Benchmarks;
use App\Support\Lists;
use App\Support\ReportTemplate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Administration → System → Dropdown lists: every list people pick from, edited by the school.
 * Report card lists belong to each report design; the others are school-wide (Lists).
 */
class ListController extends Controller
{
    /** Report design lists: field => [label, grouped]. */
    const DESIGN = [
        'conduct_options' => ['Conduct', false],
        'interest_options' => ['Interests', false],
        'remark_options' => ['Teacher’s and headteacher’s remarks', true],
        'benchmark_options' => ['Preschool ratings', false],
    ];

    public function __construct()
    {
        $this->middleware('teamAdmin');
    }

    public function index()
    {
        return Inertia::render('Settings/Lists', [
            'designs' => $this->designs()->map(function ($d) {
                $t = $d['template'];
                return [
                    'id' => $d['id'], 'name' => $d['name'], 'benchmarks' => ($t['layout'] ?? '') === 'benchmarks',
                    'lists' => [
                        'conduct_options' => array_values((array) $t['conduct_options']),
                        'interest_options' => array_values((array) ($t['interest_options'] ?? [])),
                        'remark_options' => collect(Benchmarks::parse((string) $t['remark_options']))->map(function ($a) { return ['label' => $a['area'], 'items' => array_column($a['items'], 'text')]; })->values(),
                        'benchmark_options' => Benchmarks::options($t),
                    ],
                ];
            })->values(),
            'designLists' => collect(self::DESIGN)->map(function ($v, $k) { return ['key' => $k, 'label' => $v[0], 'grouped' => $v[1]]; })->values(),
            'groups' => collect(Lists::GROUPS)->map(function ($g, $key) {
                return ['key' => $key, 'label' => $g[0], 'lists' => collect($g[1])->map(function ($label, $k) { return ['key' => $k, 'label' => $label, 'items' => Lists::get($k)]; })->values()];
            })->values(),
            'urls' => ['list' => route('lists.save'), 'design' => route('lists.design')],
        ]);
    }

    public function save(Request $req)
    {
        $d = $req->validate(['key' => 'required|in:'.implode(',', Lists::keys()), 'items' => 'nullable|string']);
        Lists::set($d['key'], (array) json_decode((string) ($d['items'] ?? '[]'), true));

        return Qs::json('Saved.', true);
    }

    /** One list of a report design. */
    public function saveDesign(Request $req)
    {
        $d = $req->validate(['design' => 'required|string', 'field' => 'required|in:'.implode(',', array_keys(self::DESIGN)), 'items' => 'nullable|string']);
        $design = $this->designs()->firstWhere('id', $d['design']);
        if (!$design) return Qs::json('That report design was not found.', false);
        $items = (array) json_decode((string) ($d['items'] ?? '[]'), true);
        $t = $design['saved'];

        if ($d['field'] === 'remark_options') {
            // Groups back to text: "# Group" then one remark per line.
            $t['remark_options'] = collect($items)->map(function ($g) {
                $lines = Lists::clean((array) ($g['items'] ?? []), 500);
                if (!$lines) return null;
                $label = trim((string) ($g['label'] ?? ''));
                return ($label !== '' ? '# '.mb_substr($label, 0, 60)."\n" : '').implode("\n", $lines);
            })->filter()->implode("\n");
        } else {
            $t[$d['field']] = array_slice(Lists::clean($items), 0, $d['field'] === 'benchmark_options' ? 30 : 40);
        }
        $design['own'] ? ReportTemplate::saveOwn($design['own'], $t) : ReportTemplate::save($design['type'], $t);

        return Qs::json('Saved.', true);
    }

    /** Every report design: each class type's, and those of some classes only (e.g. Reception). */
    protected function designs()
    {
        $types = DB::table('class_types')->orderBy('id')->get(['id', 'name']);
        $own = ReportTemplate::ownDesigns();
        $classType = DB::table('my_classes')->pluck('class_type_id', 'id');

        return $types->flatMap(function ($ty) use ($own, $classType) {
            $saved = (array) json_decode((string) DB::table('report_templates')->where('class_type_id', $ty->id)->value('settings'), true);
            $rows = [['id' => 't'.$ty->id, 'name' => $ty->name, 'type' => (int) $ty->id, 'own' => null, 'saved' => $saved, 'template' => ReportTemplate::filled($saved)]];
            foreach ($own as $d) {
                if ((int) ($classType[$d->class_ids[0] ?? 0] ?? 0) !== (int) $ty->id) continue;
                $rows[] = ['id' => 'c'.$d->id, 'name' => $ty->name.' · '.$d->name, 'type' => (int) $ty->id, 'own' => (int) $d->id, 'saved' => $d->settings, 'template' => ReportTemplate::filled($d->settings)];
            }
            return $rows;
        })->values();
    }
}
