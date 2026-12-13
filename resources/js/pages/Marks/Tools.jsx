import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { Mail, Printer, Search } from 'lucide-react';
import { ConfirmDialog, Modal } from '@/components/ui/dialog';
import { ReportRemarks } from '@/components/app/report-remarks';
import { ApprovalBar, ApprovalStep } from '@/components/marks/approval-bar';
import { withAppLayout } from '@/layouts/AppLayout';
import { Field, ModuleHeader, NativeSelect } from '@/components/app/module';
import { EmptyState, Panel } from '@/components/app/page';
import { usePaged } from '@/components/app/data-table';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Segmented } from '@/components/ui/tabs';
import { submitForm } from '@/lib/http';
import { ordinal } from '@/lib/utils';
import { HorizontalBars, SERIES } from '@/components/app/charts';

const TOOLS = [
    { value: 'tabulation', label: 'Tabulation sheet' },
    { value: 'sheets', label: 'Results by class' },
];

/**
 * Marks tools for the current year: the tabulation sheet of a class and opening each
 * student's results.
 */
export default function MarkTools({ tool, year, exams, classes, sections, selected, sheet, students, results, urls }) {
    const needsExam = tool !== 'sheets';
    const secs = (c) => sections.filter((x) => String(x.class_id) === String(c));
    const [exam, setExam] = useState(String(selected?.exam ?? exams[exams.length - 1]?.id ?? ''));
    const [cls, setCls] = useState(String(selected?.class ?? ''));
    const [sec, setSec] = useState(String(selected?.section ?? ''));
    const ready = cls && sec && (!needsExam || exam);

    const pickClass = (v) => {
        setCls(v);
        setSec(secs(v)[0] ? String(secs(v)[0].id) : '');
    };
    const go = () => router.get(tool === 'tabulation' ? `${urls.tabulation}/${exam}/${cls}/${sec}` : `${urls.sheets}/${cls}/${sec}`);

    return (
        <>
            <Head title={TOOLS.find((t) => t.value === tool).label} />
            <div className="mx-auto flex w-full max-w-7xl flex-col gap-6">
                <ModuleHeader
                    crumbs={['Examinations', TOOLS.find((t) => t.value === tool).label]}
                    title="Results tools"
                    aside={
                        <Button asChild>
                            <Link href={urls.entry}>Marks entry</Link>
                        </Button>
                    }
                />
                <Segmented value={tool} onChange={(v) => router.visit(urls[v])} options={TOOLS} />

                <Panel>
                    <div className={`grid items-end gap-4 ${needsExam ? 'md:grid-cols-[1fr_1fr_1fr_auto]' : 'md:grid-cols-[1fr_1fr_auto]'}`}>
                        {needsExam && (
                            <Field label="Exam">
                                <NativeSelect value={exam} onChange={setExam}>
                                    <option value="" disabled>
                                        Select exam
                                    </option>
                                    {exams.map((e) => (
                                        <option key={e.id} value={e.id}>
                                            {e.name}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </Field>
                        )}
                        <Field label="Class">
                            <NativeSelect value={cls} onChange={pickClass}>
                                <option value="" disabled>
                                    Select class
                                </option>
                                {classes.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                        <Field label="Section">
                            <NativeSelect value={sec} onChange={setSec} disabled={!cls}>
                                {secs(cls).map((x) => (
                                    <option key={x.id} value={x.id}>
                                        {x.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                        <Button variant="primary" onClick={go} disabled={!ready}>
                            <Search />
                            Show
                        </Button>
                    </div>
                </Panel>

                {tool === 'tabulation' && sheet?.approval && <ApprovalBar approval={sheet.approval} url={sheet.approvalUrl} />}
                {tool === 'tabulation' && sheet && <Tabulation sheet={sheet} />}
                {tool === 'tabulation' && sheet && sheet.leaders?.length > 0 && <SubjectLeaders leaders={sheet.leaders} />}
                {tool === 'tabulation' && sheet && <ResultCharts sheet={sheet} />}
                {tool === 'sheets' && selected && results && (
                    <>
                        {results.exams.length > 1 && (
                            <Segmented
                                value={String(results.exam)}
                                onChange={(v) => router.get(`${urls.sheets}/${selected.class}/${selected.section}`, { exam: v }, { preserveScroll: true })}
                                options={results.exams.map((e) => ({ value: String(e.id), label: e.name }))}
                            />
                        )}
                        <ResultCharts sheet={results} />
                        {results.leaders?.length > 0 && <SubjectLeaders leaders={results.leaders} />}
                    </>
                )}
                {tool === 'sheets' && selected && <Students students={students} />}
            </div>
        </>
    );
}

MarkTools.layout = withAppLayout;

function Tabulation({ sheet }) {
    const { shown, pager, offset } = usePaged(sheet.rows, 10, 'students');
    const [open, setOpen] = useState(null);
    const [returning, setReturning] = useState(false);
    const at = open === null ? -1 : sheet.rows.findIndex((r) => r.remarks === open);
    const returned = Object.fromEntries((sheet.approval?.returned ?? []).map((r) => [r.id, r.note]));
    return (
        <Panel
            title={sheet.title}
            flush
            actions={
                <div className="flex gap-2">
                    {sheet.email && <EmailClass url={sheet.email} count={sheet.rows.length} />}
                    {sheet.print && (
                        <Button size="sm" asChild>
                            <a href={sheet.print} target="_blank" rel="noreferrer">
                                <Printer />
                                Print
                            </a>
                        </Button>
                    )}
                </div>
            }
        >
            <div className="scrollbar-thin overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                            <th className="h-9 w-10 px-4 text-left">#</th>
                            <th className="h-9 px-3 text-left">Student</th>
                            {sheet.subjects.map((s) => (
                                <th key={s.id} title={s.name} className="h-9 px-2 text-right">
                                    {s.short.slice(0, 8)}
                                </th>
                            ))}
                            <th className="h-9 px-3 text-right">Total</th>
                            <th className="h-9 px-3 text-right">Average</th>
                            {sheet.showPosition && <th className="h-9 px-4 text-right">Position</th>}
                        </tr>
                    </thead>
                    <tbody className="tabular">
                        {shown.map((r, i) => (
                            <tr key={r.url} className="border-b border-border last:border-0 hover:bg-muted/50">
                                <td className="px-4 py-2.5 text-fg-subtle">{offset + i + 1}</td>
                                <td className="whitespace-nowrap px-3 py-2.5">
                                    {r.remarks ? (
                                        <button type="button" onClick={() => setOpen(r.remarks)} className="font-medium hover:text-primary hover:underline">
                                            {r.name}
                                        </button>
                                    ) : (
                                        <a href={r.url} className="font-medium hover:text-primary">
                                            {r.name}
                                        </a>
                                    )}
                                    {returned[r.id] && <div className="max-w-xs truncate text-xs text-danger-fg">{returned[r.id]}</div>}
                                </td>
                                {r.scores.map((v, j) => (
                                    <td key={j} className="px-2 py-2.5 text-right">
                                        {v ?? '—'}
                                    </td>
                                ))}
                                <td className="px-3 py-2.5 text-right font-semibold">{r.total ?? '—'}</td>
                                <td className="px-3 py-2.5 text-right">{r.ave ?? '—'}</td>
                                {sheet.showPosition && <td className="px-4 py-2.5 text-right">{r.pos ? ordinal(r.pos) : '—'}</td>}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {pager}
            <Modal open={open !== null} onOpenChange={(o) => !o && setOpen(null)} title={at >= 0 ? sheet.rows[at].name : ''} className="top-[6vh] max-w-4xl">
                {open && <ReportRemarks url={open} next={at >= 0 && at < sheet.rows.length - 1 ? () => setOpen(sheet.rows[at + 1].remarks) : null} onReturn={sheet.approval?.canReturn ? () => setReturning(true) : null} />}
                {at >= 0 && <ApprovalStep action={returning ? 'return' : null} onClose={() => setReturning(false)} url={sheet.approvalUrl} data={{ student_id: sheet.rows[at].id }} name={sheet.rows[at].name} />}
            </Modal>
        </Panel>
    );
}

/** Graphs of the class's results: average per subject, and how many students got each grade. */
function ResultCharts({ sheet }) {
    const subjects = sheet.chart?.subjects ?? [];
    const grades = sheet.chart?.grades ?? [];
    if (!subjects.length) return null;
    const most = Math.max(1, ...grades.map((g) => g.count));
    return (
        <div className="grid gap-6 lg:grid-cols-2">
            <Panel title="Average per subject">
                <HorizontalBars data={subjects} labelKey="name" valueKey="average" name="Class average" domain={[0, 100]} height={Math.max(160, subjects.length * 34)} labelWidth={130} />
            </Panel>
            <Panel title="Grades">
                {grades.length ? (
                    <HorizontalBars data={grades} labelKey="grade" valueKey="count" name="Students" domain={[0, most]} height={Math.max(160, grades.length * 34)} color={SERIES.two} labelWidth={60} />
                ) : (
                    <EmptyState compact title="No grades yet" />
                )}
            </Panel>
        </div>
    );
}

/** Subject positions: who came first, second and third in each subject in this class. */
function SubjectLeaders({ leaders }) {
    return (
        <Panel title="Top in each subject" flush>
            <div className="scrollbar-thin overflow-x-auto">
                <table className="w-full text-sm">
                    <thead>
                        <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                            <th className="h-9 px-5 text-left">Subject</th>
                            <th className="h-9 px-3 text-left">1st</th>
                            <th className="h-9 px-3 text-left">2nd</th>
                            <th className="h-9 px-5 text-left">3rd</th>
                        </tr>
                    </thead>
                    <tbody>
                        {leaders.map((l) => (
                            <tr key={l.subject} className="border-b border-border last:border-0">
                                <td className="px-5 py-2.5 font-medium">{l.subject}</td>
                                {[0, 1, 2].map((i) => (
                                    <td key={i} className={i === 2 ? 'px-5 py-2.5' : 'px-3 py-2.5'}>
                                        {l.top[i] ? (
                                            <span>
                                                {l.top[i].name} <span className="tabular text-fg-muted">({l.top[i].score})</span>
                                            </span>
                                        ) : (
                                            <span className="text-fg-subtle">—</span>
                                        )}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </Panel>
    );
}

function Students({ students }) {
    const { shown, pager } = usePaged(students, 10, 'students');
    return (
        <Panel title={`Students (${students.length})`} flush>
            {students.length ? (
                <ul className="divide-y divide-border">
                    {shown.map((s) => (
                        <li key={s.url} className="flex items-center gap-3 px-5 py-2.5">
                            <Avatar src={s.photo} name={s.name} size="md" />
                            <div className="min-w-0 flex-1">
                                <div className="truncate font-medium">{s.name}</div>
                                <div className="text-xs text-fg-muted">{s.adm_no}</div>
                            </div>
                            <Button size="xs" asChild>
                                <a href={s.url}>View results</a>
                            </Button>
                        </li>
                    ))}
                </ul>
            ) : (
                <EmptyState compact title="No students in this class" />
            )}
            {pager}
        </Panel>
    );
}

/** Email every student's report sheet in this class to their parents. */
function EmailClass({ url, count }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const send = async () => {
        setBusy(true);
        const r = await submitForm(url, {});
        setBusy(false);
        setOpen(false);
        r.ok ? toast.success(r.message) : toast.error(r.message);
    };
    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                <Mail />
                Email reports to class
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={(o) => !busy && setOpen(o)}
                title={`Email ${count} report sheets?`}
                description="Each student's report sheet is emailed to their parents as a PDF, with an SMS to say it has been sent."
                confirmLabel="Send reports"
                tone="primary"
                loading={busy}
                onConfirm={send}
            />
        </>
    );
}
