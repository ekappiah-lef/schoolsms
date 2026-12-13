import { Fragment, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { Check, Download, History, Info, Printer, RotateCcw, Table2 } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { PageHeader, Panel } from '@/components/app/page';
import { MarkSelector } from '@/components/marks/mark-selector';
import { ApprovalBar } from '@/components/marks/approval-bar';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog, Modal } from '@/components/ui/dialog';
import { Tooltip } from '@/components/ui/tooltip';
import { submitForm } from '@/lib/http';
import { downloadCsv } from '@/lib/use-visit-state';
import { cn, ordinal, formatDate } from '@/lib/utils';

const toValue = (v) => (v === null || v === undefined ? '' : String(v));

function gradeFor(total, grades, general) {
    if (!(total >= 1)) return null;
    const find = (list) => list.find((g) => total >= g.from && total <= g.to);
    return (grades.length ? find(grades) : null) ?? find(general) ?? null;
}

function gradeTone(name = '') {
    const g = name.toUpperCase()[0];
    if (g === 'A' || g === 'B') return 'success';
    if (g === 'C') return 'info';
    if (g === 'D' || g === 'E') return 'warning';
    return 'danger';
}

export default function MarksManage({ context, rows, grades, generalGrades, exams, classes, current, scheme, approval, canEdit = true, urls }) {
    // The school's assessment scheme decides the score boxes (App\Support\Assessment).
    const COLUMNS = scheme.parts;
    const weights = scheme.weights;
    const classKeys = COLUMNS.filter((c) => c.key !== scheme.exam).map((c) => c.key);
    const groups = scheme.groups
        ? Object.entries(scheme.groups).map(([key, label]) => ({ key, label, parts: COLUMNS.filter((c) => c.group === key) }))
        : null;
    const initial = useMemo(() => Object.fromEntries(rows.map((r) => [r.id, Object.fromEntries(COLUMNS.map((c) => [c.key, toValue(r.scores?.[c.key])]))])), [rows]);
    const [values, setValues] = useState(initial);
    const [saving, setSaving] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const inputs = useRef({});

    useEffect(() => setValues(initial), [initial]);

    const dirtyIds = rows.filter((r) => COLUMNS.some((c) => values[r.id]?.[c.key] !== initial[r.id]?.[c.key])).map((r) => r.id);
    const dirty = dirtyIds.length > 0;

    const errors = useMemo(() => {
        const e = {};
        rows.forEach((r) =>
            COLUMNS.forEach((c) => {
                const raw = values[r.id]?.[c.key];
                if (raw === '' || raw === undefined) return;
                const n = Number(raw);
                if (!Number.isFinite(n) || n < 0 || n > c.max || Math.round(n * 100) !== Math.round(n * 1000) / 10) e[`${r.id}.${c.key}`] = `0 – ${c.max}`;
            }),
        );
        return e;
    }, [values, rows]);
    const hasErrors = Object.keys(errors).length > 0;

    const byId = useMemo(() => Object.fromEntries(rows.map((r) => [r.id, r])), [rows]);

    // Unchanged rows show the stored total/grade (what report cards use);
    // edited rows show a live preview of what the server will calculate.
    const computed = (id) => {
        const v = values[id] ?? {};
        const row = byId[id];
        const edited = COLUMNS.some((c) => v[c.key] !== initial[id]?.[c.key]);
        if (!edited && row) {
            const stored = row.total === null || row.total === undefined ? null : Number(row.total);
            return { total: stored, grade: row.grade ? { name: row.grade, remark: gradeFor(stored, grades, generalGrades)?.remark } : null };
        }
        const num = (k) => (v[k] === '' || v[k] === undefined ? null : Number(v[k]));
        if (COLUMNS.every((c) => num(c.key) === null)) return { total: null, grade: null };
        const cls = classKeys.reduce((a, k) => a + (num(k) || 0), 0);
        const total = weights ? Math.round(cls * weights.class) + Math.round((num(scheme.exam) || 0) * weights.exam) : Math.round(cls + (num(scheme.exam) || 0));
        return { total, grade: gradeFor(total, grades, generalGrades) };
    };

    const stats = useMemo(() => {
        const totals = rows.map((r) => computed(r.id).total).filter((t) => t !== null);
        if (!totals.length) return null;
        const avg = totals.reduce((a, b) => a + b, 0) / totals.length;
        return { entered: totals.length, avg: Math.round(avg * 10) / 10, high: Math.max(...totals), low: Math.min(...totals) };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [values, rows]);

    // Digits and one decimal point, at most 2 decimals (e.g. 50.75); a comma counts as the point.
    const setCell = (id, key, raw) => {
        const m = raw.replace(',', '.').replace(/[^\d.]/g, '').match(/^(\d{0,3})(\.\d{0,2})?/);
        setValues((s) => ({ ...s, [id]: { ...s[id], [key]: m ? m[1] + (m[2] ?? '') : '' } }));
    };

    // Spreadsheet navigation: Enter/↓ next student, ↑ previous, ←/→ across columns at the edges.
    const focusCell = (rowIndex, colIndex) => {
        const row = rows[rowIndex];
        if (!row) return;
        const el = inputs.current[`${row.id}.${COLUMNS[colIndex].key}`];
        el?.focus();
        el?.select();
    };
    const onKeyDown = (e, rowIndex, colIndex) => {
        const el = e.currentTarget;
        if (e.key === 'Enter' || e.key === 'ArrowDown') {
            e.preventDefault();
            focusCell(rowIndex + 1, colIndex);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            focusCell(rowIndex - 1, colIndex);
        } else if (e.key === 'ArrowRight' && el.selectionStart === el.value.length && colIndex < COLUMNS.length - 1) {
            e.preventDefault();
            focusCell(rowIndex, colIndex + 1);
        } else if (e.key === 'ArrowLeft' && el.selectionStart === 0 && colIndex > 0) {
            e.preventDefault();
            focusCell(rowIndex, colIndex - 1);
        }
    };

    // Phones: Next on the keyboard goes to the next box, then the next student's first box.
    const focusMobile = (rowIndex, colIndex) => {
        let r = rowIndex;
        let c = colIndex;
        if (c >= COLUMNS.length) {
            r += 1;
            c = 0;
        }
        const row = rows[r];
        if (!row) return;
        const el = inputs.current[`m:${row.id}.${COLUMNS[c].key}`];
        el?.focus();
        el?.select();
    };

    // Box sums for the register layout: each group's total and the class total.
    const sumOf = (id, keys) => {
        const v = values[id] ?? {};
        const nums = keys.map((k) => (v[k] === '' || v[k] === undefined ? null : Number(v[k])));
        return nums.every((n) => n === null) ? null : Math.round(nums.reduce((a, n) => a + (n || 0), 0) * 100) / 100;
    };
    // Before saving: how many students changed and how many still have empty boxes, to cross-check.
    const blanks = rows.filter((r) => dirtyIds.includes(r.id) && COLUMNS.some((c) => (values[r.id]?.[c.key] ?? '') === '')).length;

    const askSave = () => {
        if (!dirty || hasErrors || saving) return;
        const over = rows.filter((r) => (computed(r.id).total ?? 0) > 100);
        if (over.length) {
            toast.error(`${over.length} student(s) total more than 100. Fix those rows before saving.`);
            return;
        }
        setConfirming(true);
    };

    const save = useCallback(async () => {
        if (!dirty || hasErrors || saving) return;
        setConfirming(false);
        setSaving(true);
        // The endpoint expects every student's boxes ({key}_{id}).
        const payload = {};
        rows.forEach((r) => COLUMNS.forEach((c) => (payload[`${c.key}_${r.id}`] = values[r.id]?.[c.key] ?? '')));
        const result = await submitForm(urls.update, payload, { method: 'put' });
        setSaving(false);
        if (result.ok) {
            toast.success('Marks saved. Grades and positions updated.');
            router.reload({ only: ['rows', 'approval', 'canEdit'], preserveScroll: true });
        } else {
            toast.error(result.message);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [dirty, hasErrors, saving, values, rows, urls.update]);

    // Ctrl/⌘ + S saves; warn before leaving with unsaved scores.
    useEffect(() => {
        const onKey = (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
                e.preventDefault();
                askSave();
            }
        };
        const onUnload = (e) => {
            if (!dirty) return;
            e.preventDefault();
            e.returnValue = '';
        };
        window.addEventListener('keydown', onKey);
        window.addEventListener('beforeunload', onUnload);
        const off = router.on('before', (event) => {
            if (dirty && event.detail.visit.method === 'get' && !event.detail.visit.only?.length && !window.confirm('You have unsaved scores. Leave without saving?')) return false;
            return undefined;
        });
        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener('beforeunload', onUnload);
            off();
        };
    }, [save, dirty, values, hasErrors, saving]);

    const title = `${context.subject} · ${context.class} ${context.section}`;

    return (
        <>
            <Head title={`Marks · ${title}`} />
            <PageHeader
                breadcrumbs={[{ label: 'Academics' }, { label: 'Examinations' }, { label: 'Marks entry' }]}
                title={title}
                meta={
                    <Badge tone="outline">
                        {context.exam}
                    </Badge>
                }
                actions={
                    <>
                        {urls.register && (
                            <Button asChild>
                                <a href={urls.register} target="_blank" rel="noreferrer">
                                    <Printer />
                                    View marks (PDF)
                                </a>
                            </Button>
                        )}
                        {urls.tabulation && (
                            <Button asChild>
                                <a href={urls.tabulation}>
                                    <Table2 />
                                    Tabulation
                                </a>
                            </Button>
                        )}
                        {urls.history && !approval && <MarkHistory url={urls.history} />}
                        <Button
                            onClick={() =>
                                downloadCsv(`marks-${context.subject}-${context.class}${context.section}.csv`, [
                                    { label: 'Name', value: (r) => r.name },
                                    { label: 'Admission no.', value: (r) => r.adm_no },
                                    ...COLUMNS.map((c) => ({ label: `${c.label} (${c.max})`, value: (r) => values[r.id]?.[c.key] })),
                                    { label: 'Total', value: (r) => computed(r.id).total },
                                    { label: 'Grade', value: (r) => computed(r.id).grade?.name },
                                ], rows)
                            }
                        >
                            <Download />
                            Export
                        </Button>
                    </>
                }
            />

            <div className="panel mb-4 hidden px-4 py-3 md:block">
                <MarkSelector compact exams={exams} classes={classes} current={current} urls={urls} />
            </div>

            {approval && <ApprovalBar approval={approval} url={urls.approval} subjectId={current.subject_id} changes={urls.history ? <MarkChanges url={urls.history} /> : null} />}

            <Panel flush className="relative">
                <div className="flex flex-wrap items-center gap-x-6 gap-y-1 border-b border-border px-4 py-2.5 text-sm">
                    <span className="text-fg-muted">
                        <span className="font-medium text-fg">{rows.length}</span> students
                    </span>
                    {stats && (
                        <>
                            <span className="text-fg-muted">
                                Entered <span className="tabular font-medium text-fg">{stats.entered}</span>
                            </span>
                            <span className="text-fg-muted">
                                Average <span className="tabular font-medium text-fg">{stats.avg}</span>
                            </span>
                            <span className="text-fg-muted">
                                Highest <span className="tabular font-medium text-fg">{stats.high}</span>
                            </span>
                            <span className="text-fg-muted">
                                Lowest <span className="tabular font-medium text-fg">{stats.low}</span>
                            </span>
                        </>
                    )}
                    <Tooltip content={[...(grades.length ? grades : generalGrades)].sort((a, b) => b.from - a.from).map((g) => `${g.name}: ${g.from}–${g.to}`).join(' · ')}>
                        <span className="ml-auto inline-flex cursor-help items-center gap-1 text-xs text-fg-muted">
                            <Info className="size-3.5" />
                            Grade bands
                        </span>
                    </Tooltip>
                </div>

                {/* Phones: one card per student */}
                <ol className="divide-y divide-border md:hidden">
                    {rows.map((r, ri) => {
                        const { total, grade } = computed(r.id);
                        const changed = dirtyIds.includes(r.id);
                        return (
                            <li key={r.id} className={cn('px-3 py-3', changed && 'bg-warning-soft/50')}>
                                <div className="flex items-baseline gap-2">
                                    <span className="tabular w-5 shrink-0 text-sm text-fg-subtle">{ri + 1}</span>
                                    <div className="min-w-0 flex-1">
                                        <div className="text-sm font-medium leading-snug">{r.name}</div>
                                        <div className="tabular text-xs text-fg-muted">{r.adm_no}</div>
                                        {r.returned && <div className="text-xs text-danger-fg">{r.returned}</div>}
                                    </div>
                                    <div className="flex shrink-0 items-center gap-2">
                                        <span className={cn('tabular text-base font-semibold', total > 100 && 'text-danger-fg')}>{total ?? <span className="text-fg-subtle">—</span>}</span>
                                        {grade && (
                                            <Badge tone={gradeTone(grade.name)} shape="tag">
                                                {grade.name}
                                            </Badge>
                                        )}
                                    </div>
                                </div>
                                <div className="mt-2 grid grid-cols-3 gap-2 pl-7">
                                    {COLUMNS.map((c, ci) => {
                                        const err = errors[`${r.id}.${c.key}`];
                                        return (
                                            <label key={c.key} className="flex flex-col gap-1">
                                                <span className="text-2xs font-semibold uppercase text-fg-muted">
                                                    {c.label} <span className="font-normal text-fg-subtle">/{c.max}</span>
                                                </span>
                                                <input
                                                    ref={(el) => (inputs.current[`m:${r.id}.${c.key}`] = el)}
                                                    value={values[r.id]?.[c.key] ?? ''}
                                                    onChange={(e) => setCell(r.id, c.key, e.target.value)}
                                                    readOnly={!canEdit || r.locked}
                                                    onFocus={(e) => e.target.select()}
                                                    onKeyDown={(e) => {
                                                        if (e.key === 'Enter') {
                                                            e.preventDefault();
                                                            focusMobile(ri, ci + 1);
                                                        }
                                                    }}
                                                    inputMode="decimal"
                                                    enterKeyHint="next"
                                                    aria-label={`${c.label} for ${r.name}`}
                                                    aria-invalid={err ? true : undefined}
                                                    className={cn(
                                                        'tabular h-11 w-full rounded-md border bg-surface text-center text-base focus:border-primary focus:shadow-focus focus:outline-none',
                                                        err ? 'border-danger bg-danger-soft text-danger-fg' : 'border-fg-subtle',
                                                        (!canEdit || r.locked) && 'cursor-default border-transparent bg-transparent hover:border-transparent',
                                                    )}
                                                />
                                            </label>
                                        );
                                    })}
                                </div>
                            </li>
                        );
                    })}
                </ol>

                <div className="scrollbar-thin hidden overflow-x-auto md:block">
                    <table className="w-full border-collapse text-left [&_td]:border [&_td]:border-fg-muted/70 [&_th]:border [&_th]:border-fg-muted/70">
                        <thead>
                            {groups ? (
                                <>
                                    <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                        <th rowSpan={2} className="h-9 w-10 px-4 text-right">#</th>
                                        <th rowSpan={2} className="h-9 px-3">Student</th>
                                        {groups.map((g) => (
                                            <th key={g.key} colSpan={g.parts.length + 1} className="h-8 border-l border-border px-2 text-center">
                                                {g.label}
                                            </th>
                                        ))}
                                        <th rowSpan={2} className="h-9 w-16 border-l border-border px-2 text-center">
                                            Class <span className="font-normal text-fg-subtle">/100</span>
                                        </th>
                                        {weights && <th rowSpan={2} className="h-9 w-14 px-2 text-center">{weights.class * 100}%</th>}
                                        <th rowSpan={2} className="h-9 w-24 border-l border-border px-2 text-center">
                                            {COLUMNS.find((c) => c.key === scheme.exam)?.label} <span className="font-normal text-fg-subtle">/{COLUMNS.find((c) => c.key === scheme.exam)?.max}</span>
                                        </th>
                                        {weights && <th rowSpan={2} className="h-9 w-14 px-2 text-center">{weights.exam * 100}%</th>}
                                        <th rowSpan={2} className="h-9 w-20 border-l border-border px-3 text-right">Total</th>
                                        <th rowSpan={2} className="h-9 w-32 px-3">Grade</th>
                                        <th rowSpan={2} className="hidden h-9 w-20 px-4 text-right md:table-cell">Pos.</th>
                                    </tr>
                                    <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                        {groups.map((g) => (
                                            <Fragment key={g.key}>
                                                {g.parts.map((c, i) => (
                                                    <th key={c.key} className={cn('h-8 w-14 px-1 text-center', i === 0 && 'border-l border-border')}>
                                                        {c.label} <span className="font-normal text-fg-subtle">/{c.max}</span>
                                                    </th>
                                                ))}
                                                <th className="h-8 w-12 px-1 text-center text-fg-subtle">Total</th>
                                            </Fragment>
                                        ))}
                                    </tr>
                                </>
                            ) : (
                                <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                    <th className="h-9 w-10 px-4 text-right">#</th>
                                    <th className="h-9 px-3">Student</th>
                                    {COLUMNS.map((c) => (
                                        <Fragment key={c.key}>
                                            <th className="h-9 w-28 px-2 text-center">
                                                {c.label} <span className="font-normal text-fg-subtle">/{c.max}</span>
                                            </th>
                                            {weights && <th className="h-9 w-16 px-2 text-center">{(c.key === scheme.exam ? weights.exam : weights.class) * 100}%</th>}
                                        </Fragment>
                                    ))}
                                    <th className="h-9 w-20 px-3 text-right">Total</th>
                                    <th className="h-9 w-32 px-3">Grade</th>
                                    <th className="hidden h-9 w-20 px-4 text-right md:table-cell">Pos.</th>
                                </tr>
                            )}
                        </thead>
                        <tbody>
                            {rows.map((r, ri) => {
                                const { total, grade } = computed(r.id);
                                const changed = dirtyIds.includes(r.id);
                                return (
                                    <tr key={r.id} className={cn('border-b border-border last:border-0', changed ? 'bg-warning-soft/50' : 'hover:bg-muted')}>
                                        <td className="tabular px-4 text-right text-sm text-fg-subtle">{ri + 1}</td>
                                        <td className="px-3 py-1.5">
                                            <div className="flex items-center gap-2.5">
                                                <Avatar src={r.photo} name={r.name} size="sm" />
                                                <div className="min-w-0">
                                                    <div className="truncate text-sm font-medium">{r.name}</div>
                                                    <div className="tabular truncate text-xs text-fg-muted">{r.adm_no}</div>
                                                    {r.returned && <div className="text-xs text-danger-fg">{r.returned}</div>}
                                                </div>
                                            </div>
                                        </td>
                                        {COLUMNS.map((c, ci) => {
                                            const key = `${r.id}.${c.key}`;
                                            const err = errors[key];
                                            const g = groups && c.group ? groups.find((x) => x.key === c.group) : null;
                                            const lastOfGroup = g && g.parts[g.parts.length - 1].key === c.key;
                                            const beforeExam = groups && c.key === scheme.exam;
                                            return (
                                                <Fragment key={c.key}>
                                                {beforeExam && weights && (() => { const cs = sumOf(r.id, classKeys); return (
                                                    <>
                                                        <td className="tabular border-l border-border px-2 text-center text-sm font-semibold">{cs ?? <span className="text-fg-subtle">—</span>}</td>
                                                        <td className="tabular px-2 text-center text-sm font-semibold">{cs === null || cs === undefined ? <span className="text-fg-subtle">—</span> : Math.round(cs * weights.class)}</td>
                                                    </>
                                                ); })()}
                                                {beforeExam && !weights && (
                                                    <td className="tabular border-l border-border px-2 text-center text-sm font-semibold">{sumOf(r.id, classKeys) ?? <span className="text-fg-subtle">—</span>}</td>
                                                )}
                                                <td className={cn(groups ? 'px-1 py-1.5' : 'px-2 py-1.5', groups && (beforeExam || (g && g.parts[0].key === c.key)) && 'border-l border-border')}>
                                                    <input
                                                            ref={(el) => (inputs.current[key] = el)}
                                                            title={err ? `Enter ${err}` : undefined}
                                                            value={values[r.id]?.[c.key] ?? ''}
                                                            onChange={(e) => setCell(r.id, c.key, e.target.value)}
                                                            readOnly={!canEdit || r.locked}
                                                            onKeyDown={(e) => onKeyDown(e, ri, ci)}
                                                            onFocus={(e) => e.target.select()}
                                                            inputMode="decimal"
                                                            aria-label={`${c.label} for ${r.name}`}
                                                            aria-invalid={err ? true : undefined}
                                                            className={cn(
                                                                'tabular h-8 w-full rounded-md border bg-surface text-center text-base transition-colors focus:border-primary focus:shadow-focus focus:outline-none',
                                                                groups && 'min-w-[2.75rem]',
                                                                err ? 'border-danger bg-danger-soft text-danger-fg' : 'border-fg-subtle hover:border-fg-muted',
                                                                (!canEdit || r.locked) && 'cursor-default border-transparent bg-transparent hover:border-transparent',
                                                            )}
                                                        />
                                                </td>
                                                {lastOfGroup && (
                                                    <td className="tabular px-1 text-center text-sm text-fg-muted">{sumOf(r.id, g.parts.map((x) => x.key)) ?? ''}</td>
                                                )}
                                                {!groups && weights && (
                                                    <td className="tabular px-2 text-center text-sm font-semibold">
                                                        {values[r.id]?.[c.key] === '' || values[r.id]?.[c.key] === undefined || !Number.isFinite(Number(values[r.id][c.key])) ? <span className="text-fg-subtle">—</span> : Math.round(Number(values[r.id][c.key]) * (c.key === scheme.exam ? weights.exam : weights.class))}
                                                    </td>
                                                )}
                                                {groups && weights && c.key === scheme.exam && (
                                                    <td className="tabular px-2 text-center text-sm font-semibold">
                                                        {values[r.id]?.[c.key] === '' || values[r.id]?.[c.key] === undefined ? <span className="text-fg-subtle">—</span> : Math.round(Number(values[r.id][c.key]) * weights.exam)}
                                                    </td>
                                                )}
                                                </Fragment>
                                            );
                                        })}
                                        <td className={cn('tabular px-3 text-right font-semibold', total > 100 && 'text-danger-fg')}>{total ?? <span className="text-fg-subtle">—</span>}</td>
                                        <td className="px-3">
                                            {grade ? (
                                                <Badge tone={gradeTone(grade.name)} shape="tag">
                                                    {grade.name}
                                                </Badge>
                                            ) : (
                                                <span className="text-fg-subtle">—</span>
                                            )}
                                        </td>
                                        <td className="tabular hidden px-4 text-right text-sm text-fg-muted md:table-cell">{changed ? '…' : ordinal(r.position)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                {/* Save bar */}
                {canEdit && <div className="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 rounded-b-lg border-t border-border bg-surface/95 px-4 py-3 backdrop-blur">
                    <span className="text-sm text-fg-muted">
                        {hasErrors ? (
                            <span className="text-danger-fg">Some scores are out of range.</span>
                        ) : dirty ? (
                            <>
                                <span className="font-medium text-fg">{dirtyIds.length}</span> unsaved {dirtyIds.length === 1 ? 'row' : 'rows'}
                                <span className="ml-2 hidden text-fg-subtle sm:inline">Ctrl + S to save</span>
                            </>
                        ) : (
                            'All changes saved'
                        )}
                    </span>
                    <div className="flex gap-2">
                        {dirty && (
                            <Button variant="ghost" onClick={() => setValues(initial)} disabled={saving}>
                                <RotateCcw />
                                Discard
                            </Button>
                        )}
                        <Button variant="primary" onClick={askSave} disabled={!dirty || hasErrors} loading={saving}>
                            {!saving && <Check />}
                            {saving ? 'Saving…' : 'Save marks'}
                        </Button>
                    </div>
                </div>}
            </Panel>
            <ConfirmDialog
                open={confirming}
                onOpenChange={(o) => !saving && setConfirming(o)}
                title={`Save marks for ${dirtyIds.length} ${dirtyIds.length === 1 ? 'student' : 'students'}?`}
                description={blanks ? `${blanks} ${blanks === 1 ? 'student has' : 'students have'} incomplete scores.` : undefined}
                confirmLabel="Save marks"
                tone="primary"
                loading={saving}
                onConfirm={save}
            />
        </>
    );
}

MarksManage.layout = withAppLayout;

/** Score changes on this sheet, listed inside the approval history. */
function MarkChanges({ url }) {
    const [rows, setRows] = useState(null);
    useEffect(() => {
        fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((r) => r.json())
            .then((j) => setRows(j.ok === false ? [] : j.rows))
            .catch(() => setRows([]));
    }, [url]);
    const fmt = (v) => (v === null || v === undefined || v === '' ? '—' : v);
    if (!rows || !rows.length) return null;
    return (
        <div className="mt-4 border-t border-border pt-3">
            <div className="mb-2 text-xs font-semibold uppercase tracking-wide text-fg-muted">Score changes</div>
            <ol className="flex max-h-[40vh] flex-col gap-2 overflow-auto">
                {rows.map((r) => (
                    <li key={r.id} className="text-sm">
                        <div className="font-medium">{r.student}</div>
                        {r.changes.map((c, i) => (
                            <div key={i} className="tabular">
                                {c.label}: {fmt(c.from)} → <span className="font-semibold">{fmt(c.to)}</span>
                            </div>
                        ))}
                        <div className="text-xs text-fg-muted">
                            {r.by ?? '—'} · {formatDate(r.at, 'd MMM yyyy, HH:mm')}
                        </div>
                    </li>
                ))}
            </ol>
        </div>
    );
}

/** Who changed which mark on this sheet, when, and from what to what. */
function MarkHistory({ url }) {
    const [open, setOpen] = useState(false);
    const [rows, setRows] = useState(null);
    const show = async () => {
        setOpen(true);
        setRows(null);
        try {
            const r = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            const j = await r.json();
            setRows(j.ok === false ? [] : j.rows);
        } catch {
            setRows([]);
        }
    };
    const fmt = (v) => (v === null || v === undefined || v === '' ? '—' : v);
    return (
        <>
            <Button onClick={show}>
                <History />
                History (Marks)
            </Button>
            <Modal open={open} onOpenChange={setOpen} title="History (Marks)" className="max-w-2xl">
                {rows === null ? (
                    <p className="text-sm text-fg-muted">Loading…</p>
                ) : rows.length === 0 ? (
                    <p className="text-sm text-fg-muted">No changes yet.</p>
                ) : (
                    <div className="max-h-[60vh] overflow-auto">
                        <table className="w-full text-left text-sm">
                            <thead>
                                <tr className="border-b border-border text-2xs font-semibold uppercase text-fg-muted">
                                    <th className="py-1.5 pr-3">When</th>
                                    <th className="py-1.5 pr-3">Student</th>
                                    <th className="py-1.5 pr-3">Change</th>
                                    <th className="py-1.5">By</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.id} className="border-b border-border align-top last:border-0">
                                        <td className="whitespace-nowrap py-1.5 pr-3 text-fg-muted">{formatDate(r.at, 'dd/MM/yyyy HH:mm')}</td>
                                        <td className="py-1.5 pr-3 font-medium">{r.student}</td>
                                        <td className="py-1.5 pr-3">
                                            {r.changes.map((c, i) => (
                                                <div key={i} className="tabular">
                                                    {c.label}: {fmt(c.from)} → <span className="font-semibold">{fmt(c.to)}</span>
                                                </div>
                                            ))}
                                        </td>
                                        <td className="py-1.5">{r.by ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Modal>
        </>
    );
}
