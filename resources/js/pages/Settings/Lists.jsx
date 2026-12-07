import { useEffect, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { ChevronDown, Plus, X } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader, fieldInput } from '@/components/app/module';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/select';
import { submitForm } from '@/lib/http';
import { cn } from '@/lib/utils';

async function send(url, data) {
    const r = await submitForm(url, data, { method: 'put' });
    r.ok ? toast.success(r.message) : toast.error(r.message);
    if (r.ok) router.reload({ preserveScroll: true });
    return r.ok;
}

/** Dropdown lists: everything people pick from, kept by the school. */
export default function Lists({ designs, designLists, groups, urls }) {
    const [designId, setDesignId] = useState(designs[0]?.id ?? '');
    const design = designs.find((d) => d.id === designId);

    return (
        <>
            <Head title="Dropdown lists" />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-8">
                <ModuleHeader crumbs={['Administration', 'System', 'Dropdown lists']} title="Dropdown lists" />

                {design && (
                    <section className="flex flex-col gap-3">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <h2 className="text-md font-semibold">Report cards</h2>
                            <Select className="w-72" value={designId} onChange={setDesignId} options={designs.map((d) => ({ value: d.id, label: d.name }))} />
                        </div>
                        <div className="divide-y divide-border overflow-hidden rounded-xl border border-border bg-surface shadow-card">
                            {designLists
                                .filter((l) => l.key !== 'benchmark_options' || design.benchmarks)
                                .map((l) =>
                                    l.grouped ? (
                                        <GroupedList key={design.id + l.key} label={l.label} groups={design.lists[l.key]} onSave={(g) => send(urls.design, { design: design.id, field: l.key, items: JSON.stringify(g) })} />
                                    ) : (
                                        <FlatList key={design.id + l.key} label={l.label} items={design.lists[l.key]} onSave={(items) => send(urls.design, { design: design.id, field: l.key, items: JSON.stringify(items) })} />
                                    ),
                                )}
                        </div>
                    </section>
                )}

                {groups.map((g) => (
                    <section key={g.key} className="flex flex-col gap-3">
                        <h2 className="text-md font-semibold">{g.label}</h2>
                        <div className="divide-y divide-border overflow-hidden rounded-xl border border-border bg-surface shadow-card">
                            {g.lists.map((l) => (
                                <FlatList key={l.key} label={l.label} items={l.items} onSave={(items) => send(urls.list, { key: l.key, items: JSON.stringify(items) })} />
                            ))}
                        </div>
                    </section>
                ))}
            </div>
        </>
    );
}

function Row({ label, count, open, onToggle, children }) {
    return (
        <div className={cn(open && 'bg-muted/30')}>
            <button type="button" onClick={onToggle} className={cn('focus-ring flex w-full items-center justify-between gap-3 px-5 py-3.5 text-left transition-colors', open ? 'border-b border-border bg-muted/60' : 'hover:bg-muted/40')}>
                <span className="flex items-center gap-3">
                    <span className="text-sm font-semibold">{label}</span>
                    <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-fg-muted">{count}</span>
                </span>
                <ChevronDown className={cn('size-4 text-fg-subtle transition-transform', open && 'rotate-180')} />
            </button>
            {open && <div className="bg-surface px-5 py-4">{children}</div>}
        </div>
    );
}

/** Items with a remove button each, and a box to add more. */
function Items({ items, onChange, multiline = false }) {
    const [text, setText] = useState('');
    const add = () => {
        const v = text.trim();
        if (!v) return;
        if (!items.some((i) => i.toLowerCase() === v.toLowerCase())) onChange([...items, v]);
        setText('');
    };
    return (
        <div className="flex flex-col gap-3">
            <div className="divide-y divide-border rounded-lg border border-border">
                {items.map((i, n) => (
                    <div key={i + n} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                        <span className="min-w-0">{i}</span>
                        <Button size="icon-sm" variant="ghost" aria-label={`Remove ${i}`} onClick={() => onChange(items.filter((_, x) => x !== n))}>
                            <X />
                        </Button>
                    </div>
                ))}
                {!items.length && <p className="p-3 text-sm text-fg-muted">Nothing yet.</p>}
            </div>
            <div className="flex gap-2">
                {multiline ? (
                    <textarea className={cn(fieldInput, 'h-16 flex-1 py-2')} value={text} onChange={(e) => setText(e.target.value)} />
                ) : (
                    <input className={cn(fieldInput, 'flex-1')} value={text} maxLength={120} onChange={(e) => setText(e.target.value)} onKeyDown={(e) => e.key === 'Enter' && (e.preventDefault(), add())} />
                )}
                <Button variant="secondary" onClick={add} disabled={!text.trim()}>
                    <Plus />
                    Add
                </Button>
            </div>
        </div>
    );
}

function FlatList({ label, items, onSave }) {
    const [open, setOpen] = useState(false);
    return (
        <Row label={label} count={items.length} open={open} onToggle={() => setOpen(!open)}>
            <Items items={items} onChange={onSave} />
        </Row>
    );
}

/** Remarks in groups (e.g. by grade): each group has a name and its remarks. */
function GroupedList({ label, groups, onSave }) {
    const [open, setOpen] = useState(false);
    const [g, setG] = useState(groups);
    const [busy, setBusy] = useState(false);
    useEffect(() => setG(groups), [groups]);
    const count = groups.reduce((n, x) => n + x.items.length, 0);
    const changed = JSON.stringify(g) !== JSON.stringify(groups);
    const set = (i, v) => setG((x) => x.map((y, n) => (n === i ? { ...y, ...v } : y)));

    return (
        <Row label={label} count={count} open={open} onToggle={() => setOpen(!open)}>
            <div className="flex flex-col gap-5">
                {g.map((grp, i) => (
                    <div key={i} className="flex flex-col gap-3 rounded-lg border border-border p-3">
                        <div className="flex items-center gap-2">
                            <input className={cn(fieldInput, 'max-w-sm font-semibold')} value={grp.label} placeholder="Group name" maxLength={60} onChange={(e) => set(i, { label: e.target.value })} />
                            <Button size="icon-sm" variant="ghost" aria-label="Remove group" onClick={() => setG((x) => x.filter((_, n) => n !== i))}>
                                <X />
                            </Button>
                        </div>
                        <Items multiline items={grp.items} onChange={(items) => set(i, { items })} />
                    </div>
                ))}
                <div className="flex justify-between gap-2">
                    <Button variant="secondary" onClick={() => setG((x) => [...x, { label: '', items: [] }])}>
                        <Plus />
                        Add group
                    </Button>
                    <Button
                        variant="primary"
                        disabled={!changed}
                        loading={busy}
                        onClick={async () => {
                            setBusy(true);
                            await onSave(g);
                            setBusy(false);
                        }}
                    >
                        Save
                    </Button>
                </div>
            </div>
        </Row>
    );
}

Lists.layout = withAppLayout;
