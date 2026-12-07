import { useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { ArrowLeft, Pencil, Plus, Trash2 } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { Field, ModuleHeader, fieldInput } from '@/components/app/module';
import { ComboInput } from '@/components/app/combo-input';
import { Button } from '@/components/ui/button';
import { ConfirmDialog, Modal } from '@/components/ui/dialog';
import { Select } from '@/components/ui/select';
import { submitForm } from '@/lib/http';
import { cn } from '@/lib/utils';


/** Dropdown lists: groups → lists → items, each a table. */
export default function Lists({ designs, designLists, groups, urls }) {
    const { url } = usePage();
    const q = Object.fromEntries(new URLSearchParams(url.split('?')[1] ?? ''));
    const go = (params) => router.get(url.split('?')[0], params, { preserveState: true });

    const all = [
        ...(designs.length ? [{ key: 'report', label: 'Report cards', lists: designLists.map((l) => ({ ...l, report: true })) }] : []),
        ...groups.map((g) => ({ ...g, lists: g.lists.map((l) => ({ ...l, report: false })) })),
    ];
    const group = all.find((g) => g.key === q.group);
    const list = group?.lists.find((l) => l.key === q.list);
    const design = designs.find((d) => d.id === q.design) ?? designs[0];

    const crumbs = ['Administration', 'System', 'Dropdown lists', group?.label, list?.label].filter(Boolean);

    return (
        <>
            <Head title="Dropdown lists" />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-6">
                <ModuleHeader
                    crumbs={crumbs}
                    title={list?.label ?? group?.label ?? 'Dropdown lists'}
                    aside={
                        group && (
                            <Button variant="secondary" onClick={() => go(list ? { group: group.key } : {})}>
                                <ArrowLeft />
                                Back
                            </Button>
                        )
                    }
                />

                {!group && <NameTable rows={all.map((g) => ({ key: g.key, label: g.label }))} header="Lists" onOpen={(k) => go({ group: k })} />}

                {group && !list && (
                    <NameTable
                        rows={group.lists.filter((l) => l.key !== 'benchmark_options' || designs.some((d) => d.benchmarks)).map((l) => ({ key: l.key, label: l.label }))}
                        header={group.label}
                        onOpen={(k) => go({ group: group.key, list: k })}
                    />
                )}

                {list && (
                    <ItemsTable
                        key={list.key + (list.report ? design?.id : '')}
                        list={list}
                        items={list.report ? design.lists[list.key] : list.items}
                        designs={list.report ? designs.filter((d) => list.key !== 'benchmark_options' || d.benchmarks) : null}
                        design={design}
                        onDesign={(id) => go({ group: group.key, list: list.key, design: id })}
                        save={(items) =>
                            list.report
                                ? submitForm(urls.design, { design: design.id, field: list.key, items: JSON.stringify(items) }, { method: 'put' })
                                : submitForm(urls.list, { key: list.key, items: JSON.stringify(items) }, { method: 'put' })
                        }
                    />
                )}
            </div>
        </>
    );
}

function Table({ head, children }) {
    return (
        <div className="overflow-hidden rounded-xl border border-border bg-surface shadow-card">
            <table className="w-full text-sm">
                <thead className="border-b border-border bg-muted/60 text-left text-xs font-semibold uppercase tracking-wide text-fg-muted">
                    <tr>{head}</tr>
                </thead>
                <tbody className="divide-y divide-border">{children}</tbody>
            </table>
        </div>
    );
}

function NameTable({ rows, header, onOpen }) {
    return (
        <Table
            head={
                <>
                    <th className="px-5 py-3">{header}</th>
                    <th className="w-24 px-5 py-3" />
                </>
            }
        >
            {rows.map((r) => (
                <tr key={r.key} className="cursor-pointer hover:bg-muted/40" onClick={() => onOpen(r.key)}>
                    <td className="px-5 py-3 font-medium">{r.label}</td>
                    <td className="px-5 py-2 text-right">
                        <Button size="icon-sm" variant="ghost" aria-label={`Open ${r.label}`}>
                            <Pencil />
                        </Button>
                    </td>
                </tr>
            ))}
        </Table>
    );
}

/** A list's items: number, item (and group for remarks), edit and delete. Grouped lists are kept as [{label, items}]. */
function ItemsTable({ list, items, designs, design, onDesign, save }) {
    const rows = list.grouped ? items.flatMap((g) => g.items.map((text) => ({ text, group: g.label }))) : items.map((text) => ({ text, group: '' }));
    const groupNames = list.grouped ? [...new Set(items.map((g) => g.label).filter(Boolean))] : [];
    const [editing, setEditing] = useState(null); // { index | null, text, group }
    const [removing, setRemoving] = useState(null);
    const [busy, setBusy] = useState(false);

    const store = async (next) => {
        const value = list.grouped
            ? [...new Set(next.map((r) => r.group))].map((label) => ({ label, items: next.filter((r) => r.group === label).map((r) => r.text) }))
            : next.map((r) => r.text);
        setBusy(true);
        const r = await save(value);
        setBusy(false);
        if (!r.ok) return toast.error(r.message), false;
        toast.success(r.message);
        router.reload({ preserveScroll: true });
        return true;
    };

    const submit = async () => {
        const text = editing.text.trim();
        if (!text) return;
        const row = { text, group: (editing.group ?? '').trim() };
        const next = editing.index === null ? [...rows, row] : rows.map((r, i) => (i === editing.index ? row : r));
        if ((await store(next)) !== false) setEditing(null);
    };

    return (
        <>
            <div className="flex flex-wrap items-center justify-between gap-3">
                {designs ? <Select className="w-72" value={design.id} onChange={onDesign} options={designs.map((d) => ({ value: d.id, label: d.name }))} /> : <span />}
                <Button variant="primary" onClick={() => setEditing({ index: null, text: '', group: groupNames[groupNames.length - 1] ?? '' })}>
                    <Plus />
                    Add
                </Button>
            </div>

            <Table
                head={
                    <>
                        <th className="w-14 px-5 py-3">No.</th>
                        <th className="px-3 py-3">Item</th>
                        {list.grouped && <th className="px-3 py-3">Group</th>}
                        <th className="w-28 px-5 py-3" />
                    </>
                }
            >
                {rows.map((r, i) => (
                    <tr key={i} className="hover:bg-muted/40">
                        <td className="tabular px-5 py-2.5 text-fg-subtle">{i + 1}</td>
                        <td className="px-3 py-2.5">{r.text}</td>
                        {list.grouped && <td className="px-3 py-2.5 text-fg-muted">{r.group}</td>}
                        <td className="px-5 py-1.5">
                            <div className="flex justify-end gap-1">
                                <Button size="icon-sm" variant="ghost" aria-label={`Edit ${r.text}`} onClick={() => setEditing({ index: i, ...r })}>
                                    <Pencil />
                                </Button>
                                <Button size="icon-sm" variant="ghost" aria-label={`Delete ${r.text}`} onClick={() => setRemoving(i)}>
                                    <Trash2 />
                                </Button>
                            </div>
                        </td>
                    </tr>
                ))}
                {!rows.length && (
                    <tr>
                        <td colSpan={list.grouped ? 4 : 3} className="px-5 py-4 text-fg-muted">
                            Nothing yet.
                        </td>
                    </tr>
                )}
            </Table>

            <Modal
                open={!!editing}
                onOpenChange={(o) => !o && !busy && setEditing(null)}
                title={editing?.index === null ? 'Add' : 'Edit'}
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setEditing(null)} disabled={busy}>
                            Cancel
                        </Button>
                        <Button variant="primary" onClick={submit} loading={busy} disabled={!editing?.text.trim()}>
                            Save
                        </Button>
                    </>
                }
            >
                {editing && (
                    <div className="flex flex-col gap-4">
                        <Field label="Item" required>
                            {list.grouped ? (
                                <textarea className={cn(fieldInput, 'h-24 py-2')} value={editing.text} maxLength={500} autoFocus onChange={(e) => setEditing({ ...editing, text: e.target.value })} />
                            ) : (
                                <input
                                    className={fieldInput}
                                    value={editing.text}
                                    maxLength={120}
                                    autoFocus
                                    onChange={(e) => setEditing({ ...editing, text: e.target.value })}
                                    onKeyDown={(e) => e.key === 'Enter' && submit()}
                                />
                            )}
                        </Field>
                        {list.grouped && (
                            <Field label="Group">
                                <ComboInput options={groupNames} value={editing.group} maxLength={60} onChange={(v) => setEditing({ ...editing, group: v })} />
                            </Field>
                        )}
                    </div>
                )}
            </Modal>

            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(o) => !o && setRemoving(null)}
                title={removing !== null ? `Delete “${rows[removing]?.text}”?` : ''}
                confirmLabel="Delete"
                loading={busy}
                onConfirm={async () => {
                    await store(rows.filter((_, i) => i !== removing));
                    setRemoving(null);
                }}
            />
        </>
    );
}

Lists.layout = withAppLayout;
