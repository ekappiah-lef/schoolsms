import { useEffect, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { ChevronDown, Plus, Trash2, X } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader, fieldInput } from '@/components/app/module';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { ConfirmDialog } from '@/components/ui/dialog';
import { MultiSelect } from '@/components/ui/select';
import { submitForm } from '@/lib/http';
import { cn } from '@/lib/utils';

async function send(url, data, method) {
    const r = await submitForm(url, data, { method });
    r.ok ? toast.success(r.message) : toast.error(r.errors?.name ?? r.message);
    return r.ok ? r : null;
}

/** Roles and permissions: every role on one page, each with its ticks and members. */
export default function Roles({ areas, roles, tickable, canManage, staff, urls }) {
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Roles and permissions" />
            <div className="mx-auto flex w-full max-w-5xl flex-col gap-6">
                <ModuleHeader
                    crumbs={['Administration', 'System', 'Roles and permissions']}
                    title="Roles and permissions"
                    aside={
                        canManage && (
                            <Button variant="primary" onClick={() => setAdding(true)} disabled={adding}>
                                <Plus />
                                New role
                            </Button>
                        )
                    }
                />

                <div className="overflow-hidden rounded-xl border border-border bg-surface shadow-card">
                    <RoleList areas={areas} roles={roles} tickable={tickable} canManage={canManage} staff={staff} urls={urls} adding={adding} onAdded={() => setAdding(false)} />
                </div>
            </div>
        </>
    );
}

/** The roles, one under another (also used on a school's page in the Control Centre). */
export function RoleList({ areas, roles, tickable, canManage, staff, urls, adding, onAdded }) {
    return (
        <div className="divide-y divide-border">
            {adding && (
                <RoleCard
                    role={{ id: null, name: '', builtin: false, editable: true, deletable: false, reach: tickable, ticked: [], members: [] }}
                    areas={areas}
                    tickable={tickable}
                    urls={urls}
                    onDone={onAdded}
                />
            )}
            {roles.map((r) => (
                <RoleCard key={r.id} role={r} areas={areas} tickable={tickable} canManage={canManage} staff={staff} urls={urls} />
            ))}
        </div>
    );
}

function RoleCard({ role, areas, tickable, canManage, staff = [], urls, onDone }) {
    const isNew = role.id === null;
    const [name, setName] = useState(role.name);
    const [ticked, setTicked] = useState(role.ticked);
    const [adding, setAdding] = useState([]);
    const [removing, setRemoving] = useState(false);
    const [busy, setBusy] = useState(false);
    const [open, setOpen] = useState(isNew);

    useEffect(() => {
        setName(role.name);
        setTicked(role.ticked);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [role.id, role.name, role.ticked.join(',')]);

    const shown = role.builtin ? areas : areas.map((a) => ({ ...a, items: a.items.filter((i) => tickable.includes(i.key)) })).filter((a) => a.items.length);
    const can = (k) => role.editable && role.reach.includes(k);
    const toggle = (keys, on) => setTicked((t) => (on ? [...new Set([...t, ...keys])] : t.filter((k) => !keys.includes(k))));
    const changed = isNew || ticked.length !== role.ticked.length || ticked.some((k) => !role.ticked.includes(k));

    const run = async (fn) => {
        setBusy(true);
        const r = await fn();
        setBusy(false);
        if (r) router.reload({ preserveScroll: true });
        return r;
    };

    const save = () =>
        run(() => send(isNew ? urls.store : urls.update.replace(':id', role.id), { name, permissions: ticked.join(',') }, isNew ? 'post' : 'put')).then((r) => r && onDone?.());

    return (
        <section className={cn(open && 'bg-muted/30')}>
            <div className={cn('flex flex-wrap items-center justify-between gap-3 px-5 py-3.5 transition-colors', open ? 'border-b border-border bg-muted/60' : 'hover:bg-muted/40')}>
                {isNew ? (
                    <input className={cn(fieldInput, 'max-w-xs font-semibold')} value={name} onChange={(e) => setName(e.target.value)} placeholder="Role name" autoFocus />
                ) : (
                    <button type="button" onClick={() => setOpen(!open)} className="focus-ring flex flex-1 items-center gap-3 rounded-md text-left">
                        <span className="text-sm font-semibold">{role.name}</span>
                        <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-medium text-fg-muted">{role.members.length}</span>
                    </button>
                )}
                <div className="flex items-center gap-2">
                    {isNew && (
                        <Button variant="secondary" onClick={onDone} disabled={busy}>
                            Cancel
                        </Button>
                    )}
                    {open && role.deletable && (
                        <Button variant="secondary" onClick={() => setRemoving(true)} disabled={busy}>
                            <Trash2 />
                            Delete
                        </Button>
                    )}
                    {open && role.editable && (
                        <Button variant="primary" onClick={save} loading={busy} disabled={!changed}>
                            {isNew ? 'Create role' : 'Save'}
                        </Button>
                    )}
                    {!isNew && (
                        <Button size="icon-sm" variant="ghost" aria-label={open ? `Close ${role.name}` : `Open ${role.name}`} aria-expanded={open} onClick={() => setOpen(!open)}>
                            <ChevronDown className={cn('transition-transform', open && 'rotate-180')} />
                        </Button>
                    )}
                </div>
            </div>
            {open && (
            <>

            <div className="columns-1 gap-8 bg-surface px-5 py-4 sm:columns-2 lg:columns-3">
                {shown.map((a) => {
                    const keys = a.items.map((i) => i.key).filter(can);
                    const reachable = a.items.filter((i) => role.reach.includes(i.key));
                    const on = reachable.filter((i) => ticked.includes(i.key)).length;
                    const state = reachable.length && on === reachable.length ? true : on ? 'indeterminate' : false;
                    return (
                        <div key={a.key} className="mb-3 break-inside-avoid">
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

            {!role.builtin && !isNew && (
                <div className="border-t border-border bg-surface px-5 py-4">
                    <h3 className="mb-3 text-sm font-semibold">Members</h3>
                    {canManage && (
                        <div className="mb-3 flex gap-2">
                            <MultiSelect className="flex-1" value={adding} onChange={setAdding} options={staff.filter((s) => !role.members.some((m) => String(m.id) === s.value))} placeholder="Add staff" />
                            <Button variant="primary" disabled={!adding.length} loading={busy} onClick={() => run(() => send(urls.add.replace(':id', role.id), { users: adding.join(',') }, 'post')).then((r) => r && setAdding([]))}>
                                Add
                            </Button>
                        </div>
                    )}
                    <div className="divide-y divide-border rounded-lg border border-border">
                        {role.members.map((m) => (
                            <div key={m.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                                <span>{m.name}</span>
                                {canManage && (
                                    <Button size="icon-sm" variant="ghost" aria-label={`Remove ${m.name}`} disabled={busy} onClick={() => run(() => send(urls.remove.replace(':id', role.id), { user: m.id }, 'delete'))}>
                                        <X />
                                    </Button>
                                )}
                            </div>
                        ))}
                        {!role.members.length && <p className="p-3 text-sm text-fg-muted">No members.</p>}
                    </div>
                </div>
            )}
            </>
            )}

            <ConfirmDialog
                open={removing}
                onOpenChange={(o) => !o && setRemoving(false)}
                title={`Delete ${role.name}?`}
                confirmLabel="Delete"
                loading={busy}
                onConfirm={() => run(() => send(urls.destroy.replace(':id', role.id), {}, 'delete')).then(() => setRemoving(false))}
            />
        </section>
    );
}

Roles.layout = withAppLayout;
