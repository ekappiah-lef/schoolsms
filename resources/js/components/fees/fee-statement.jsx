import { Fragment, useState } from 'react';
import { toast } from 'sonner';
import { ChevronRight, Download, FileText, MoreHorizontal, Printer, Receipt, RotateCcw, XCircle } from 'lucide-react';
import { EmptyState, Panel } from '@/components/app/page';
import { usePaged } from '@/components/app/data-table';
import { Meter } from '@/components/app/charts';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { submitForm } from '@/lib/http';
import { cn, formatDate, formatMoney } from '@/lib/utils';

const CATEGORY = { new: 'New student', old: 'Continuing student' };

export const sumRows = (rows) =>
    rows.reduce((a, r) => ({ amount: a.amount + r.amount, paid: a.paid + r.paid, balance: a.balance + r.balance }), { amount: 0, paid: 0, balance: 0 });

/** Totals for school fees, additional fees and everything together. */
/** One term's bills of a year with their totals (term 0 = the whole year, year 'all' = every year). */
export function pickTerm(statement, term, year) {
    const keep = (r) => (year === 'all' || r.year === year) && (!term || Number(r.term) === term);
    const school = statement.school.records.filter(keep);
    const charges = statement.optional.charges.filter(keep);
    const cents = (n) => Math.round(n * 100) / 100;
    const sum = (rows) => Object.fromEntries(['amount', 'paid', 'balance'].map((k) => [k, cents(rows.reduce((a, r) => a + Number(r[k] || 0), 0))]));
    const st = sum(school);
    const ot = sum(charges);
    return { school, charges, st, ot, all: { amount: cents(st.amount + ot.amount), paid: cents(st.paid + ot.paid), balance: cents(st.balance + ot.balance) } };
}

export const TERM_OPTIONS = [
    { value: '1', label: 'Term 1' },
    { value: '2', label: 'Term 2' },
    { value: '3', label: 'Term 3' },
    { value: 'all', label: 'Whole year' },
];

export function FeeTotals({ school, optional, overall, scopeLabel }) {
    return (
        <div className="panel grid divide-y divide-border md:grid-cols-3 md:divide-x md:divide-y-0">
            <TotalBlock title="School fees" t={school} />
            <TotalBlock title="Additional fees" t={optional} />
            <TotalBlock title={scopeLabel ?? 'All fees'} t={overall} strong />
        </div>
    );
}

function TotalBlock({ title, t, strong }) {
    return (
        <div className={cn('px-4 py-3.5', strong && 'bg-muted/50')}>
            <div className="flex items-center justify-between">
                <span className="overline-label">{title}</span>
                <StatusBadge t={t} />
            </div>
            <div className={cn('tabular mt-1.5 text-xl font-semibold', t.balance > 0 ? 'text-danger-fg' : 'text-success-fg')}>{formatMoney(t.balance)}</div>
            <div className="mt-2">
                <Meter value={t.paid} max={t.amount} />
            </div>
            <div className="tabular mt-1.5 flex justify-between text-xs text-fg-muted">
                <span>Paid {formatMoney(t.paid)}</span>
                <span>of {formatMoney(t.amount)}</span>
            </div>
        </div>
    );
}

export function StatusBadge({ t }) {
    if (!t.amount) return <Badge>None</Badge>;
    if (t.balance <= 0) return <Badge tone="success">Paid</Badge>;
    if (t.paid > 0) return <Badge tone="warning">Part paid</Badge>;
    return <Badge tone="danger">Not paid</Badge>;
}

/** Invoice 1: school fees, each with its itemised breakdown. */
export function SchoolFeesInvoice({ records, onPaid, confirm, actions }) {
    const [open, setOpen] = useState(() => new Set(records.length === 1 ? [records[0].id] : []));
    const toggle = (id) => setOpen((s) => {
        const n = new Set(s);
        n.has(id) ? n.delete(id) : n.add(id);
        return n;
    });
    const t = sumRows(records);
    const { shown, pager } = usePaged(records, 10, 'bills');
    const payable = records.some((r) => r.urls?.pay);

    return (
        <Panel title="School fees" flush actions={actions}>
            {!records.length ? (
                <EmptyState compact icon={Receipt} title="No school fees billed" />
            ) : (
                <div className="scrollbar-thin overflow-x-auto">
                    <table className="w-full text-left">
                        <thead>
                            <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                <th className="h-9 px-4">Fee</th>
                                <th className="h-9 px-3 text-right">Amount</th>
                                <th className="h-9 px-3 text-right">Paid</th>
                                <th className="h-9 px-3 text-right">Balance</th>
                                {payable && <th className="h-9 px-3">Record payment</th>}
                                <th className="h-9 w-12 px-4" />
                            </tr>
                        </thead>
                        <tbody className="tabular">
                            {shown.map((r) => {
                                const expanded = open.has(r.id);
                                return (
                                    <Fragment key={r.id}>
                                        <tr className="border-b border-border hover:bg-muted/60">
                                            <td className="px-4 py-3">
                                                <button
                                                    type="button"
                                                    onClick={() => toggle(r.id)}
                                                    disabled={!r.items.length && !r.discount}
                                                    aria-expanded={expanded}
                                                    className="flex items-start gap-1.5 text-left disabled:cursor-default"
                                                >
                                                    <ChevronRight className={cn('mt-0.5 size-4 shrink-0 text-fg-subtle transition-transform', expanded && 'rotate-90', !r.items.length && !r.discount && 'invisible')} />
                                                    <span>
                                                        <span className="block font-medium">{r.title}</span>
                                                        <span className="block text-xs text-fg-muted">
                                                            {r.year}
                                                            {CATEGORY[r.category] ? ` · ${CATEGORY[r.category]}` : ''}
                                                            {r.items.length ? ` · ${r.items.length} items` : ''}
                                                        </span>
                                                        {r.early && (
                                                            <span className="mt-0.5 block text-xs font-medium text-success-fg">
                                                                {formatMoney(r.early.amount)} by {r.early.by}
                                                            </span>
                                                        )}
                                                        {r.discount > 0 && (
                                                            <span className="mt-0.5 block text-xs text-success-fg">
                                                                {formatMoney(r.gross)} less {formatMoney(r.discount)} discount
                                                            </span>
                                                        )}
                                                    </span>
                                                </button>
                                            </td>
                                            <td className="px-3 text-right">{formatMoney(r.amount)}</td>
                                            <td className="px-3 text-right text-success-fg">{formatMoney(r.paid)}</td>
                                            <td className={cn('px-3 text-right font-semibold', r.balance > 0 ? 'text-danger-fg' : 'text-success-fg')}>{formatMoney(r.balance)}</td>
                                            {payable && <td className="px-3 py-2">{r.balance > 0 ? <PayInline title={r.title} balance={r.balance} early={r.early} url={r.urls.pay} onPaid={onPaid} /> : <Badge tone="success">Paid</Badge>}</td>}
                                            <td className="px-4 text-right">
                                                {r.urls && (
                                                    <RowMenu
                                                        label={r.title}
                                                        receiptUrl={r.receipts.length ? r.urls.receipt : null}
                                                        onReset={r.paid > 0 && r.urls.reset ? () => reversePayments(r.urls.reset, r.title, r.paid, onPaid) : null}
                                                        onCancel={r.paid <= 0 && r.urls.cancel ? () => cancelBill(r.urls.cancel, r.title, r.amount, onPaid) : null}
                                                        onWriteOff={r.paid > 0 && r.balance > 0 && r.urls.writeOff ? () => writeOff(r.urls.writeOff, r.title, r.balance, onPaid) : null}
                                                    />
                                                )}
                                            </td>
                                        </tr>
                                        {expanded && (
                                            <tr className="border-b border-border bg-muted/40">
                                                <td colSpan={payable ? 6 : 5} className="px-4 pb-3 pl-10 pt-1">
                                                    <ul className="max-w-sm py-1 text-sm">
                                                        {r.items.map((it, i) => (
                                                            <li key={i} className="flex justify-between gap-3 border-b border-dashed border-border py-1">
                                                                <span className="text-fg-muted">{it.name}</span>
                                                                <span>{formatMoney(it.amount)}</span>
                                                            </li>
                                                        ))}
                                                        {r.discount > 0 && (
                                                            <li className="flex justify-between gap-3 border-b border-dashed border-border py-1 text-success-fg">
                                                                <span>Discount</span>
                                                                <span>−{formatMoney(r.discount)}</span>
                                                            </li>
                                                        )}
                                                    </ul>
                                                </td>
                                            </tr>
                                        )}
                                    </Fragment>
                                );
                            })}
                        </tbody>
                        <TotalsFoot t={t} cols={payable ? 2 : 1} />
                    </table>
                    {pager}
                </div>
            )}
        </Panel>
    );
}

/** Invoice 2: additional services, each payable on its own (e.g. only the bus). */
export function OptionalFeesInvoice({ charges, onPaid, confirm }) {
    const t = sumRows(charges);
    const payable = charges.some((c) => c.urls?.pay);
    const groups = [...new Set(charges.map((c) => c.group_label))];

    return (
        <Panel title="Additional fees" flush>
            {!charges.length ? (
                <EmptyState compact icon={Receipt} title="No additional services" />
            ) : (
                <div className="scrollbar-thin overflow-x-auto">
                    <table className="w-full text-left">
                        <thead>
                            <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                <th className="h-9 px-4">Service</th>
                                <th className="h-9 px-3 text-right">Amount</th>
                                <th className="h-9 px-3 text-right">Paid</th>
                                <th className="h-9 px-3 text-right">Balance</th>
                                {payable && <th className="h-9 px-3">Record payment</th>}
                                <th className="h-9 w-12 px-4" />
                            </tr>
                        </thead>
                        <tbody className="tabular">
                            {groups.map((g) => (
                                <Fragment key={g}>
                                    <tr className="border-b border-border bg-muted/40">
                                        <td colSpan={payable ? 6 : 5} className="px-4 py-1.5 text-2xs font-semibold uppercase tracking-wide text-fg-muted">
                                            {g}
                                        </td>
                                    </tr>
                                    {charges
                                        .filter((c) => c.group_label === g)
                                        .map((c) => (
                                            <tr key={c.id} className="border-b border-border hover:bg-muted/60">
                                                <td className="px-4 py-3">
                                                    <div className="font-medium">{c.label}</div>
                                                    <div className="text-xs text-fg-muted">{c.year}</div>
                                                </td>
                                                <td className="px-3 text-right">{formatMoney(c.amount)}</td>
                                                <td className="px-3 text-right text-success-fg">{formatMoney(c.paid)}</td>
                                                <td className={cn('px-3 text-right font-semibold', c.balance > 0 ? 'text-danger-fg' : 'text-success-fg')}>{formatMoney(c.balance)}</td>
                                                {payable && <td className="px-3 py-2">{c.balance > 0 ? <PayInline title={c.label} balance={c.balance} url={c.urls.pay} onPaid={onPaid} /> : <Badge tone="success">Paid</Badge>}</td>}
                                                <td className="px-4 text-right">
                                                    {c.urls && (
                                                        <RowMenu
                                                            label={c.label}
                                                            onReset={c.urls.reset && c.paid > 0 ? () => reversePayments(c.urls.reset, c.label, c.paid, onPaid) : null}
                                                            onCancel={c.urls.cancel && c.paid <= 0 ? () => cancelBill(c.urls.cancel, c.label, c.amount, onPaid) : null}
                                                            onWriteOff={c.urls.writeOff && c.paid > 0 && c.balance > 0 ? () => writeOff(c.urls.writeOff, c.label, c.balance, onPaid) : null}
                                                        />
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                </Fragment>
                            ))}
                        </tbody>
                        <TotalsFoot t={t} cols={payable ? 2 : 1} />
                    </table>
                </div>
            )}
        </Panel>
    );
}

function TotalsFoot({ t, cols }) {
    return (
        <tfoot className="tabular">
            <tr className="border-t border-border bg-canvas text-sm font-semibold">
                <td className="px-4 py-2.5">Total</td>
                <td className="px-3 text-right">{formatMoney(t.amount)}</td>
                <td className="px-3 text-right text-success-fg">{formatMoney(t.paid)}</td>
                <td className={cn('px-3 text-right', t.balance > 0 ? 'text-danger-fg' : 'text-success-fg')}>{formatMoney(t.balance)}</td>
                <td colSpan={cols} />
            </tr>
        </tfoot>
    );
}

/**
 * Reverse every payment on a bill (administrators only). A reason is required; the receipts are kept in
 * the finance audit trail with who reversed them and why, and the bill returns to unpaid.
 */
async function reversePayments(url, label, paid, onDone) {
    const reason = window.prompt(`Reverse ${formatMoney(paid)} paid on "${label}"?\n\nThe receipts are kept in the audit trail. Give the reason:`);
    if (reason === null) return;
    if (reason.trim().length < 5) {
        toast.error('Give a reason of at least 5 characters.');
        return;
    }
    const r = await submitForm(url, { reason: reason.trim() }, { method: 'delete' });
    r.ok ? toast.success(r.message) : toast.error(r.message);
    if (r.ok) onDone?.();
}

/** Cancel a bill with nothing paid on it (accountant or super admin). Kept in the audit trail, where it can be restored. */
async function cancelBill(url, label, amount, onDone) {
    const reason = window.prompt(`Cancel the bill "${label}" (${formatMoney(amount)})?\n\nGive the reason:`);
    if (reason === null) return;
    if (reason.trim().length < 5) {
        toast.error('Give a reason of at least 5 characters.');
        return;
    }
    const r = await submitForm(url, { reason: reason.trim() }, { method: 'delete' });
    r.ok ? toast.success(r.message) : toast.error(r.message);
    if (r.ok) onDone?.();
}

/** Write off what is still owed on a bill that was partly paid; the payments stay. */
async function writeOff(url, label, balance, onDone) {
    const reason = window.prompt(`Write off ${formatMoney(balance)} still owed on "${label}"?\n\nThe payments stay. Give the reason:`);
    if (reason === null) return;
    if (reason.trim().length < 5) {
        toast.error('Give a reason of at least 5 characters.');
        return;
    }
    const r = await submitForm(url, { reason: reason.trim() });
    r.ok ? toast.success(r.message) : toast.error(r.message);
    if (r.ok) onDone?.();
}

function RowMenu({ label, receiptUrl, onReset, onCancel, onWriteOff }) {
    if (!receiptUrl && !onReset && !onCancel && !onWriteOff) return null;
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon-sm" aria-label={`Actions for ${label}`}>
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent>
                {receiptUrl && (
                    <DropdownMenuItem asChild>
                        <a href={receiptUrl} target="_blank" rel="noreferrer">
                            <Printer />
                            Print receipt
                        </a>
                    </DropdownMenuItem>
                )}
                {onReset && (
                    <DropdownMenuItem destructive onSelect={onReset}>
                        <RotateCcw />
                        Reverse payments
                    </DropdownMenuItem>
                )}
                {onWriteOff && (
                    <DropdownMenuItem destructive onSelect={onWriteOff}>
                        <XCircle />
                        Write off balance
                    </DropdownMenuItem>
                )}
                {onCancel && (
                    <DropdownMenuItem destructive onSelect={onCancel}>
                        <XCircle />
                        Cancel bill
                    </DropdownMenuItem>
                )}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Every receipt across both invoices, newest first: view, download or send each one. */
export function PaymentHistory({ school, optional }) {
    const history = [
        ...school.flatMap((r) => r.receipts.map((rc) => ({ ...rc, title: r.title, kind: 'School fees' }))),
        ...optional.flatMap((c) => c.receipts.map((rc) => ({ ...rc, title: c.label, kind: c.group_label }))),
    ].sort((a, b) => (b.date ?? '').localeCompare(a.date ?? ''));
    const { shown, pager } = usePaged(history, 10, 'payments');

    return (
        <Panel title="Payment history" flush>
            {history.length ? (
                <ul className="divide-y divide-border">
                    {shown.map((h) => (
                        <li key={h.id} className="flex items-center gap-3 px-4 py-2 text-sm">
                            <Receipt className="size-4 shrink-0 text-fg-subtle" />
                            <span className="tabular w-24 shrink-0 text-fg-muted">{formatDate(h.date, 'dd/MM/yyyy')}</span>
                            <span className="min-w-0 flex-1 truncate">
                                {h.title} <span className="text-fg-subtle">· {h.kind}</span>
                            </span>
                            <span className="tabular hidden text-xs text-fg-subtle md:block">{h.number}</span>
                            <span className="tabular font-medium">{formatMoney(h.amount)}</span>
                            <span className="tabular hidden w-28 text-right text-xs text-fg-muted sm:block">bal. {formatMoney(h.balance)}</span>
                            {h.urls ? <ReceiptMenu urls={h.urls} number={h.number} /> : <span className="w-8" />}
                        </li>
                    ))}
                </ul>
            ) : (
                <EmptyState compact icon={Receipt} title="No payments received yet" />
            )}
            {pager}
        </Panel>
    );
}

/** Email (PDF attached) and SMS a receipt to the parent. */
export async function sendReceipt(url) {
    const id = toast.loading('Sending receipt to the parent…');
    const r = await submitForm(url, {});
    if (r.ok) toast.success(r.message, { id });
    else toast.error(r.message, { id });
}

function ReceiptMenu({ urls, number }) {
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant="ghost" size="icon-sm" aria-label={`Receipt ${number}`}>
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent>
                <DropdownMenuItem asChild>
                    <a href={urls.view} target="_blank" rel="noreferrer">
                        <FileText />
                        View / print receipt
                    </a>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <a href={urls.pdf}>
                        <Download />
                        Download PDF
                    </a>
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => sendReceipt(urls.send)}>
                    Send to parent (email &amp; SMS)
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** Amount field + Pay button. The balance after payment is shown as you type. */
export const PAY_METHODS = ['Cash', 'Mobile payment', 'Bank transfer', 'Cheque'];

export function PayInline({ title, balance: owed, early, url, onPaid }) {
    const [value, setValue] = useState('');
    const [method, setMethod] = useState('Cash');
    const [txn, setTxn] = useState('');
    const today = new Date().toLocaleDateString('en-CA');
    const [paidOn, setPaidOn] = useState(today);
    const [processing, setProcessing] = useState(false);
    // Paid by the early payment date, the reduced amount clears the bill.
    const amount = Number(value);
    const balance = early && paidOn <= early.date && amount >= early.amount ? early.amount : owed;
    const full = early && paidOn <= early.date ? early.amount : owed;
    const invalid = value !== '' && (!Number.isFinite(amount) || amount < 0.01 || amount > balance || Math.abs(Math.round(amount * 100) - amount * 100) > 1e-6);
    const after = value !== '' && !invalid ? Math.round((balance - amount) * 100) / 100 : null;

    const pay = async (e) => {
        e.preventDefault();
        if (!value || invalid || !paidOn) return;
        setProcessing(true);
        const result = await submitForm(url, { amt_paid: amount, method, reference: txn.trim(), paid_on: paidOn });
        setProcessing(false);
        if (result.ok) {
            const receipt = result.data?.receipt;
            const sent = !!result.data?.sent;
            toast.success(`${formatMoney(amount)} (${method}) recorded for ${title}${sent ? '. Receipt sent to the parent' : ''}`, {
                duration: 10000,
                action: receipt && !sent ? { label: 'Send receipt', onClick: () => sendReceipt(receipt.send) } : undefined,
                cancel: receipt ? { label: 'View', onClick: () => window.open(receipt.view, '_blank') } : undefined,
            });
            setValue('');
            setTxn('');
            onPaid?.();
        } else {
            toast.error(result.errors?.amt_paid ?? result.errors?.paid_on ?? result.message);
        }
    };

    return (
        <form onSubmit={pay} className="flex min-w-[600px] items-start gap-2">
            <input
                type="date"
                value={paidOn}
                max={today}
                onChange={(e) => setPaidOn(e.target.value)}
                aria-label="Date paid"
                title="Date paid"
                required
                className="h-8 w-[132px] shrink-0 rounded-md border-0 bg-surface px-2 text-xs shadow-field focus:shadow-[0_0_0_2px_rgb(var(--primary))]"
            />
            <select
                value={method}
                onChange={(e) => setMethod(e.target.value)}
                aria-label="Payment method"
                className="h-8 w-[118px] shrink-0 rounded-md border-0 bg-surface px-2 text-xs shadow-field focus:shadow-[0_0_0_2px_rgb(var(--primary)/0.35)] focus:outline-none"
            >
                {PAY_METHODS.map((m) => (
                    <option key={m} value={m}>
                        {m}
                    </option>
                ))}
            </select>
            <input
                value={txn}
                onChange={(e) => setTxn(e.target.value)}
                maxLength={100}
                placeholder="Transaction ID"
                aria-label="Transaction ID"
                className="h-8 w-[120px] shrink-0 rounded-md border-0 bg-surface px-2.5 text-xs shadow-field placeholder:text-fg-subtle focus:shadow-[0_0_0_2px_rgb(var(--primary)/0.35)] focus:outline-none"
            />
            <div className="flex-1">
                <div className="relative">
                    <input
                        type="number" step="0.01"
                        inputMode="decimal"
                        min={0.01}
                        max={balance}
                        value={value}
                        onChange={(e) => setValue(e.target.value)}
                        placeholder="Amount"
                        aria-label={`Amount to pay for ${title}`}
                        aria-invalid={invalid || undefined}
                        className="tabular h-8 w-full rounded-md border-0 bg-surface px-2.5 pr-12 text-sm shadow-field placeholder:text-fg-subtle focus:shadow-[0_0_0_2px_rgb(var(--primary)/0.35)] focus:outline-none aria-[invalid=true]:shadow-[0_0_0_1.5px_rgb(var(--danger))]"
                    />
                    <button
                        type="button"
                        onClick={() => setValue(String(full))}
                        className="absolute right-1 top-1/2 -translate-y-1/2 rounded px-1.5 py-0.5 text-2xs font-semibold uppercase text-primary hover:bg-primary-soft"
                    >
                        Full
                    </button>
                </div>
                <div className={cn('mt-1 h-4 text-xs', invalid ? 'text-danger-fg' : 'text-fg-muted')}>
                    {invalid ? `Enter 0.01 – ${formatMoney(balance)}` : after !== null ? (after === 0 ? 'Clears this item' : `Balance after: ${formatMoney(after)}`) : ''}
                </div>
            </div>
            <Button type="submit" size="sm" variant="primary" loading={processing} disabled={!value || invalid || !paidOn}>
                Pay
            </Button>
        </form>
    );
}

/** The current term's invoice: this term's fees, any balance brought forward, and the total due now. */
export function TermInvoice({ invoice, sendUrl, billUrl, onBilled }) {
    const [sending, setSending] = useState(false);
    if (!invoice) return null;
    const itemised = !!invoice.itemised;
    const span = itemised ? 4 : 3;
    const send = async () => {
        setSending(true);
        const r = await submitForm(sendUrl, {});
        setSending(false);
        r.ok ? toast.success(r.message) : toast.error(r.message);
    };
    const bill = async () => {
        setSending(true);
        const r = await submitForm(billUrl, {});
        setSending(false);
        r.ok ? toast.success(r.message) : toast.error(r.message);
        if (r.ok) onBilled?.();
    };

    return (
        <Panel
            title={`Invoice · ${invoice.label.replace('-', ' – ')}`}
            flush
            actions={
                sendUrl ? (
                    <Button size="sm" onClick={send} disabled={sending}>
                        {sending ? 'Sending…' : 'Send to parent'}
                    </Button>
                ) : billUrl && !invoice.billed ? (
                    <Button size="sm" onClick={bill} disabled={sending}>
                        Bill school fees now
                    </Button>
                ) : null
            }
        >
            <table className="tabular w-full text-sm">
                <thead>
                    <tr className="border-b border-border bg-canvas text-left text-2xs font-semibold uppercase text-fg-muted">
                        <th className="h-9 px-4">Item</th>
                        <th className="h-9 px-3 text-right">Amount</th>
                        {itemised && <th className="h-9 px-3 text-right">Discount</th>}
                        <th className="h-9 px-3 text-right">Paid</th>
                        <th className="h-9 px-4 text-right">{itemised ? 'To pay' : 'Balance'}</th>
                    </tr>
                </thead>
                <tbody>
                    {invoice.table.map((r, i) => (
                        <Fragment key={r.label + i}>
                        {r.forward && !invoice.table[i - 1]?.forward && (
                            <tr className="border-b border-border bg-danger-soft/30">
                                <td colSpan={span + 1} className="px-4 py-1.5 text-2xs font-semibold uppercase tracking-wider text-danger-fg">
                                    Balance brought forward
                                </td>
                            </tr>
                        )}
                        <tr className={cn('border-b border-border', r.forward && 'text-danger-fg', r.subtotal && 'bg-canvas font-semibold')}>
                            <td className="px-4 py-2">{r.label}</td>
                            <td className="px-3 py-2 text-right">{r.credit ? '' : formatMoney(r.gross ?? r.amount)}</td>
                            {itemised && <td className="whitespace-nowrap px-3 py-2 text-right text-success-fg">{r.discount > 0 ? `−${formatMoney(r.discount)}` : ''}</td>}
                            <td className="px-3 py-2 text-right text-success-fg">{r.paid && !r.item ? formatMoney(r.paid) : ''}</td>
                            <td className={cn('px-4 py-2 text-right', r.credit ? 'text-success-fg' : r.balance > 0 ? 'font-medium' : 'text-fg-subtle')}>{r.credit ? `Credit ${formatMoney(r.credit)}` : r.item ? '' : formatMoney(r.balance)}</td>
                        </tr>
                        </Fragment>
                    ))}
                </tbody>
                <tfoot>
                    {invoice.credit > 0 && (
                        <tr className="border-b border-border">
                            <td colSpan={span} className="px-4 py-2 font-medium">
                                Credit
                            </td>
                            <td className="px-4 py-2 text-right font-medium text-success-fg">{formatMoney(invoice.credit)}</td>
                        </tr>
                    )}
                    {invoice.early ? (
                        <>
                            <tr className="border-b border-border">
                                <td colSpan={span} className="px-4 py-2">
                                    Early payment discount
                                </td>
                                <td className="whitespace-nowrap px-4 py-2 text-right text-success-fg">−{formatMoney(invoice.early.off)}</td>
                            </tr>
                            <tr className="border-b border-border bg-success-soft/40">
                                <td colSpan={span} className="px-4 py-3 font-semibold">
                                    Pay by {invoice.early.by}
                                </td>
                                <td className="px-4 py-3 text-right text-lg font-semibold text-success-fg">{formatMoney(invoice.early.total)}</td>
                            </tr>
                            <tr className="bg-canvas">
                                <td colSpan={span} className="px-4 py-3 font-semibold">
                                    After {invoice.early.by}
                                </td>
                                <td className="px-4 py-3 text-right font-semibold">{formatMoney(invoice.early.after)}</td>
                            </tr>
                        </>
                    ) : (
                        <tr className="bg-canvas">
                            <td colSpan={span} className="px-4 py-3 font-semibold">
                                Total due
                            </td>
                            <td className={cn('px-4 py-3 text-right text-lg font-semibold', invoice.total > 0 ? 'text-danger-fg' : 'text-success-fg')}>{formatMoney(invoice.total)}</td>
                        </tr>
                    )}
                </tfoot>
            </table>
            {typeof invoice.itemised === 'string' && <p className="border-t border-border px-4 py-2 text-xs text-fg-muted">Discount: {invoice.itemised}</p>}
        </Panel>
    );
}

/**
 * Pay (or request payment) with MTN MoMo: the payer gets a prompt on their phone and approves it
 * with their PIN; this waits for MTN's answer, then the payment is applied to the fees.
 */
/** Pay online through Paystack: the parent goes to Paystack's page (mobile money on any network, or card) and comes back. */
export function OnlinePay({ url, maxAmount, test }) {
    const [amount, setAmount] = useState(maxAmount > 0 ? String(maxAmount) : '');
    const [busy, setBusy] = useState(false);
    if (!url || maxAmount <= 0) return null;
    const pay = async (e) => {
        e.preventDefault();
        setBusy(true);
        const r = await submitForm(url, { amount: Number(amount) });
        if (!r.ok) {
            setBusy(false);
            toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
            return;
        }
        window.location.href = r.data.url;
    };
    return (
        <div className="rounded-lg border border-border bg-muted p-4 print:hidden">
            <div className="mb-3 flex items-center gap-2">
                <span className="text-sm font-semibold">Pay online</span>
                <span className="text-xs text-fg-muted">MTN MoMo · Telecel Cash · AirtelTigo Money · Card</span>
                {test && <span className="ml-auto text-2xs font-semibold uppercase text-warning-fg">Test mode</span>}
            </div>
            <form onSubmit={pay} className="flex flex-wrap items-end gap-2">
                <label className="flex flex-col gap-1 text-xs text-fg-muted">
                    Amount (GHS)
                    <input className="tabular h-9 w-36 rounded-md border border-border bg-surface px-2.5 text-sm text-fg" type="number" step="0.01" min="1" max={maxAmount} value={amount} onChange={(e) => setAmount(e.target.value)} required />
                </label>
                <Button type="submit" variant="primary" loading={busy}>
                    Pay {amount ? formatMoney(Number(amount)) : ''}
                </Button>
            </form>
        </div>
    );
}

const NETWORKS = [['mtn', 'MTN MoMo'], ['vod', 'Telecel Cash'], ['atl', 'AirtelTigo Money']];
const networkOf = (phone) => {
    const n = String(phone ?? '').replace(/\D/g, '');
    const p = (n.startsWith('233') ? `0${n.slice(3)}` : n).slice(0, 3);
    if (['024', '025', '053', '054', '055', '059'].includes(p)) return 'mtn';
    if (['020', '050'].includes(p)) return 'vod';
    if (['026', '027', '056', '057'].includes(p)) return 'atl';
    return '';
};

/** Student payments: send a payment prompt to the parent's phone through Paystack (any network). */
export function PaystackPrompt({ url, maxAmount, defaultPhone = '', onPaid }) {
    const [phone, setPhone] = useState(defaultPhone ?? '');
    const [network, setNetwork] = useState(networkOf(defaultPhone) || 'mtn');
    const [amount, setAmount] = useState(maxAmount > 0 ? String(maxAmount) : '');
    const [state, setState] = useState({ step: 'form' });
    const [otp, setOtp] = useState('');
    const [busy, setBusy] = useState(false);
    if (!url || maxAmount <= 0) return null;

    const poll = async (statusUrl, started) => {
        try {
            const j = await (await fetch(statusUrl, { headers: { Accept: 'application/json' } })).json();
            if (j.status === 'successful') {
                setState({ step: 'done', amount: j.amount });
                toast.success(`${formatMoney(j.amount)} received.`);
                onPaid?.();
                return;
            }
            if (j.status === 'failed') return setState({ step: 'failed', reason: j.reason });
        } catch {
            /* keep waiting */
        }
        if (Date.now() - started > 3 * 60 * 1000) return setState({ step: 'failed', reason: 'No answer yet. If money was taken it will show here shortly; otherwise try again.' });
        setTimeout(() => poll(statusUrl, started), 3000);
    };
    const follow = (data, urls) => {
        if (data.next.step === 'otp') return setState({ step: 'otp', text: data.next.text, ...urls });
        setState({ step: 'waiting', text: data.next.text, ...urls });
        poll(urls.status_url, Date.now());
    };
    const start = async (e) => {
        e.preventDefault();
        setBusy(true);
        const r = await submitForm(url, { phone, network, amount: Number(amount) });
        setBusy(false);
        if (!r.ok) return toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
        follow(r.data, { status_url: r.data.status_url, otp_url: r.data.otp_url });
    };
    const sendOtp = async (e) => {
        e.preventDefault();
        setBusy(true);
        const r = await submitForm(state.otp_url, { otp });
        setBusy(false);
        if (!r.ok) return toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
        follow(r.data, { status_url: state.status_url, otp_url: state.otp_url });
    };
    const field = 'h-9 rounded-md border border-border bg-surface px-2.5 text-sm text-fg';

    return (
        <div className="rounded-lg border border-border bg-muted p-4">
            <div className="mb-3 text-sm font-semibold">Send a payment prompt to the parent's phone</div>
            {state.step === 'form' && (
                <form onSubmit={start} className="flex flex-wrap items-end gap-2">
                    <label className="flex flex-col gap-1 text-xs text-fg-muted">
                        Mobile money number
                        <input className={`${field} w-44`} inputMode="tel" value={phone} onChange={(e) => { setPhone(e.target.value); const n = networkOf(e.target.value); if (n) setNetwork(n); }} required />
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-fg-muted">
                        Network
                        <select className={`${field} w-44`} value={network} onChange={(e) => setNetwork(e.target.value)}>
                            {NETWORKS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                        </select>
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-fg-muted">
                        Amount (GHS)
                        <input className={`tabular ${field} w-32`} type="number" step="0.01" min="1" max={maxAmount} value={amount} onChange={(e) => setAmount(e.target.value)} required />
                    </label>
                    <Button type="submit" variant="primary" loading={busy}>Send prompt</Button>
                </form>
            )}
            {state.step === 'otp' && (
                <form onSubmit={sendOtp} className="flex flex-wrap items-end gap-2">
                    <label className="flex flex-col gap-1 text-xs text-fg-muted">
                        {state.text || 'Code sent to the parent'}
                        <input className={`${field} w-40`} inputMode="numeric" value={otp} onChange={(e) => setOtp(e.target.value)} required />
                    </label>
                    <Button type="submit" variant="primary" loading={busy}>Continue</Button>
                </form>
            )}
            {state.step === 'waiting' && <p className="text-sm">{state.text || 'Waiting for the parent to approve on their phone…'}</p>}
            {state.step === 'done' && <p className="text-sm font-medium text-success-fg">{formatMoney(state.amount)} received.</p>}
            {state.step === 'failed' && (
                <div className="flex items-center gap-3">
                    <p className="text-sm text-danger-fg">{state.reason}</p>
                    <Button size="sm" onClick={() => setState({ step: 'form' })}>Try again</Button>
                </div>
            )}
        </div>
    );
}

export function MomoPay({ url, maxAmount, defaultPhone = '', test, onPaid, staff = false }) {
    const [phone, setPhone] = useState(defaultPhone ?? '');
    const [amount, setAmount] = useState(maxAmount > 0 ? String(maxAmount) : '');
    const [state, setState] = useState({ step: 'form' }); // form | waiting | done | failed
    const [busy, setBusy] = useState(false);
    if (!url || maxAmount <= 0) return null;

    const poll = async (statusUrl, started) => {
        try {
            const r = await fetch(statusUrl, { headers: { Accept: 'application/json' } });
            const j = await r.json();
            if (j.status === 'successful') {
                setState({ step: 'done', amount: j.amount, transaction: j.transaction });
                toast.success(`${formatMoney(j.amount)} received by MTN MoMo.`);
                onPaid?.();
                return;
            }
            if (j.status === 'failed') {
                setState({ step: 'failed', reason: j.reason });
                return;
            }
        } catch {
            /* keep waiting */
        }
        if (Date.now() - started > 3 * 60 * 1000) {
            setState({ step: 'failed', reason: 'No answer yet. If money was deducted it will show here shortly; otherwise try again.' });
            return;
        }
        setTimeout(() => poll(statusUrl, started), 3000);
    };

    const start = async (e) => {
        e.preventDefault();
        setBusy(true);
        const r = await submitForm(url, { phone, amount: Number(amount) });
        setBusy(false);
        if (!r.ok) {
            toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
            return;
        }
        setState({ step: 'waiting' });
        poll(r.data.status_url, Date.now());
    };

    return (
        <div className="rounded-lg border border-[#ffcc00] bg-[#fffbea] p-4">
            <div className="mb-3 flex items-center gap-2">
                <span className="rounded bg-[#ffcc00] px-1.5 py-0.5 text-2xs font-bold text-black">MTN MoMo</span>
                <span className="text-sm font-semibold">{staff ? 'Request payment by MoMo' : 'Pay with MTN Mobile Money'}</span>
                {test && <span className="ml-auto text-2xs font-semibold uppercase text-warning-fg">Test mode</span>}
            </div>
            {state.step === 'form' && (
                <form onSubmit={start} className="flex flex-wrap items-end gap-2">
                    <label className="flex flex-col gap-1 text-xs text-fg-muted">
                        MoMo number
                        <input className="h-9 w-44 rounded-md border border-border bg-surface px-2.5 text-sm text-fg" inputMode="tel" value={phone} onChange={(e) => setPhone(e.target.value)} placeholder="024 123 4567" required />
                    </label>
                    <label className="flex flex-col gap-1 text-xs text-fg-muted">
                        Amount (GHS)
                        <input className="tabular h-9 w-32 rounded-md border border-border bg-surface px-2.5 text-sm text-fg" type="number" step="0.01" min={0.01} max={maxAmount} value={amount} onChange={(e) => setAmount(e.target.value)} required />
                    </label>
                    <Button type="submit" variant="primary" disabled={busy}>
                        {busy ? 'Sending…' : staff ? 'Send prompt to phone' : 'Pay now'}
                    </Button>
                </form>
            )}
            {state.step === 'waiting' && <p className="text-sm">Waiting for approval on {phone}… Check the phone and enter the MoMo PIN.</p>}
            {state.step === 'done' && (
                <p className="text-sm text-success-fg">
                    Payment of {formatMoney(state.amount)} received{state.transaction ? ` (MTN ref ${state.transaction})` : ''}. It has been applied to the fees, oldest balance first.
                </p>
            )}
            {state.step === 'failed' && (
                <div className="flex flex-wrap items-center gap-3 text-sm text-danger-fg">
                    {state.reason}
                    <Button size="xs" onClick={() => setState({ step: 'form' })}>
                        Try again
                    </Button>
                </div>
            )}
        </div>
    );
}
