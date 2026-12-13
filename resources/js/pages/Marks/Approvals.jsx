import { Head, Link, router } from '@inertiajs/react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader, RegistryCard } from '@/components/app/module';
import { Badge } from '@/components/ui/badge';
import { Segmented } from '@/components/ui/tabs';
import { formatDate } from '@/lib/utils';

const STATUS = { draft: ['Not submitted', 'neutral'], submitted: ['Waiting', 'warning'], approved: ['Approved', 'success'], returned: ['Returned', 'danger'] };
const wide = { className: 'hidden sm:table-cell', headerClassName: 'hidden sm:table-cell' };

/** Each class's marks and where they stand with the HOD: open one to submit, check, approve or return it. */
export default function Approvals({ status, counts, rows, urls }) {
    return (
        <>
            <Head title="Marks approval" />
            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6">
                <ModuleHeader crumbs={['Examinations', 'Marks approval']} title="Marks approval" />

                <Segmented
                    value={status}
                    onChange={(v) => router.get(urls.self, { status: v }, { preserveScroll: true })}
                    options={[
                        { value: 'submitted', label: `Waiting (${counts.submitted})` },
                        { value: 'returned', label: `Returned (${counts.returned})` },
                        { value: 'draft', label: `Not submitted (${counts.draft})` },
                        { value: 'approved', label: `Approved (${counts.approved})` },
                        { value: 'all', label: `All (${counts.all})` },
                    ]}
                />

                <RegistryCard
                    title="Classes"
                    rows={rows}
                    searchText={(r) => `${r.class} ${r.exam} ${r.teacher ?? ''}`}
                    exportName="marks-approval"
                    emptyText={status === 'submitted' ? 'Nothing is waiting for approval.' : 'No classes here.'}
                    columns={[
                        {
                            key: 'class',
                            header: 'Class',
                            exportValue: (r) => r.class,
                            cell: (r) => (
                                <div>
                                    <Link href={r.url} className="font-semibold hover:text-primary">
                                        {r.class}
                                    </Link>
                                    <div className="text-xs text-fg-muted sm:hidden">
                                        {r.ready} of {r.subjects} subjects complete
                                    </div>
                                </div>
                            ),
                        },
                        { key: 'exam', header: 'Exam', ...wide, sort: (r) => r.exam, exportValue: (r) => r.exam, cell: (r) => r.exam },
                        { key: 'teacher', header: 'Class teacher', ...wide, sort: (r) => r.teacher, exportValue: (r) => r.teacher, cell: (r) => r.teacher ?? '—' },
                        { key: 'students', header: 'Students', ...wide, sort: (r) => r.students, exportValue: (r) => r.students, cell: (r) => r.students },
                        {
                            key: 'ready',
                            header: 'Subjects complete',
                            ...wide,
                            sort: (r) => r.ready / Math.max(1, r.subjects),
                            exportValue: (r) => `${r.ready} of ${r.subjects}`,
                            cell: (r) => (
                                <span className={r.ready < r.subjects ? 'text-warning-fg' : 'text-success-fg'}>
                                    {r.ready} of {r.subjects}
                                </span>
                            ),
                        },
                        {
                            key: 'status',
                            header: 'Status',
                            sort: (r) => r.status,
                            exportValue: (r) => STATUS[r.status]?.[0],
                            cell: (r) => (
                                <div className="flex flex-col items-start gap-0.5">
                                    <Badge tone={STATUS[r.status]?.[1]}>{STATUS[r.status]?.[0]}</Badge>
                                    {r.returned > 0 && (
                                        <span className="text-xs text-fg-muted">
                                            {r.returned} {r.returned === 1 ? 'student' : 'students'}
                                        </span>
                                    )}
                                </div>
                            ),
                        },
                        { key: 'when', header: 'Updated', ...wide, sort: (r) => r.at, exportValue: (r) => r.at, cell: (r) => <span className="text-sm text-fg-muted">{r.at ? formatDate(r.at, 'd MMM, HH:mm') : '—'}</span> },
                        {
                            key: 'open',
                            header: '',
                            cell: (r) => (
                                <Link href={r.url} className="text-sm font-medium text-primary hover:underline">
                                    Open
                                </Link>
                            ),
                        },
                    ]}
                />
            </div>
        </>
    );
}

Approvals.layout = withAppLayout;
