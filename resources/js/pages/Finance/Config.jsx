import { useRef, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { format } from 'date-fns';
import { Bus, CircleAlert, CircleCheck, FileText, Music2, NotebookText, Pencil, Plus, Trash2, Upload, Utensils, X } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader, RowIconButton } from '@/components/app/module';
import { EmptyState, Panel } from '@/components/app/page';
import { useConfirmAction } from '@/components/app/confirm-action';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input, Textarea } from '@/components/ui/input';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { Select } from '@/components/ui/select';
import { ConfirmDialog } from '@/components/ui/dialog';
import { DatePicker } from '@/components/ui/date-picker';
import { submitForm } from '@/lib/http';
import { cn, formatMoney } from '@/lib/utils';

const GROUP_ICONS = { feeding: Utensils, extracurricular: Music2, books: NotebookText };
const GROUP_HINTS = {
    feeding: 'e.g. Breakfast, Lunch, Fruits. Parents can pick any combination.',
    extracurricular: 'e.g. Dance, Music, Ballet.',
    books: 'Books & stationery at a fixed price.',
};

/**
 * Finance configuration: prices for additional services and bus routes, the
 * school-fee breakdowns, and what the admission notices contain.
 */
export default function FinanceConfig({ session, groups, options, routes, discounts, discountItems, early, schoolFees, notices, urls, byLevel = false, classTypes = [], termDays = '' }) {
    const [tab, setTab] = useState(() => new URLSearchParams(window.location.search).get('tab') || 'services');
    const [confirm, confirmDialog] = useConfirmAction();
    const reload = (only) => router.reload({ only, preserveScroll: true });

    const changeTab = (t) => {
        setTab(t);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', t);
        window.history.replaceState(window.history.state, '', url);
    };

    return (
        <>
            <Head title="Finance configuration" />
            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6">
                <ModuleHeader
                    crumbs={['Finance', 'Configuration']}
                    title="Finance configuration"
                    session={session}
                />

                <Tabs value={tab} onValueChange={changeTab}>
                    <TabsList className="mb-6">
                        <TabsTrigger value="services" count={options.filter((o) => o.active).length}>
                            Additional services
                        </TabsTrigger>
                        <TabsTrigger value="bus" count={routes.filter((r) => r.active).length}>
                            Bus routes
                        </TabsTrigger>
                        <TabsTrigger value="discounts" count={discounts.filter((d) => d.active).length}>
                            Discounts
                        </TabsTrigger>
                        <TabsTrigger value="fees" count={schoolFees.length}>
                            School fees
                        </TabsTrigger>
                        <TabsTrigger value="notices">Admission notices</TabsTrigger>
                    </TabsList>

                    <TabsContent value="services">
                        {byLevel && termDays !== null && <TermDays value={termDays} url={urls.termDays} />}
                        <div className="space-y-6">
                            {groups.map((g) => (
                                <OptionGroup
                                    key={g.key}
                                    group={g}
                                    rows={options.filter((o) => o.group === g.key)}
                                    urls={urls}
                                    confirm={confirm}
                                    onSaved={() => reload(['options'])}
                                    byLevel={byLevel}
                                    classTypes={classTypes}
                                />
                            ))}
                        </div>
                    </TabsContent>

                    <TabsContent value="bus">
                        <BusRoutes rows={routes} urls={urls} confirm={confirm} onSaved={() => reload(['routes'])} />
                    </TabsContent>

                    <TabsContent value="discounts">
                        <Discounts rows={discounts} items={discountItems} early={early} urls={urls} confirm={confirm} onSaved={() => reload(['discounts', 'early'])} />
                    </TabsContent>

                    <TabsContent value="fees">
                        <SchoolFees rows={schoolFees} session={session} urls={urls} />
                    </TabsContent>

                    <TabsContent value="notices">
                        <NoticeSettings notices={notices} url={urls.notices} onSaved={() => reload(['notices'])} />
                    </TabsContent>
                </Tabs>
            </div>
            {confirmDialog}
        </>
    );
}

FinanceConfig.layout = withAppLayout;

/* ------------------------------------------------------------------ */

function OptionGroup({ group, rows, urls, confirm, onSaved, byLevel = false, classTypes = [] }) {
    const Icon = GROUP_ICONS[group.key];
    const [editing, setEditing] = useState(null);
    const [adding, setAdding] = useState({ name: '', amount: '' });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);

    const save = async (row, values) => {
        const errs = {};
        if (!values.name.trim()) errs.name = 'Enter a name.';
        if (values.amount === '' || !(Number(values.amount) >= 0)) errs.amount = 'Enter a price.';
        setErrors(errs);
        if (Object.keys(errs).length) return false;
        setBusy(true);
        const payload = { group: group.key, name: values.name.trim(), amount: Number(values.amount), active: values.active === false ? 0 : 1, levels: (values.levels ?? []).join(',') };
        const r = row ? await submitForm(urls.option.replace(':id', row.id), payload, { method: 'put' }) : await submitForm(urls.options, payload);
        setBusy(false);
        if (r.ok) {
            toast.success(row ? `${payload.name} updated` : `${payload.name} added`);
            onSaved();
            return true;
        }
        setErrors(r.errors ?? {});
        toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
        return false;
    };

    return (
        <Panel
            title={
                <span className="flex items-center gap-2">
                    {Icon && <Icon className="size-4 text-fg-subtle" />}
                    {group.label}
                </span>
            }
           
            flush
        >
            <div className="overflow-x-auto">
                <table className="w-full text-left text-sm">
                    <thead>
                        <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                            <th className="h-9 px-4">Service</th>
                            {classTypes.length > 0 && <th className="h-9 w-64 px-3">Classes</th>}
                            <th className="h-9 w-40 px-3 text-right">Students this year</th>
                            <th className="h-9 w-32 px-3 text-right">Price</th>
                            <th className="h-9 w-24 px-4" />
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((o) =>
                            editing?.id === o.id ? (
                                <tr key={o.id} className="border-b border-border bg-primary-soft/20">
                                    <td colSpan={classTypes.length > 0 ? 5 : 4} className="px-4 py-3">
                                        <InlineFields values={editing} onChange={setEditing} errors={errors} />
                                        <Levels classTypes={classTypes} value={editing.levels} onChange={(levels) => setEditing({ ...editing, levels })} />
                                        <label className="mt-2 flex items-center gap-2 text-sm">
                                            <Checkbox checked={editing.active} onCheckedChange={(v) => setEditing({ ...editing, active: v === true })} />
                                            Available for new selections
                                        </label>
                                        <div className="mt-3 flex justify-end gap-2">
                                            <Button size="sm" variant="ghost" onClick={() => setEditing(null)}>
                                                Cancel
                                            </Button>
                                            <Button size="sm" variant="primary" loading={busy} onClick={async () => (await save(o, editing)) && setEditing(null)}>
                                                Save
                                            </Button>
                                        </div>
                                    </td>
                                </tr>
                            ) : (
                                <tr key={o.id} className={cn('border-b border-border last:border-0', !o.active && 'opacity-60')}>
                                    <td className="px-4 py-2.5 font-medium">
                                        {o.name}
                                        {!o.active && (
                                            <Badge className="ml-2" shape="tag">
                                                Inactive
                                            </Badge>
                                        )}
                                    </td>
                                    {classTypes.length > 0 && <td className="px-3 py-2.5 text-fg-muted">{levelNames(classTypes, o.levels) || 'All'}</td>}
                                    <td className="tabular px-3 py-2.5 text-right text-fg-muted">{o.students}</td>
                                    <td className="tabular whitespace-nowrap px-3 py-2.5 text-right font-semibold">{formatMoney(o.amount)}</td>
                                    <td className="px-4 py-2.5">
                                        <div className="flex justify-end gap-0.5">
                                            <RowIconButton icon={Pencil} title="Edit" onClick={() => setEditing({ id: o.id, name: o.name, amount: String(o.amount), active: o.active, levels: o.levels ?? [], prices: { ...(o.prices ?? {}) } })} />
                                            <RowIconButton
                                                icon={Trash2}
                                                title="Delete"
                                                tone="danger"
                                                onClick={() =>
                                                    confirm({
                                                        title: `Delete ${o.name}?`,
                                                        description: o.students
                                                            ? 'Students have been billed for this service, so it will be made inactive instead and kept on their invoices.'
                                                            : 'It will no longer be offered at admission.',
                                                        confirmLabel: o.students ? 'Make inactive' : 'Delete',
                                                        method: 'delete',
                                                        url: urls.option.replace(':id', o.id),
                                                    })
                                                }
                                            />
                                        </div>
                                    </td>
                                </tr>
                            ),
                        )}
                        {rows.length === 0 && (
                            <tr>
                                <td colSpan={5} className="px-4 py-4 text-sm text-fg-subtle">
                                    Nothing added yet.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <form
                className="border-t border-border bg-muted/40 px-4 py-3"
                onSubmit={async (e) => {
                    e.preventDefault();
                    if (await save(null, adding)) setAdding({ name: '', amount: '', levels: [] });
                }}
            >
                <InlineFields values={adding} onChange={setAdding} errors={editing ? {} : errors} placeholder={group.key === 'books' ? 'Books & stationery' : 'Name'} />
                <Levels classTypes={classTypes} value={adding.levels} onChange={(levels) => setAdding({ ...adding, levels })} />
                <div className="mt-2 flex justify-end">
                    <Button type="submit" size="sm" loading={busy && !editing}>
                        <Plus />
                        Add
                    </Button>
                </div>
            </form>
        </Panel>
    );
}

const titleCase = (s) => String(s).toLowerCase().replace(/\b\w/g, (c) => c.toUpperCase());
const levelNames = (classTypes, ids = []) => classTypes.filter((t) => ids.includes(t.id)).map((t) => titleCase(t.name)).join(', ');

/** The levels a service is offered to; none ticked = every level. */
function Levels({ classTypes, value = [], onChange }) {
    if (!classTypes.length) return null;
    return (
        <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1.5">
            {classTypes.map((t) => (
                <label key={t.id} className="flex items-center gap-1.5 text-xs">
                    <Checkbox checked={value.includes(t.id)} onCheckedChange={(v) => onChange(v === true ? [...value, t.id] : value.filter((x) => x !== t.id))} />
                    {titleCase(t.name)}
                </label>
            ))}
        </div>
    );
}

function TermDays({ value, url }) {
    const [days, setDays] = useState(value ?? '');
    const [busy, setBusy] = useState(false);
    return (
        <div className="mb-6 flex flex-wrap items-end gap-2">
            <label className="flex flex-col gap-1.5 text-sm font-medium">
                School days this term
                <Input className="tabular h-9 w-32" type="number" min={1} max={200} value={days} onChange={(e) => setDays(e.target.value)} />
            </label>
            <Button
                size="sm"
                loading={busy}
                onClick={async () => {
                    setBusy(true);
                    const r = await submitForm(url, { term_days: days }, { method: 'put' });
                    setBusy(false);
                    r.ok ? toast.success('Saved') : toast.error(r.message);
                }}
            >
                Save
            </Button>
        </div>
    );
}

function InlineFields({ values, onChange, errors, placeholder = 'Name' }) {
    return (
        <div className="grid grid-cols-[1fr_110px] gap-2">
            <div>
                <Input className="h-9" value={values.name} onChange={(e) => onChange({ ...values, name: e.target.value })} placeholder={placeholder} invalid={!!errors.name} aria-label="Name" />
                {errors.name && <p className="mt-1 text-xs text-danger-fg">{errors.name}</p>}
            </div>
            <div>
                <Input
                    className="tabular h-9 text-right"
                    type="number" step="0.01"
                    min={0}
                    inputMode="decimal"
                    value={values.amount}
                    onChange={(e) => onChange({ ...values, amount: e.target.value })}
                    placeholder="Price"
                    invalid={!!errors.amount}
                    aria-label="Price"
                />
                {errors.amount && <p className="mt-1 text-xs text-danger-fg">{errors.amount}</p>}
            </div>
        </div>
    );
}

/* ------------------------------------------------------------------ */

function BusRoutes({ rows, urls, confirm, onSaved }) {
    const empty = { name: '', amount_both: '', amount_one_way: '', active: true };
    const [form, setForm] = useState(empty);
    const [editingId, setEditingId] = useState(null);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const half = form.amount_both !== '' ? Math.round(Number(form.amount_both) * 50) / 100 : null;

    const startEdit = (r) => {
        setEditingId(r.id);
        setErrors({});
        setForm({ name: r.name, amount_both: String(r.amount_both), amount_one_way: String(r.amount_one_way), active: r.active });
    };
    const cancel = () => {
        setEditingId(null);
        setErrors({});
        setForm(empty);
    };

    const submit = async (e) => {
        e.preventDefault();
        const errs = {};
        if (!form.name.trim()) errs.name = 'Enter the location.';
        if (form.amount_both === '' || !(Number(form.amount_both) >= 0)) errs.amount_both = 'Enter the both-ways price.';
        setErrors(errs);
        if (Object.keys(errs).length) return;
        setBusy(true);
        const payload = { ...form, active: form.active ? 1 : 0 };
        const r = editingId ? await submitForm(urls.route.replace(':id', editingId), payload, { method: 'put' }) : await submitForm(urls.routes, payload);
        setBusy(false);
        if (r.ok) {
            toast.success(editingId ? `${form.name} updated` : `${form.name} added`);
            cancel();
            onSaved();
        } else {
            setErrors(r.errors ?? {});
            toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
        }
    };

    return (
        <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
            <Panel title="Bus routes" flush>
                {rows.length ? (
                    <table className="w-full text-left">
                        <thead>
                            <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                <th className="h-9 px-4">Location</th>
                                <th className="h-9 px-3 text-right">Both ways</th>
                                <th className="h-9 px-3 text-right">In or out only</th>
                                <th className="hidden h-9 px-3 text-right sm:table-cell">Students</th>
                                <th className="h-9 w-24 px-4" />
                            </tr>
                        </thead>
                        <tbody className="tabular">
                            {rows.map((r) => (
                                <tr key={r.id} className={cn('border-b border-border last:border-0', editingId === r.id && 'bg-primary-soft/30', !r.active && 'opacity-60')}>
                                    <td className="px-4 py-2.5 font-medium">
                                        {r.name}
                                        {!r.active && (
                                            <Badge className="ml-2" shape="tag">
                                                Inactive
                                            </Badge>
                                        )}
                                    </td>
                                    <td className="px-3 text-right">{formatMoney(r.amount_both)}</td>
                                    <td className="px-3 text-right">{formatMoney(r.amount_one_way)}</td>
                                    <td className="hidden px-3 text-right text-fg-muted sm:table-cell">{r.students}</td>
                                    <td className="px-4 text-right">
                                        <div className="flex justify-end gap-0.5">
                                            <RowIconButton icon={Pencil} title="Edit" onClick={() => startEdit(r)} />
                                            <RowIconButton
                                                icon={Trash2}
                                                title="Delete"
                                                tone="danger"
                                                onClick={() =>
                                                    confirm({
                                                        title: `Delete ${r.name}?`,
                                                        description: r.students
                                                            ? 'Students have been billed for this route, so it will be made inactive instead and kept on their invoices.'
                                                            : 'It will no longer be offered at admission.',
                                                        confirmLabel: r.students ? 'Make inactive' : 'Delete',
                                                        method: 'delete',
                                                        url: urls.route.replace(':id', r.id),
                                                    })
                                                }
                                            />
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <EmptyState compact icon={Bus} title="No bus routes yet" />
                )}
            </Panel>

            <form onSubmit={submit} className="panel h-fit p-5">
                <div className="mb-4 flex items-center justify-between">
                    <h3 className="text-base font-semibold">{editingId ? 'Edit route' : 'Add a route'}</h3>
                    {editingId && (
                        <Button size="icon-sm" variant="ghost" aria-label="Cancel editing" onClick={cancel}>
                            <X />
                        </Button>
                    )}
                </div>
                <div className="space-y-4">
                    <Labeled label="Location" error={errors.name}>
                        <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="e.g. Adenta" invalid={!!errors.name} />
                    </Labeled>
                    <Labeled label="Both ways (in & out)" error={errors.amount_both}>
                        <Input
                            className="tabular"
                            type="number" step="0.01"
                            min={0}
                            inputMode="decimal"
                            value={form.amount_both}
                            onChange={(e) => setForm({ ...form, amount_both: e.target.value })}
                            placeholder="e.g. 4000"
                            invalid={!!errors.amount_both}
                        />
                    </Labeled>
                    <Labeled label="One way (in only or out only)" error={errors.amount_one_way} hint={half !== null ? `Leave blank to use half: ${formatMoney(half)}` : 'Leave blank to use half the both-ways price.'}>
                        <Input
                            className="tabular"
                            type="number" step="0.01"
                            min={0}
                            inputMode="decimal"
                            value={form.amount_one_way}
                            onChange={(e) => setForm({ ...form, amount_one_way: e.target.value })}
                            placeholder={half !== null ? String(half) : 'Half'}
                        />
                    </Labeled>
                    {editingId && (
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={form.active} onCheckedChange={(v) => setForm({ ...form, active: v === true })} />
                            Available for new selections
                        </label>
                    )}
                </div>
                <Button type="submit" variant="primary" className="mt-5 w-full" loading={busy}>
                    {editingId ? 'Save route' : 'Add route'}
                </Button>
            </form>
        </div>
    );
}

const EMPTY_DISCOUNT = { name: '', kind: 'percent', rates: {}, amount: '', staff: false, next_term_only: false, active: true };

function Discounts({ rows, items, early, urls, confirm, onSaved }) {
    const [form, setForm] = useState(EMPTY_DISCOUNT);
    const [editingId, setEditingId] = useState(null);
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const bad = (v) => v !== undefined && v !== '' && !(Number(v) >= 0 && Number(v) <= 100);

    const cancel = () => {
        setEditingId(null);
        setErrors({});
        setForm(EMPTY_DISCOUNT);
    };

    const submit = async (e) => {
        e.preventDefault();
        const errs = {};
        if (!form.name.trim()) errs.name = 'Enter a name.';
        if (form.kind === 'fixed') {
            if (!(Number(form.amount) > 0)) errs.amount = 'Enter the amount.';
        } else if (Object.values(form.rates).some(bad)) errs.rates = 'Enter percentages from 0 to 100.';
        else if (!Object.values(form.rates).some((v) => Number(v) > 0)) errs.rates = 'Enter a percentage for at least one item.';
        setErrors(errs);
        if (Object.keys(errs).length) return;
        setBusy(true);
        const payload = {
            name: form.name.trim(), kind: form.kind, rates: JSON.stringify(form.kind === 'fixed' ? {} : form.rates), amount: form.kind === 'fixed' ? form.amount : '',
            staff: form.staff ? 1 : 0, next_term_only: form.next_term_only ? 1 : 0, active: form.active ? 1 : 0,
        };
        const r = editingId ? await submitForm(urls.discount.replace(':id', editingId), payload, { method: 'put' }) : await submitForm(urls.discounts, payload);
        setBusy(false);
        if (r.ok) {
            toast.success(editingId ? `${payload.name} updated` : `${payload.name} added`);
            cancel();
            onSaved();
        } else {
            setErrors(r.errors ?? {});
            toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
        }
    };

    return (
        <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
            <Panel title="Discounts" flush>
                {rows.length ? (
                    <table className="w-full text-left">
                        <thead>
                            <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                                <th className="h-9 px-4">Discount</th>
                                <th className="h-9 px-3 text-right">Off</th>
                                <th className="h-9 px-3 text-right">Students</th>
                                <th className="h-9 w-24 px-4" />
                            </tr>
                        </thead>
                        <tbody className="tabular">
                            {rows.map((d) => (
                                <tr key={d.id} className={cn('border-b border-border last:border-0', editingId === d.id && 'bg-primary-soft/30', !d.active && 'opacity-60')}>
                                    <td className="px-4 py-2.5 font-medium">
                                        {d.name}
                                        {!d.active && (
                                            <Badge className="ml-2" shape="tag">
                                                Inactive
                                            </Badge>
                                        )}
                                    </td>
                                    <td className="whitespace-nowrap px-3 text-right font-semibold">{d.label}</td>
                                    <td className="px-3 text-right text-fg-muted">{d.students}</td>
                                    <td className="px-4 text-right">
                                        <div className="flex justify-end gap-0.5">
                                            <RowIconButton
                                                icon={Pencil}
                                                title="Edit"
                                                onClick={() => {
                                                    setEditingId(d.id);
                                                    setErrors({});
                                                    setForm({
                                                        name: d.name, kind: d.kind, rates: Object.fromEntries(Object.entries(d.rates).map(([k, v]) => [k, String(v)])),
                                                        amount: d.kind === 'fixed' ? String(d.amount) : '', staff: d.staff, next_term_only: d.next_term_only, active: d.active,
                                                    });
                                                }}
                                            />
                                            <RowIconButton
                                                icon={Trash2}
                                                title="Delete"
                                                tone="danger"
                                                onClick={() =>
                                                    confirm({
                                                        title: `Delete ${d.name}?`,
                                                        description: d.students
                                                            ? `${d.students} students have this discount, so it will be made inactive instead. They keep it until their record is changed.`
                                                            : 'It will no longer be offered.',
                                                        confirmLabel: d.students ? 'Make inactive' : 'Delete',
                                                        method: 'delete',
                                                        url: urls.discount.replace(':id', d.id),
                                                    })
                                                }
                                            />
                                        </div>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                ) : (
                    <EmptyState compact title="No discounts yet" />
                )}
            </Panel>

            <div className="space-y-6">
                <form onSubmit={submit} className="panel h-fit p-5">
                    <div className="mb-4 flex items-center justify-between">
                        <h3 className="text-base font-semibold">{editingId ? 'Edit discount' : 'Add a discount'}</h3>
                        {editingId && (
                            <Button size="icon-sm" variant="ghost" aria-label="Cancel editing" onClick={cancel}>
                                <X />
                            </Button>
                        )}
                    </div>
                    <div className="space-y-4">
                        <Labeled label="Name" error={errors.name}>
                            <Input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} invalid={!!errors.name} />
                        </Labeled>
                        {form.kind === 'fixed' ? (
                            <Labeled label="Amount" error={errors.amount}>
                                <Input className="tabular" type="number" step="0.01" min={0.01} inputMode="decimal" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} invalid={!!errors.amount} />
                            </Labeled>
                        ) : (
                            <div className="flex flex-col gap-1.5">
                                <span className="text-sm font-medium">Percentage</span>
                                <div className="divide-y divide-border rounded-lg border border-border">
                                    {items.flatMap((g) => g.items).map((it) => (
                                        <label key={it.key} className="flex items-center justify-between gap-3 px-3 py-1.5 text-sm">
                                            {it.label}
                                            <input
                                                type="number"
                                                min={0}
                                                max={100}
                                                step="0.01"
                                                inputMode="decimal"
                                                aria-label={`${it.label} %`}
                                                value={form.rates[it.key] ?? ''}
                                                onChange={(e) => setForm({ ...form, rates: { ...form.rates, [it.key]: e.target.value } })}
                                                className={cn('tabular h-8 w-20 rounded-md border bg-surface px-2 text-right text-sm focus:outline-none focus:ring-2 focus:ring-primary/40', bad(form.rates[it.key]) ? 'border-danger' : 'border-border')}
                                            />
                                        </label>
                                    ))}
                                </div>
                                {errors.rates && <p className="text-xs text-danger-fg">{errors.rates}</p>}
                            </div>
                        )}
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={form.staff} onCheckedChange={(v) => setForm({ ...form, staff: v === true, next_term_only: v === true ? false : form.next_term_only })} />
                            Staff children
                        </label>
                        {!form.staff && (
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={form.next_term_only} onCheckedChange={(v) => setForm({ ...form, next_term_only: v === true })} />
                                Next term's fees only
                            </label>
                        )}
                        {editingId && (
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked={form.active} onCheckedChange={(v) => setForm({ ...form, active: v === true })} />
                                Available for new students
                            </label>
                        )}
                    </div>
                    <Button type="submit" variant="primary" className="mt-5 w-full" loading={busy}>
                        {editingId ? 'Save discount' : 'Add discount'}
                    </Button>
                </form>
                <EarlyPayment early={early} url={urls.early} onSaved={onSaved} />
            </div>
        </div>
    );
}

function EarlyPayment({ early, url, onSaved }) {
    const [form, setForm] = useState({ term: early.term, percent: early.percent ? String(early.percent) : '', pay_by: early.pay_by ?? '' });
    const [errors, setErrors] = useState({});
    const [busy, setBusy] = useState(false);
    const [asking, setAsking] = useState(false);

    const submit = async (e) => {
        e.preventDefault();
        const errs = {};
        if (!(Number(form.percent) > 0 && Number(form.percent) <= 100)) errs.percent = 'Enter a percentage up to 100.';
        if (!form.pay_by) errs.pay_by = 'Choose the last date.';
        else if (form.pay_by < format(new Date(), 'yyyy-MM-dd')) errs.pay_by = 'This date has passed.';
        setErrors(errs);
        if (Object.keys(errs).length) return;
        setBusy(true);
        const r = await submitForm(url, form);
        setBusy(false);
        if (r.ok) {
            toast.success(r.message);
            onSaved();
        } else {
            setErrors(r.errors ?? {});
            toast.error(r.errors ? Object.values(r.errors)[0] : r.message);
        }
    };
    const turnOff = async () => {
        setBusy(true);
        const r = await submitForm(url, { remove: 1 });
        setBusy(false);
        setAsking(false);
        r.ok ? toast.success(r.message) : toast.error(r.message);
        if (!r.ok) return;
        setForm((f) => ({ ...f, percent: '', pay_by: '' }));
        onSaved();
    };

    return (
        <form onSubmit={submit} className="panel h-fit p-5">
            <h3 className="mb-4 text-base font-semibold">Early payment</h3>
            <div className="space-y-4">
                <Labeled label="Term" error={errors.term}>
                    <Select value={form.term} onChange={(v) => v && setForm({ ...form, term: v })} options={early.terms} clearable={false} />
                </Labeled>
                <Labeled label="Off tuition (%)" error={errors.percent}>
                    <Input className="tabular" type="number" step="0.01" min={0.01} max={100} inputMode="decimal" value={form.percent} onChange={(e) => setForm({ ...form, percent: e.target.value })} invalid={!!errors.percent} />
                </Labeled>
                <Labeled label="Pay by" error={errors.pay_by}>
                    <DatePicker value={form.pay_by} onChange={(v) => setForm({ ...form, pay_by: v })} defaultMonth={new Date()} fromYear={new Date().getFullYear()} toYear={new Date().getFullYear() + 1} invalid={!!errors.pay_by} />
                </Labeled>
            </div>
            <Button type="submit" variant="primary" className="mt-5 w-full" loading={busy}>
                Save
            </Button>
            {early.percent ? (
                <Button type="button" className="mt-2 w-full" onClick={() => setAsking(true)}>
                    Turn off
                </Button>
            ) : null}
            <ConfirmDialog
                open={asking}
                onOpenChange={(o) => !busy && setAsking(o)}
                title="Turn off early payment?"
                description="Students who already paid early keep their discount."
                confirmLabel="Turn off"
                loading={busy}
                onConfirm={turnOff}
            />
        </form>
    );
}

function Labeled({ label, error, hint, children }) {
    return (
        <div className="flex flex-col gap-1.5">
            <label className="text-sm font-medium">{label}</label>
            {children}
            {error ? <p className="text-xs text-danger-fg">{error}</p> : null}
        </div>
    );
}

/* ------------------------------------------------------------------ */

function SchoolFees({ rows, session, urls }) {
    return (
        <Panel
            title={`School fees · ${session}`}
            flush
            actions={
                <>
                    <Button size="sm" asChild>
                        <Link href={urls.fee_setup}>Fee setup</Link>
                    </Button>
                    <Button size="sm" variant="primary" asChild>
                        <Link href={urls.fee_create}>
                            <Plus />
                            New fee
                        </Link>
                    </Button>
                </>
            }
        >
            {rows.length ? (
                <table className="w-full text-left">
                    <thead>
                        <tr className="border-b border-border bg-canvas text-2xs font-semibold uppercase text-fg-muted">
                            <th className="h-9 px-4">Fee</th>
                            <th className="h-9 px-3">Class</th>
                            <th className="h-9 px-3">Students</th>
                            <th className="h-9 px-3">Breakdown</th>
                            <th className="h-9 px-3 text-right">Amount</th>
                            <th className="h-9 w-16 px-4" />
                        </tr>
                    </thead>
                    <tbody>
                        {rows.map((f, i) => (
                            <tr key={i} className="border-b border-border last:border-0">
                                <td className="px-4 py-2.5 font-medium">{f.title}</td>
                                <td className="px-3 text-sm">{f.class}</td>
                                <td className="px-3 text-sm text-fg-muted">{f.category}</td>
                                <td className="px-3 text-sm">{f.items ? `${f.items} items` : <span className="text-warning-fg">Not itemised</span>}</td>
                                <td className="tabular px-3 text-right font-semibold">{formatMoney(f.amount)}</td>
                                <td className="px-4 text-right">
                                    <Button size="xs" variant="ghost" asChild>
                                        <Link href={f.edit_url}>Edit</Link>
                                    </Button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            ) : (
                <EmptyState compact title="No school fees for this year" />
            )}
        </Panel>
    );
}

/* ------------------------------------------------------------------ */

function NoticeSettings({ notices, url, onSaved }) {
    const [instructions, setInstructions] = useState(notices.payment_instructions ?? '');
    const [file, setFile] = useState(null);
    const [remove, setRemove] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const fileRef = useRef(null);

    const save = async () => {
        setBusy(true);
        setError(null);
        const payload = { payment_instructions: instructions, remove_policy: remove ? 1 : 0 };
        if (file) payload.policy = file;
        const r = await submitForm(url, payload);
        setBusy(false);
        if (r.ok) {
            toast.success('Admission notice settings saved');
            setFile(null);
            setRemove(false);
            onSaved();
        } else {
            setError(r.errors?.policy ?? r.errors?.payment_instructions ?? r.message);
            toast.error(r.message);
        }
    };

    return (
        <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
            <div className="space-y-6">
                <Panel title="School policy">
                    <div className="flex flex-wrap items-center gap-3">
                        <FileText className="size-5 text-fg-subtle" />
                        {file ? (
                            <span className="text-sm font-medium">{file.name} (new)</span>
                        ) : notices.policy_url && !remove ? (
                            <a href={notices.policy_url} target="_blank" rel="noreferrer" className="text-sm font-medium text-primary hover:underline">
                                {notices.policy_name}
                            </a>
                        ) : (
                            <span className="text-sm text-fg-subtle">No policy uploaded</span>
                        )}
                        <div className="ml-auto flex gap-2">
                            <input
                                ref={fileRef}
                                type="file"
                                accept=".pdf,.doc,.docx"
                                className="hidden"
                                onChange={(e) => {
                                    setFile(e.target.files?.[0] ?? null);
                                    setRemove(false);
                                    e.target.value = '';
                                }}
                            />
                            <Button size="sm" onClick={() => fileRef.current?.click()}>
                                <Upload />
                                {notices.policy_url || file ? 'Replace' : 'Upload'}
                            </Button>
                            {(notices.policy_url || file) && !remove && (
                                <Button
                                    size="sm"
                                    variant="danger-ghost"
                                    onClick={() => {
                                        setFile(null);
                                        setRemove(!!notices.policy_url);
                                    }}
                                >
                                    Remove
                                </Button>
                            )}
                        </div>
                    </div>
                </Panel>

                <Panel title="How to pay">
                    <Textarea
                        rows={6}
                        value={instructions}
                        onChange={(e) => setInstructions(e.target.value)}
                        placeholder={'e.g.\nBank: … Account name: … Account no.: …\nMobile money: 055 000 0000 (Desvy International School)\nUse the student’s admission number as the reference.'}
                    />
                </Panel>

                {error && (
                    <p className="flex items-center gap-2 text-sm text-danger-fg">
                        <CircleAlert className="size-4" />
                        {error}
                    </p>
                )}
                <div className="flex justify-end">
                    <Button variant="primary" loading={busy} onClick={save}>
                        Save notice settings
                    </Button>
                </div>
            </div>

           
        </div>
    );
}

function DeliveryRow({ ok, title, okText, badText }) {
    return (
        <li className="flex gap-3">
            {ok ? <CircleCheck className="mt-0.5 size-4 shrink-0 text-success" /> : <CircleAlert className="mt-0.5 size-4 shrink-0 text-warning" />}
            <div>
                <div className="font-medium">{title}</div>
                <p className="text-fg-muted">{ok ? okText : badText}</p>
            </div>
        </li>
    );
}
