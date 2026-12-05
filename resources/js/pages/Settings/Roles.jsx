import { useEffect, useMemo, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { Lock, Plus, Trash2, X } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader, Field, fieldInput } from '@/components/app/module';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { ConfirmDialog } from '@/components/ui/dialog';
import { MultiSelect } from '@/components/ui/select';
import { submitForm } from '@/lib/http';
import { cn } from '@/lib/utils';

const NEW = 'new';

/** Roles and permissions: pick a role, tick what it can see and do. */
export default function Roles({ areas, roles, tickable, canManage, staff, urls }) {
    const [selected, setSelected] = useState(roles[0]?.id ?? null);
    const [name, setName] = useState('');
    const [ticked, setTicked] = useState([]);
    const [adding, setAdding] = useState([]);
    const [removing, setRemoving] = useState(false);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const role = selected === NEW ? { id: NEW, name: '', builtin: false, editable: true, reach: tickable, ticked: [], members: [] } : roles.find((r) => r.id === selected);

    // Load the chosen role's ticks.
    useEffect(() => {
        if (!role) return;
        setName(role.name);
        setTicked(role.ticked);
        setErrors({});
        setAdding([]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [selected, roles]);

    const shown = useMemo(() => (role && !role.builtin ? areas.map((a) => ({ ...a, items: a.items.filter((i) => tickable.includes(i.key)) })).filter((a) => a.items.length) : areas), [role, areas, tickable]);

    if (!role) return null;
    const can = (k) => role.editable && role.reach.includes(k);
    const toggle = (keys, on) => setTicked((t) => (on ? [...new Set([...t, ...keys])] : t.filter((k) => !keys.includes(k))));

    const send = async (url, data, method) => {
        setBusy(true);
        const r = await submitForm(url, data, { method });
        setBusy(false);
        if (!r.ok) {
            setErrors(r.errors ?? {});
            toast.error(r.message);
            return null;
        }
        toast.success(r.message);
        return r;
    };

    const save = async () => {
        const isNew = role.id === NEW;
        const r = await send(isNew ? urls.store : urls.update.replace(':id', role.id), { name, permissions: ticked.join(',') }, isNew ? 'post' : 'put');
        if (r) router.reload({ preserveScroll: true, onSuccess: () => isNew && setSelected(r.data.id) });
    };

    const reload = (r) => r && router.reload({ preserveScroll: true });

    return (
        <>
            <Head title="Roles and permissions" />
            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6">
                <ModuleHeader crumbs={['Administration', 'System', 'Roles and permissions']} title="Roles and permissions" />

                <div className="grid items-start gap-6 lg:grid-cols-[260px_1fr]">
                    {/* Roles */}
                    <div className="rounded-xl border border-border bg-surface p-2 shadow-card">
                        {canManage && (
                            <Button variant="primary" className="mb-2 w-full" onClick={() => setSelected(NEW)}>
                                <Plus />
                                New role
                            </Button>
                        )}
                        <nav className="flex flex-col gap-0.5">
                            {selected === NEW && <span className="rounded-lg bg-primary/10 px-3 py-2 text-sm font-semibold text-primary-hover">New role</span>}
                            {roles.map((r) => (
                                <button
                                    key={r.id}
                                    type="button"
                                    onClick={() => setSelected(r.id)}
                                    className={cn('focus-ring flex items-center justify-between gap-2 rounded-lg px-3 py-2 text-left text-sm transition-colors', r.id === selected ? 'bg-primary/10 font-semibold text-primary-hover' : 'hover:bg-muted')}
                                >
                                    <span className="inline-flex items-center gap-1.5">
                                        {!r.editable && <Lock className="size-3.5 text-fg-subtle" />}
                                        {r.name}
                                    </span>
                                    <span className="text-xs text-fg-subtle">{r.members.length}</span>
                                </button>
                            ))}
                        </nav>
                    </div>

                    {/* Permissions */}
                    <div className="rounded-xl border border-border bg-surface shadow-card">
                        <div className="flex flex-wrap items-end justify-between gap-3 border-b border-border px-5 py-4">
                            {role.builtin ? (
                                <h2 className="text-md font-semibold">{role.name}</h2>
                            ) : (
                                <div className="w-full max-w-xs">
                                    <Field label="Role name" required error={errors.name}>
                                        <input className={fieldInput} value={name} disabled={!role.editable} onChange={(e) => setName(e.target.value)} placeholder="e.g. Stores" aria-invalid={errors.name ? true : undefined} />
                                    </Field>
                                </div>
                            )}
                            {role.editable && (
                                <div className="flex gap-2">
                                    {!role.builtin && role.id !== NEW && (
                                        <Button variant="secondary" onClick={() => setRemoving(true)} disabled={busy}>
                                            <Trash2 />
                                            Delete
                                        </Button>
                                    )}
                                    <Button variant="primary" onClick={save} loading={busy}>
                                        {role.id === NEW ? 'Create role' : 'Save'}
                                    </Button>
                                </div>
                            )}
                        </div>

                        <div className="columns-1 gap-8 px-5 py-4 md:columns-2">
                            {shown.map((a) => {
                                const keys = a.items.map((i) => i.key).filter(can);
                                const on = a.items.filter((i) => ticked.includes(i.key) && role.reach.includes(i.key)).length;
                                const all = a.items.filter((i) => role.reach.includes(i.key)).length;
                                const state = all && on === all ? true : on ? 'indeterminate' : false;
                                return (
                                    <div key={a.key} className="mb-4 break-inside-avoid">
                                        <label className={cn('flex items-center gap-2.5 rounded-md px-2 py-1.5', keys.length ? 'cursor-pointer hover:bg-muted' : 'opacity-50')}>
                                            <Checkbox checked={state} disabled={!keys.length} onCheckedChange={() => toggle(keys, state !== true)} />
                                            <span className="text-sm font-semibold">{a.label}</span>
                                        </label>
                                        {a.items.length > 1 && (
                                            <div className="ml-6">
                                                {a.items.map((i) => (
                                                    <label key={i.key} className={cn('flex items-center gap-2.5 rounded-md px-2 py-1.5', can(i.key) ? 'cursor-pointer hover:bg-muted' : 'opacity-50')}>
                                                        <Checkbox checked={role.reach.includes(i.key) && ticked.includes(i.key)} disabled={!can(i.key)} onCheckedChange={(c) => toggle([i.key], !!c)} />
                                                        <span className="text-sm">{i.label}</span>
                                                    </label>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>

                        {/* Members of a school role */}
                        {!role.builtin && role.id !== NEW && (
                            <div className="border-t border-border px-5 py-4">
                                <h3 className="mb-3 text-sm font-semibold">Members</h3>
                                {canManage && (
                                    <div className="mb-3 flex gap-2">
                                        <MultiSelect className="flex-1" value={adding} onChange={setAdding} options={staff.filter((s) => !role.members.some((m) => String(m.id) === s.value))} placeholder="Add staff" />
                                        <Button variant="primary" disabled={!adding.length} loading={busy} onClick={async () => reload(await send(urls.add.replace(':id', role.id), { users: adding.join(',') }, 'post'))}>
                                            Add
                                        </Button>
                                    </div>
                                )}
                                <div className="divide-y divide-border rounded-lg border border-border">
                                    {role.members.map((m) => (
                                        <div key={m.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                            <span>
                                                {m.name} <span className="text-fg-subtle">{m.username}</span>
                                            </span>
                                            {canManage && (
                                                <Button size="icon-sm" variant="ghost" aria-label={`Remove ${m.name}`} disabled={busy} onClick={async () => reload(await send(urls.remove.replace(':id', role.id), { user: m.id }, 'delete'))}>
                                                    <X />
                                                </Button>
                                            )}
                                        </div>
                                    ))}
                                    {!role.members.length && <p className="p-3 text-sm text-fg-muted">No members.</p>}
                                </div>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            <ConfirmDialog
                open={removing}
                onOpenChange={(o) => !o && setRemoving(false)}
                title={`Delete ${role.name}?`}
                confirmLabel="Delete"
                loading={busy}
                onConfirm={async () => {
                    const r = await send(urls.destroy.replace(':id', role.id), {}, 'delete');
                    setRemoving(false);
                    if (r) router.reload({ preserveScroll: true, onSuccess: () => setSelected(roles[0]?.id ?? null) });
                }}
            />
        </>
    );
}

Roles.layout = withAppLayout;
