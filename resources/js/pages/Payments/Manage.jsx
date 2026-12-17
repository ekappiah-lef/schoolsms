import { useMemo, useState } from "react";
import { Head, Link, router } from "@inertiajs/react";
import { ArrowRight, Download, Search, Wallet } from "lucide-react";
import { toast } from "sonner";
import { ConfirmDialog, Modal } from "@/components/ui/dialog";
import { submitForm } from "@/lib/http";
import { usePaged } from "@/components/app/data-table";
import { withAppLayout } from "@/layouts/AppLayout";
import { EmptyState, PageHeader, Panel } from "@/components/app/page";
import { Meter } from "@/components/app/charts";
import { Avatar } from "@/components/ui/avatar";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Combobox, Select } from "@/components/ui/select";
import { downloadCsv, useVisitState } from "@/lib/use-visit-state";
import { cn, formatMoney, formatNumber, percent } from "@/lib/utils";

export default function PaymentsManage({
    session,
    currentTerm,
    classId,
    classes,
    students,
    urls,
}) {
    const busy = useVisitState();
    const [query, setQuery] = useState("");
    const [status, setStatus] = useState("all");
    const [section, setSection] = useState("");
    const [term, setTerm] = useState(currentTerm ? String(currentTerm) : "");

    // One figure per student, as SmartSapp shows it: school fees and additional services together.
    const all = useMemo(
        () =>
            students.map((s) => {
                if (!term) {
                    return {
                        ...s,
                        invoiced: s.amount + s.optional.amount,
                        collected: s.paid + s.optional.paid,
                        owed: s.balance + s.optional.balance,
                        billed: s.items > 0 || s.optional.amount > 0,
                    };
                }
                const t = s.terms?.[term] ?? { amount: 0, paid: 0, items: 0, oAmount: 0, oPaid: 0 };
                return {
                    ...s,
                    invoiced: t.amount + t.oAmount,
                    collected: t.paid + t.oPaid,
                    owed: Math.max(t.amount - t.paid, 0) + Math.max(t.oAmount - t.oPaid, 0),
                    billed: t.items > 0 || t.oAmount > 0,
                };
            }),
        [students, term],
    );
    const sections = useMemo(() => [...new Set(all.map((s) => s.section).filter(Boolean))].sort(), [all]);

    // Selecting a class runs the existing select_class action, which also
    // creates any missing payment records for the class this year.
    const selectClass = (id) =>
        id &&
        router.post(urls.select, { my_class_id: id }, { preserveScroll: true });

    const inSection = all.filter((s) => !section || s.section === section);
    const totals = inSection.reduce(
        (a, s) => ({
            amount: a.amount + s.invoiced,
            paid: a.paid + s.collected,
            balance: a.balance + s.owed,
        }),
        { amount: 0, paid: 0, balance: 0 },
    );
    const counts = {
        owing: inSection.filter((s) => s.owed > 0).length,
        cleared: inSection.filter((s) => s.billed && s.owed === 0).length,
    };
    const rows = inSection.filter((s) => {
        if (
            query &&
            !`${s.name} ${s.adm_no}`.toLowerCase().includes(query.toLowerCase())
        )
            return false;
        if (status === "owing") return s.owed > 0;
        if (status === "cleared") return s.billed && s.owed === 0;
        return true;
    });
    const { shown, pager } = usePaged(rows, 10, "students");
    const className = classes.find((c) => c.id === classId)?.name;

    return (
        <>
            <Head title="Student payments" />
            <PageHeader
                breadcrumbs={[
                    { label: "Finance" },
                    { label: "Student payments" },
                ]}
                title="Student payments"
            />

            <div className="mb-6 flex flex-wrap items-end gap-3">
                <div className="w-full sm:w-72">
                    <label className="mb-1.5 block text-sm font-medium">
                        Class
                    </label>
                    <Combobox
                        value={classId ?? ""}
                        onChange={selectClass}
                        options={classes.map((c) => ({
                            value: c.id,
                            label: c.name,
                        }))}
                        placeholder="Choose a class"
                        clearable={false}
                    />
                </div>
                {busy && (
                    <span className="pb-2 text-sm text-fg-muted">
                        Loading class…
                    </span>
                )}
                {classId && (
                    <div className="w-40">
                        <label className="mb-1.5 block text-sm font-medium">Term</label>
                        <Select
                            value={term}
                            onChange={(v) => setTerm(v || "")}
                            clearable
                            clearLabel="All terms"
                            placeholder="All terms"
                            options={[1, 2, 3].map((t) => ({ value: String(t), label: `Term ${t}` }))}
                        />
                    </div>
                )}
                {classId && urls.sendInvoices && <SendClassInvoices url={urls.sendInvoices} className={className} count={students.length} />}
                {urls.sendAll && <SendAllBills url={urls.sendAll} />}
                {urls.reminders && <SendReminders url={urls.reminders} />}
            </div>

            {!classId ? (
                <Panel>
                    <EmptyState
                        icon={Wallet}
                        title="Choose a class to begin"
                    />
                </Panel>
            ) : (
                <div className="space-y-6">
                    <div className="panel grid divide-y divide-border sm:grid-cols-4 sm:divide-x sm:divide-y-0">
                        <Figure
                            label={`${className}${section ? ` ${section}` : ""} · invoiced`}
                            value={formatMoney(totals.amount)}
                            note={`${formatNumber(inSection.length)} students`}
                        />
                        <Figure
                            label="Collected"
                            value={formatMoney(totals.paid)}
                            note={`of ${formatMoney(totals.amount)} invoiced`}
                            tone="success"
                        />
                        <Figure
                            label="Outstanding"
                            value={formatMoney(totals.balance)}
                            note={`${counts.owing} students owing`}
                            tone={totals.balance > 0 ? "danger" : undefined}
                        />
                        <div className="px-4 py-3.5">
                            <div className="overline-label">
                                Collection progress
                            </div>
                            <div className="mt-3">
                                <Meter
                                    value={totals.paid}
                                    max={totals.amount}
                                />
                            </div>
                        </div>
                    </div>

                    <Panel
                        flush
                        title="Students"
                        actions={
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() =>
                                    downloadCsv(
                                        `fees-${className}-${session}.csv`,
                                        [
                                            {
                                                label: "Name",
                                                value: (r) => r.name,
                                            },
                                            {
                                                label: "Admission no.",
                                                value: (r) => r.adm_no,
                                            },
                                            {
                                                label: "Section",
                                                value: (r) => r.section,
                                            },
                                            {
                                                label: "Invoiced",
                                                value: (r) => r.invoiced,
                                            },
                                            {
                                                label: "Paid",
                                                value: (r) => r.collected,
                                            },
                                            {
                                                label: "Student account balance",
                                                value: (r) => r.owed,
                                            },
                                        ],
                                        rows,
                                    )
                                }
                            >
                                <Download />
                                Export
                            </Button>
                        }
                    >
                        <div className="flex flex-wrap items-center gap-2 border-b border-border px-3 py-2.5">
                            <div className="relative w-full sm:w-64">
                                <Search className="pointer-events-none absolute left-2.5 top-1/2 size-4 -translate-y-1/2 text-fg-subtle" />
                                <input
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder="Search this class…"
                                    className="h-8 w-full rounded-md border border-border bg-muted pl-8 pr-3 text-sm placeholder:text-fg-subtle focus:border-primary focus:bg-surface focus:shadow-focus focus:outline-none"
                                />
                            </div>
                            <Select
                                size="sm"
                                className="w-44"
                                value={status === "all" ? "" : status}
                                onChange={(v) => setStatus(v || "all")}
                                clearable
                                clearLabel={`All students · ${inSection.length}`}
                                placeholder={`All students · ${inSection.length}`}
                                options={[
                                    {
                                        value: "owing",
                                        label: `Owing · ${counts.owing}`,
                                    },
                                    {
                                        value: "cleared",
                                        label: `Paid · ${counts.cleared}`,
                                    },
                                ]}
                            />
                            {sections.length > 1 && (
                                <Select
                                    size="sm"
                                    className="w-52"
                                    value={section}
                                    onChange={(v) => setSection(v || "")}
                                    clearable
                                    clearLabel="All sections"
                                    placeholder="All sections"
                                    options={sections.map((x) => ({ value: x, label: x }))}
                                />
                            )}
                        </div>
                        {rows.length ? (
                            <>
                                <div className="scrollbar-thin overflow-x-auto">
                                    <table className="w-full text-left">
                                        <thead>
                                            <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                                <th className="h-9 px-4">
                                                    Student
                                                </th>
                                                <th className="hidden h-9 px-3 md:table-cell">
                                                    Section
                                                </th>
                                                <th className="h-9 px-3 text-right">
                                                    Invoiced
                                                </th>
                                                <th className="h-9 px-3 text-right">
                                                    Student account balance
                                                </th>
                                                <th className="hidden h-9 w-40 px-3 lg:table-cell">
                                                    Progress
                                                </th>
                                                <th className="h-9 px-4" />
                                            </tr>
                                        </thead>
                                        <tbody className="tabular">
                                            {shown.map((s) => (
                                                <tr
                                                    key={s.id}
                                                    className="border-b border-border last:border-0 hover:bg-muted"
                                                >
                                                    <td className="h-12 px-4">
                                                        <div className="flex items-center gap-3">
                                                            <Avatar
                                                                src={s.photo}
                                                                name={s.name}
                                                            />
                                                            <div className="min-w-0">
                                                                <Link
                                                                    href={
                                                                        `${s.invoice_url}?term=${term || "all"}`
                                                                    }
                                                                    className="block truncate font-medium hover:text-primary"
                                                                >
                                                                    {s.name}
                                                                </Link>
                                                                <div className="text-xs text-fg-muted">
                                                                    {s.adm_no}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td className="hidden px-3 text-sm text-fg-muted md:table-cell">
                                                        {s.section}
                                                    </td>
                                                    <td className="px-3 text-right">
                                                        {s.billed ? (
                                                            formatMoney(s.invoiced)
                                                        ) : (
                                                            <span className="text-fg-subtle">
                                                                No fees
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-3 text-right">
                                                        <span
                                                            className={cn(
                                                                "inline-flex items-center rounded-md px-2.5 py-1 text-sm font-medium tabular-nums text-white antialiased",
                                                                s.owed > 0 ? "bg-danger" : "bg-success",
                                                            )}
                                                        >
                                                            GHS {formatMoney(s.owed)}
                                                        </span>
                                                    </td>
                                                    <td className="hidden px-3 lg:table-cell">
                                                        <Meter
                                                            value={s.collected}
                                                            max={s.invoiced}
                                                        />
                                                    </td>
                                                    <td className="px-4 text-right">
                                                        <Button
                                                            size="xs"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={
                                                                    `${s.invoice_url}?term=${term || "all"}`
                                                                }
                                                            >
                                                                {s.owed > 0
                                                                    ? "Record payment"
                                                                    : "View"}
                                                                <ArrowRight />
                                                            </Link>
                                                        </Button>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                {pager}
                            </>
                        ) : (
                            <EmptyState compact title="No students match" />
                        )}
                    </Panel>
                </div>
            )}
        </>
    );
}

PaymentsManage.layout = withAppLayout;

function Figure({ label, value, note, tone }) {
    return (
        <div className="px-4 py-3.5">
            <div className="overline-label truncate">{label}</div>
            <div
                className={cn(
                    "tabular mt-1.5 text-xl font-semibold",
                    tone === "danger" && "text-danger-fg",
                    tone === "success" && "text-success-fg",
                )}
            >
                {value}
            </div>
        </div>
    );
}

/** Bills to every parent in the school, sent a few at a time: this term's, or next term's (at vacation). */
function SendAllBills({ url }) {
    const [open, setOpen] = useState(false);
    const [kind, setKind] = useState('next');
    const [progress, setProgress] = useState(null);
    const run = async () => {
        let offset = 0;
        const sum = { sent: 0, held: 0, not_set: 0, clear: 0, total: 0 };
        setProgress({ ...sum, next: 0 });
        for (;;) {
            const r = await submitForm(url, { kind, offset });
            if (!r.ok) {
                toast.error(r.message);
                break;
            }
            const d = r.data;
            sum.sent += d.sent;
            sum.held += d.held;
            sum.not_set += d.not_set;
            sum.clear += d.clear;
            sum.total = d.total;
            setProgress({ ...sum, next: d.next });
            if (d.done) {
                toast.success(`Bills sent for ${sum.sent} of ${sum.total} students${sum.clear ? ` (${sum.clear} owe nothing)` : ''}${sum.held ? ` (${sum.held} not sent: demo mode or no contact)` : ''}${sum.not_set ? ` (${sum.not_set}: next term's fees not set up)` : ''}.`);
                break;
            }
            offset = d.next;
        }
        setProgress(null);
        setOpen(false);
    };
    const busy = progress !== null;
    return (
        <>
            <Button onClick={() => setOpen(true)}>
                Send bills to all parents
            </Button>
            <Modal
                open={open}
                onOpenChange={(o) => !busy && setOpen(o)}
                title="Send bills to all parents"
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setOpen(false)} disabled={busy}>
                            Cancel
                        </Button>
                        <Button variant="primary" onClick={run} loading={busy}>
                            Send
                        </Button>
                    </>
                }
            >
                <div className="flex flex-col gap-2">
                    {[
                        ['next', "Next term's bill"],
                        ['current', "This term's bill"],
                    ].map(([v, label]) => (
                        <label key={v} className="flex cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-sm hover:bg-muted">
                            <input type="radio" name="bill-kind" checked={kind === v} onChange={() => setKind(v)} disabled={busy} />
                            {label}
                        </label>
                    ))}
                    {busy && (
                        <p className="tabular text-sm text-fg-muted">
                            {progress.next} / {progress.total || '…'}
                        </p>
                    )}
                </div>
            </Modal>
        </>
    );
}

/** The fees reminder now, to the parents of every student who owes (SMS and email). */
function SendReminders({ url }) {
    const [open, setOpen] = useState(false);
    const [progress, setProgress] = useState(null);
    const run = async () => {
        let offset = 0;
        const sum = { owing: 0, sent: 0, held: 0, total: 0 };
        setProgress({ ...sum, next: 0 });
        for (;;) {
            const r = await submitForm(url, { offset });
            if (!r.ok) {
                toast.error(r.message);
                break;
            }
            const d = r.data;
            sum.owing += d.owing;
            sum.sent += d.sent;
            sum.held += d.held;
            sum.total = d.total;
            setProgress({ ...sum, next: d.next });
            if (d.done) {
                toast.success(`Reminders sent to the parents of ${sum.sent} of ${sum.owing} students who owe${sum.held ? ` (${sum.held} not sent: no contact or demo mode)` : ''}.`);
                break;
            }
            offset = d.next;
        }
        setProgress(null);
        setOpen(false);
    };
    const busy = progress !== null;
    return (
        <>
            <Button onClick={() => setOpen(true)}>Send fee reminders</Button>
            <Modal
                open={open}
                onOpenChange={(o) => !busy && setOpen(o)}
                title="Send fee reminders now?"
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setOpen(false)} disabled={busy}>
                            Cancel
                        </Button>
                        <Button variant="primary" onClick={run} loading={busy}>
                            Send
                        </Button>
                    </>
                }
            >
                {busy && (
                    <p className="tabular mt-3 text-sm text-fg-muted">
                        {progress.next} / {progress.total || '…'}
                    </p>
                )}
            </Modal>
        </>
    );
}

/** Email + SMS this term's invoice (with any balance brought forward) to every parent in the class. */
function SendClassInvoices({ url, className, count }) {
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
            <Button className="ml-auto" onClick={() => setOpen(true)}>
                Send invoices to class
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={(o) => !busy && setOpen(o)}
                title={`Send invoices to ${className} parents?`}
                description={`Parents of the students who owe (out of ${count}) get this term's invoice by email and SMS, including any balance brought forward from earlier terms.`}
                confirmLabel="Send invoices"
                tone="primary"
                loading={busy}
                onConfirm={send}
            />
        </>
    );
}
