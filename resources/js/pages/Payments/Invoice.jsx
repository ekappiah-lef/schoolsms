import { useMemo, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { FileText, Link2, UserRound } from 'lucide-react';
import { submitForm } from '@/lib/http';
import { withAppLayout } from '@/layouts/AppLayout';
import { PageHeader } from '@/components/app/page';
import { useConfirmAction } from '@/components/app/confirm-action';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Segmented } from '@/components/ui/tabs';
import { FeeTotals, MomoPay, PaystackPrompt, OptionalFeesInvoice, PaymentHistory, SchoolFeesInvoice, TermInvoice } from '@/components/fees/fee-statement';

/** A student's two invoices (school fees with breakdown, additional services) and payments. */
export default function PaymentsInvoice({ student, year, years, statement, invoice, termInvoice, term, nextInvoice, report, parentPhone, momoTest, urls }) {
    const [confirm, confirmDialog] = useConfirmAction();
    const reload = () => router.reload({ only: ['statement', 'invoice', 'termInvoice', 'nextInvoice'], preserveScroll: true });
    const scope = year || 'all';
    const payable = invoice?.early?.total ?? invoice?.total ?? 0;
    // The Term filter: this year's bills of one term (a fee without a term is Term 1), or the whole year.
    const termYear = year || invoice?.session;
    const isNow = !term || term === invoice?.term;
    const shown = useMemo(() => {
        const keep = (r) => !term || (r.year === termYear && Number(r.term) === term);
        const school = statement.school.records.filter(keep);
        const charges = statement.optional.charges.filter(keep);
        const sum = (rows) => ({ amount: total(rows, 'amount'), paid: total(rows, 'paid'), balance: total(rows, 'balance') });
        const s = sum(school);
        const o = sum(charges);
        return { school, charges, st: s, ot: o, all: { amount: s.amount + o.amount, paid: s.paid + o.paid, balance: s.balance + o.balance } };
    }, [statement, term, termYear]);
    const go = (params) => router.visit(`${year ? urls.year.replace(':year', year) : urls.all}?${new URLSearchParams(params)}`, { preserveScroll: true });

    const copyLink = async () => {
        try {
            await navigator.clipboard.writeText(urls.link);
            toast.success('Parent fees link copied. It works without logging in for 90 days.');
        } catch {
            window.prompt('Copy the parent fees link:', urls.link);
        }
    };

    const [sending, setSending] = useState(false);
    const sendReport = async () => {
        setSending(true);
        const r = await submitForm(urls.sendReport, {});
        setSending(false);
        r.ok ? toast.success(r.message) : toast.error(r.message);
        if (r.ok) router.reload({ only: ['report'], preserveScroll: true });
    };

    return (
        <>
            <Head title={`Payments · ${student.name}`} />
            <PageHeader
                breadcrumbs={[{ label: 'Finance' }, { label: 'Student payments', href: urls.manage }, { label: student.name }]}
                title="Payment records"
                meta={
                    <span className="inline-flex flex-wrap items-center gap-2 text-base text-fg-muted">
                        <Avatar src={student.photo} name={student.name} size="sm" />
                        <Link href={student.profile_url} className="font-medium text-fg hover:text-primary">
                            {student.name}
                        </Link>
                        · <span className="tabular">{student.adm_no}</span> · {student.class}
                        <Badge tone={student.category === 'new' ? 'primary' : 'neutral'}>{student.category === 'new' ? 'New student' : 'Continuing student'}</Badge>
                    </span>
                }
                actions={
                    <>
                        {report && (
                            <Button onClick={sendReport} loading={sending}>
                                <FileText />
                                {report.sent ? 'Resend report card' : 'Send report card'}
                            </Button>
                        )}
                        <Button onClick={copyLink}>
                            <Link2 />
                            Copy parent link
                        </Button>
                        <Button asChild>
                            <Link href={student.profile_url}>
                                <UserRound />
                                Profile
                            </Link>
                        </Button>
                    </>
                }
            />

            <div className="mb-4 flex flex-wrap items-center gap-3">
                <Segmented
                    value={String(term || 'all')}
                    onChange={(v) => go({ term: v })}
                    options={[
                        { value: '1', label: 'Term 1' },
                        { value: '2', label: 'Term 2' },
                        { value: '3', label: 'Term 3' },
                        { value: 'all', label: 'Whole year' },
                    ]}
                />
                {years.length > 1 && (
                    <Segmented
                        value={scope}
                        onChange={(v) => router.visit(`${v === 'all' ? urls.all : urls.year.replace(':year', v)}?term=all`, { preserveScroll: true })}
                        options={[{ value: 'all', label: 'All years' }, ...years.map((y) => ({ value: y, label: y }))]}
                    />
                )}
            </div>

            <div className="space-y-6">
                {isNow ? <TermInvoice invoice={invoice} sendUrl={urls.sendInvoice} /> : termYear === invoice?.session && <TermInvoice invoice={termInvoice} />}
                {!term && <TermInvoice invoice={nextInvoice} />}
                {isNow &&
                    (urls.paystack ? (
                        <PaystackPrompt url={urls.paystack} maxAmount={payable} defaultPhone={parentPhone} onPaid={reload} />
                    ) : (
                        <MomoPay url={urls.momo} maxAmount={payable} defaultPhone={parentPhone} test={momoTest} staff onPaid={reload} />
                    ))}
                <FeeTotals
                    school={term ? shown.st : statement.school.totals}
                    optional={term ? shown.ot : statement.optional.totals}
                    overall={term ? shown.all : statement.totals}
                    scopeLabel={term ? `Total Term ${term}` : year ? `Total ${year}` : 'Total, all years'}
                />
                <SchoolFeesInvoice key={`s${term}`} records={shown.school} onPaid={reload} confirm={confirm} />
                <OptionalFeesInvoice charges={shown.charges} onPaid={reload} confirm={confirm} />
                <PaymentHistory key={`h${term}`} school={shown.school} optional={shown.charges} />
            </div>
            {confirmDialog}
        </>
    );
}

const total = (rows, k) => Math.round(rows.reduce((a, r) => a + Number(r[k] || 0), 0) * 100) / 100;

PaymentsInvoice.layout = withAppLayout;
