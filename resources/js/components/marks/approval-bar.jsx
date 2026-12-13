import { useState } from 'react';
import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import { CheckCheck, History, Undo2 } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Modal } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/input';
import { submitForm } from '@/lib/http';
import { formatDate } from '@/lib/utils';

export const APPROVAL_STATUS = {
    draft: ['Not submitted', 'neutral'],
    subject_approved: ['Subject approved by HOD', 'success'],
    submitted: ['Waiting for HOD approval', 'warning'],
    approved: ['Approved by HOD', 'success'],
    returned: ['Returned for correction', 'danger'],
};

const ASK = {
    submit: { title: 'Submit this class to the HOD?', label: 'Submit class', note: 'Note for the HOD (optional)', tone: 'primary' },
    withdraw: { title: 'Withdraw this class?', label: 'Withdraw', note: 'What will you correct? (optional)', tone: 'primary' },
    approve: { title: 'Approve this class?', label: 'Approve class', note: 'Note (optional)', tone: 'primary' },
    return: { title: 'Return for correction?', label: 'Return for correction', note: 'What needs to be corrected?', tone: 'danger', required: true },
};

/** Asks for the note of one step (submit, withdraw, approve, return) and sends it. */
export function ApprovalStep({ action, onClose, url, data = {}, name, missing = [] }) {
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const a = action ? ASK[action] : null;
    const close = () => {
        setNote('');
        onClose();
    };

    const run = async () => {
        if (a.required && !note.trim()) return toast.error('Say what needs to be corrected.');
        setBusy(true);
        const r = await submitForm(url, { action, note, ...data });
        setBusy(false);
        if (!r.ok) return toast.error(r.message);
        toast.success(r.message);
        close();
        router.reload({ preserveScroll: true });
        return undefined;
    };
    const warn = (action === 'submit' || action === 'approve') && missing.length > 0;

    return (
        <Modal
            open={!!a}
            onOpenChange={(o) => !o && !busy && close()}
            title={name ? `${name}: return for correction?` : a?.title}
            className="max-w-xl"
            footer={
                <>
                    <Button variant="secondary" onClick={close} disabled={busy}>
                        Cancel
                    </Button>
                    <Button variant={a?.tone === 'danger' ? 'danger' : 'primary'} onClick={run} loading={busy}>
                        {warn ? `${a.label} anyway` : a?.label}
                    </Button>
                </>
            }
        >
            {warn && <MissingScores missing={missing} />}
            <label className="flex flex-col gap-1.5 text-sm font-medium">
                {a?.note}
                <Textarea rows={3} value={note} onChange={(e) => setNote(e.target.value)} />
            </label>
        </Modal>
    );
}

function MissingScores({ missing }) {
    return (
        <div className="mb-4 rounded-md border border-warning/40 bg-warning-soft/50 px-3 py-2 text-sm">
            <div className="mb-1 font-semibold">Missing scores</div>
            <ul className="scrollbar-thin flex max-h-[34vh] flex-col gap-1.5 overflow-y-auto">
                {missing.map((m) => (
                    <li key={m.subject}>
                        <span className="font-medium">{m.subject}</span>{' '}
                        <span className="text-fg-muted">{m.none ? '— nothing entered' : `— ${m.students.length} ${m.students.length === 1 ? 'student' : 'students'}: ${m.students.join(', ')}`}</span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * Where a class's marks stand with the HOD (switch hod_marks_approval). On the Tabulation sheet it carries the steps for
 * the class; on a subject's marks page it shows the status only (subjectId: an HOD may reopen a subject approved earlier).
 */
export function ApprovalBar({ approval, url, subjectId = null, changes = null }) {
    const [ask, setAsk] = useState(null);
    const [showHistory, setShowHistory] = useState(false);
    const [showMissing, setShowMissing] = useState(false);
    const [label, tone] = APPROVAL_STATUS[approval.status] ?? APPROVAL_STATUS.draft;
    const missing = approval.missing ?? [];
    const returned = approval.returned ?? [];

    return (
        <div className="panel mb-4 flex flex-col gap-2 px-4 py-3">
            <div className="flex flex-wrap items-center gap-3">
                <Badge tone={tone} dot>
                    {label}
                </Badge>
                {approval.hod && <span className="text-sm text-fg-muted">HOD: {approval.hod}</span>}
                {missing.length > 0 && (
                    <button type="button" onClick={() => setShowMissing(true)} className="text-sm font-medium text-warning-fg underline-offset-2 hover:underline">
                        Missing scores in {missing.length} {missing.length === 1 ? 'subject' : 'subjects'}
                    </button>
                )}
                <div className="ml-auto flex flex-wrap gap-2">
                    {(approval.history.length > 0 || changes) && (
                        <Button size="sm" variant="ghost" onClick={() => setShowHistory(true)}>
                            <History />
                            History (Marks)
                        </Button>
                    )}
                    {approval.canWithdraw && (
                        <Button size="sm" onClick={() => setAsk('withdraw')}>
                            <Undo2 />
                            Withdraw to correct
                        </Button>
                    )}
                    {approval.canReturn && (
                        <Button size="sm" variant="danger" onClick={() => setAsk('return')}>
                            <Undo2 />
                            {subjectId ? 'Return for correction' : 'Return class'}
                        </Button>
                    )}
                    {approval.canApprove && (
                        <Button size="sm" variant="primary" onClick={() => setAsk('approve')}>
                            <CheckCheck />
                            Approve class
                        </Button>
                    )}
                    {approval.canSubmit && (
                        <Button size="sm" variant="primary" onClick={() => setAsk('submit')}>
                            Submit class to HOD
                        </Button>
                    )}
                </div>
            </div>
            {(approval.note || returned.length > 0) && (
                <div className="rounded-md bg-danger-soft px-3 py-2 text-sm text-danger-fg">
                    {approval.note && (
                        <p>
                            <span className="font-semibold">To correct:</span> {approval.note}
                        </p>
                    )}
                    {returned.map((r) => (
                        <p key={r.id}>
                            <span className="font-semibold">{r.name}:</span> {r.note}
                        </p>
                    ))}
                </div>
            )}

            <ApprovalStep action={ask} onClose={() => setAsk(null)} url={url} data={subjectId ? { subject_id: subjectId } : {}} missing={missing} />

            <Modal open={showMissing} onOpenChange={setShowMissing} title="Missing scores" className="max-w-xl">
                <MissingScores missing={missing} />
            </Modal>

            <Modal open={showHistory} onOpenChange={setShowHistory} title="History (Marks)" className="max-w-xl">
                <ol className="flex flex-col gap-3">
                    {approval.history.map((h, i) => (
                        <li key={i} className="text-sm">
                            <div className="font-medium">{h.action}</div>
                            <div className="text-xs text-fg-muted">
                                {h.by} · {formatDate(h.at, 'd MMM yyyy, HH:mm')}
                            </div>
                            {h.note && <div className="mt-0.5 text-fg-muted">{h.note}</div>}
                        </li>
                    ))}
                </ol>
                {showHistory && changes}
            </Modal>
        </div>
    );
}
