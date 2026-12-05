import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { Lock, Pencil, Plus, Trash2, Users, X } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader, RegistryCard, Field, fieldInput } from '@/components/app/module';
import { Button } from '@/components/ui/button';
import { ConfirmDialog, Modal } from '@/components/ui/dialog';
import { MultiSelect, Select } from '@/components/ui/select';
import { Checkbox } from '@/components/ui/checkbox';
import { submitForm } from '@/lib/http';

/** Roles and permissions: what each role can see and change. */
export default function Roles({ areas, roles, staff, bases, urls }) {
    const [editing, setEditing] = useState(null); // role being edited
    const [form, setForm] = useState({ name: '', permissions: {} });
    const [creating, setCreating] = useState(false);
    const [newRole, setNewRole] = useState({ name: '', base: '' });
    const [members, setMembers] = useState(null); // role whose members are open
    const [adding, setAdding] = useState([]);
    const [removing, setRemoving] = useState(null);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const reload = () => router.reload({ preserveScroll: true, onSuccess: (p) => setMembers((m) => (m ? p.props.roles.find((r) => r.id === m.id) ?? null : m)) });

    const send = async (url, data, method, after) => {
        setBusy(true);
        const r = await submitForm(url, data, { method });
        setBusy(false);
        if (!r.ok) {
            setErrors(r.errors ?? {});
            toast.error(r.message);
            return r;
        }
        toast.success(r.message);
        after?.(r);
        reload();
        return r;
    };

    const open = (role) => {
        setEditing(role);
        setForm({ name: role.name, permissions: { ...role.permissions } });
        setErrors({});
    };
    const level = (k) => form.permissions[k] ?? 'full';
    const setLevel = (keys, v) =>
        setForm((f) => {
            const p = { ...f.permissions };
            keys.forEach((k) => (v === 'full' ? delete p[k] : (p[k] = v)));
            return { ...f, permissions: p };
        });

    const shownAreas = (role) =>
        areas.map((a) => ({ ...a, items: a.items.filter((i) => role.reach.includes(i.key)) })).filter((a) => a.items.length);

    const summary = (r) => {
        if (r.locked) return 'Full access';
        const p = Object.values(r.permissions ?? {});
        const off = p.filter((v) => v === 'off').length;
        const view = p.filter((v) => v === 'view').length;
        return [off && `${off} off`, view && `${view} view only`].filter(Boolean).join(', ') || 'As standard';
    };

    const canFill = (r) => bases.some((b) => b.value === r.base);
    const choices = members ? staff.filter((s) => !members.members.some((m) => String(m.id) === s.value)) : [];

    return (
        <>
            <Head title="Roles and permissions" />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-6">
                <ModuleHeader
                    crumbs={['Administration', 'System', 'Roles and permissions']}
                    title="Roles and permissions"
                    aside={
                        <Button
                            variant="primary"
                            onClick={() => {
                                setNewRole({ name: '', base: '' });
                                setErrors({});
                                setCreating(true);
                            }}
                        >
                            <Plus />
                            New role
                        </Button>
                    }
                />

                <RegistryCard
                    title="Roles"
                    rows={roles}
                    searchText={(r) => `${r.name} ${r.base_name} ${r.members.map((m) => m.name).join(' ')}`}
                    exportName="roles"
                    emptyText="No roles yet."
                    columns={[
                        {
                            key: 'name',
                            header: 'Role',
                            sort: (r) => r.name,
                            exportValue: (r) => r.name,
                            cell: (r) => (
                                <span className="inline-flex items-center gap-1.5 font-semibold">
                                    {r.locked && <Lock className="size-3.5 text-fg-subtle" />}
                                    {r.name}
                                </span>
                            ),
                        },
                        { key: 'base', header: 'Based on', sort: (r) => r.base_name, exportValue: (r) => (r.builtin ? 'Built-in' : r.base_name), cell: (r) => <span className="text-sm text-fg-muted">{r.builtin ? 'Built-in' : r.base_name}</span> },
                        { key: 'members', header: 'Members', sort: (r) => r.members.length, exportValue: (r) => r.members.length, cell: (r) => r.members.length },
                        { key: 'limits', header: 'Permissions', exportValue: summary, cell: (r) => <span className="text-sm text-fg-muted">{summary(r)}</span> },
                        {
                            key: 'actions',
                            header: '',
                            headerClassName: 'w-32',
                            cell: (r) => (
                                <div className="flex justify-end gap-1">
                                    <Button size="icon-sm" variant="ghost" aria-label={`Members of ${r.name}`} onClick={() => { setAdding([]); setMembers(r); }}>
                                        <Users />
                                    </Button>
                                    {!r.locked && (
                                        <Button size="icon-sm" variant="ghost" aria-label={`Edit ${r.name}`} onClick={() => open(r)}>
                                            <Pencil />
                                        </Button>
                                    )}
                                    {!r.builtin && (
                                        <Button size="icon-sm" variant="ghost" aria-label={`Delete ${r.name}`} onClick={() => setRemoving(r)}>
                                            <Trash2 />
                                        </Button>
                                    )}
                                </div>
                            ),
                        },
                    ]}
                />
            </div>

            {/* Permissions */}
            <Modal
                open={editing !== null}
                onOpenChange={(o) => !o && !busy && setEditing(null)}
                title={editing ? editing.name : ''}
                className="max-w-3xl"
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setEditing(null)} disabled={busy}>
                            Cancel
                        </Button>
                        <Button variant="primary" loading={busy} onClick={() => send(urls.update.replace(':id', editing.id), { name: form.name, permissions: JSON.stringify(form.permissions) }, 'put', () => setEditing(null))}>
                            Save
                        </Button>
                    </>
                }
            >
                {editing && (
                    <div className="flex max-h-[62vh] flex-col gap-2 overflow-y-auto pr-1">
                        {!editing.builtin && (
                            <Field label="Name" required error={errors.name}>
                                <input className={fieldInput} value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} aria-invalid={errors.name ? true : undefined} />
                            </Field>
                        )}
                        {shownAreas(editing).map((a) => {
                            const keys = a.items.map((i) => i.key);
                            const on = keys.filter((k) => level(k) !== 'off').length;
                            const state = on === keys.length ? true : on ? 'indeterminate' : false;
                            return (
                                <div key={a.key}>
                                    <label className="flex cursor-pointer items-center gap-2.5 rounded-md px-2 py-1.5 hover:bg-muted">
                                        <Checkbox checked={state} onCheckedChange={() => setLevel(keys, state === true ? 'off' : 'full')} />
                                        <span className="text-sm font-semibold">{a.label}</span>
                                    </label>
                                    {keys.length > 1 && (
                                        <div className="ml-6">
                                            {a.items.map((i) => (
                                                <label key={i.key} className="flex cursor-pointer items-center gap-2.5 rounded-md px-2 py-1.5 hover:bg-muted">
                                                    <Checkbox checked={level(i.key) !== 'off'} onCheckedChange={(c) => setLevel([i.key], c ? 'full' : 'off')} />
                                                    <span className="text-sm">{i.label}</span>
                                                </label>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}
            </Modal>

            {/* New role */}
            <Modal
                open={creating}
                onOpenChange={(o) => !o && !busy && setCreating(false)}
                title="New role"
                footer={
                    <>
                        <Button variant="secondary" onClick={() => setCreating(false)} disabled={busy}>
                            Cancel
                        </Button>
                        <Button
                            variant="primary"
                            loading={busy}
                            onClick={() =>
                                send(urls.store, newRole, 'post', (r) => {
                                    setCreating(false);
                                    const base = roles.find((x) => x.builtin && x.base === newRole.base);
                                    if (base) open({ ...base, id: r.data.id, name: newRole.name, builtin: false, locked: false, members: [] });
                                })
                            }
                        >
                            Create
                        </Button>
                    </>
                }
            >
                <div className="flex flex-col gap-4">
                    <Field label="Name" required error={errors.name}>
                        <input className={fieldInput} value={newRole.name} onChange={(e) => setNewRole({ ...newRole, name: e.target.value })} placeholder="e.g. Stores" aria-invalid={errors.name ? true : undefined} />
                    </Field>
                    <Field label="Based on" required error={errors.base}>
                        <Select value={newRole.base} onChange={(v) => setNewRole({ ...newRole, base: v })} options={bases} />
                    </Field>
                </div>
            </Modal>

            {/* Members */}
            <Modal open={members !== null} onOpenChange={(o) => !o && !busy && setMembers(null)} title={members ? `${members.name} · members` : ''} className="max-w-xl">
                {members && (
                    <div className="flex flex-col gap-4">
                        {canFill(members) && (
                            <div className="flex gap-2">
                                <MultiSelect className="flex-1" value={adding} onChange={setAdding} options={choices} placeholder="Add staff" />
                                <Button variant="primary" disabled={!adding.length} loading={busy} onClick={() => send(urls.add.replace(':id', members.id), { users: adding.join(',') }, 'post', () => setAdding([]))}>
                                    Add
                                </Button>
                            </div>
                        )}
                        <div className="max-h-[50vh] divide-y divide-border overflow-y-auto rounded-lg border border-border">
                            {members.members.map((m) => (
                                <div key={m.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                    <span>
                                        {m.name} <span className="text-fg-subtle">{m.username}</span>
                                    </span>
                                    {!members.builtin && (
                                        <Button size="icon-sm" variant="ghost" aria-label={`Remove ${m.name}`} disabled={busy} onClick={() => send(urls.remove.replace(':id', members.id), { user: m.id }, 'delete')}>
                                            <X />
                                        </Button>
                                    )}
                                </div>
                            ))}
                            {!members.members.length && <p className="p-3 text-sm text-fg-muted">No members.</p>}
                        </div>
                    </div>
                )}
            </Modal>

            <ConfirmDialog
                open={!!removing}
                onOpenChange={(o) => !o && setRemoving(null)}
                title={`Delete ${removing?.name}?`}
                confirmLabel="Delete"
                loading={busy}
                onConfirm={() => send(urls.destroy.replace(':id', removing.id), {}, 'delete', () => setRemoving(null)).then((r) => !r.ok && setRemoving(null))}
            />
        </>
    );
}

Roles.layout = withAppLayout;
