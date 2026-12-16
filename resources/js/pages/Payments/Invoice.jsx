import { useState } from 'react';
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
export default function PaymentsInvoice({ student, year, years, statement, invoice, nextInvoice, report, parentPhone, momoTest, urls }) {
    const [confirm, confirmDialog] = useConfirmAction();
    const reload = () => router.reload({ only: ['statement', 'invoice', 'nextInvoice'], preserveScroll: true });
    const scope = year || 'all';
    const payable = invoice?.early?.total ?? invoice?.total ?? 0;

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

            {years.length > 1 && (
                <Segmented
                    className="mb-4"
                    value={scope}
                    onChange={(v) => router.visit(v === 'all' ? urls.all : urls.year.replace(':year', v), { preserveScroll: true })}
                    options={[{ value: 'all', label: 'All years' }, ...years.map((y) => ({ value: y, label: y }))]}
                />
            )}

            <div className="space-y-6">
                <TermInvoice invoice={invoice} sendUrl={urls.sendInvoice} />
                <TermInvoice invoice={nextInvoice} />
                {urls.paystack ? (
                    <PaystackPrompt url={urls.paystack} maxAmount={payable} defaultPhone={parentPhone} onPaid={reload} />
                ) : (
                    <MomoPay url={urls.momo} maxAmount={payable} defaultPhone={parentPhone} test={momoTest} staff onPaid={reload} />
                )}
                <FeeTotals
                    school={statement.school.totals}
                    optional={statement.optional.totals}
                    overall={statement.totals}
                    scopeLabel={year ? `Total ${year}` : 'Total, all years'}
                />
                <SchoolFeesInvoice records={statement.school.records} onPaid={reload} confirm={confirm} />
                <OptionalFeesInvoice charges={statement.optional.charges} onPaid={reload} confirm={confirm} />
                <PaymentHistory school={statement.school.records} optional={statement.optional.charges} />
            </div>
            {confirmDialog}
        </>
    );
}

PaymentsInvoice.layout = withAppLayout;
