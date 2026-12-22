import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { toast } from 'sonner';
import { Eye, KeyRound, Pencil, Trash2, UserPlus } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { Field, InfoCallout, ModuleHeader, ModuleTabs, NativeSelect, RegistryCard, RowIconButton, SetupCard, fieldInput, useModuleTab } from '@/components/app/module';
import { useConfirmAction } from '@/components/app/confirm-action';
import { ComboInput } from '@/components/app/combo-input';
import { useResetPassword } from '@/components/app/reset-password';
import { PhotoUploader } from '@/components/app/file-uploader';
import { Avatar } from '@/components/ui/avatar';
import { Combobox } from '@/components/ui/select';
import { DatePicker } from '@/components/ui/date-picker';
import { Segmented } from '@/components/ui/tabs';
import { useModuleForm } from '@/lib/use-module-form';
import http, { submitForm } from '@/lib/http';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

// LGA is hidden and optional for now; set to true to bring it back on the staff and parent form.
const SHOW_LGA = false;

const BLANK = { user_type: '', name: '', address: '', email: '', username: '', phone: '', phone2: '', emp_date: '', dob: '', employment_type: '', job_title: '', clock_id: '', password: '', gender: '', nal_id: '', state_id: '', lga_id: '', bg_id: '', photo: null, class_sections: '' };
// When editing, the type, username, password and photo are never sent unless changed
// (an empty photo or password would overwrite the saved one).
const CONTACTS = { father_phone: "Father's phone", father_email: "Father's email", mother_phone: "Mother's phone", mother_email: "Mother's email", guardian_phone: "Guardian's phone" };
const EDIT_BLANK = { name: '', address: '', email: '', phone: '', phone2: '', emp_date: '', dob: '', clock_id: '', employment_type: '', job_title: '', gender: '', nal_id: '', state_id: '', lga_id: '', bg_id: '', class_sections: '' };

const EMPLOYMENT = { full_time: 'Full time', part_time: 'Part time' };

/** Users — Create user / Show users (UserController; JSON store & update). Students are managed under Students. */
export default function UsersIndex({ userTypes, users, jobTitles = [], options, sections = [], editing, staffView, urls }) {
    const [tab, setTab] = useModuleTab(editing ? 'create' : 'list');
    const [type, setType] = useState(() => (staffView && ['teaching', 'non_teaching'].includes(new URLSearchParams(window.location.search).get('tab')) ? new URLSearchParams(window.location.search).get('tab') : 'all'));
    const [confirm, confirmDialog] = useConfirmAction();
    const [resetPassword, resetDialog] = useResetPassword();
    const [photoError, setPhotoError] = useState(null);
    const [showPassword, setShowPassword] = useState(true);
    const what = staffView ? 'Staff member' : 'User';
    const whats = staffView ? 'Staff' : 'Users';

    const form = useModuleForm({
        initial: !editing ? BLANK : editing.type === 'parent' ? { ...EDIT_BLANK, ...Object.fromEntries(Object.keys(CONTACTS).map((k) => [k, ''])) } : EDIT_BLANK,
        editing,
        storeUrl: urls.store,
        indexUrl: urls.index,
        only: ['users'],
        onCreated: () => setTab('list'),
        validate: (d) => ({
            ...(!editing && !d.user_type ? { user_type: 'Choose the type of user.' } : {}),
            ...(d.name.trim().length < 6 ? { name: 'Enter the full name (at least 6 characters).' } : {}),
            ...(d.address.trim().length < 6 ? { address: 'Enter the address (at least 6 characters).' } : {}),
            ...(!d.gender ? { gender: 'Choose a gender.' } : {}),
            ...(!d.nal_id ? { nal_id: 'Choose a nationality.' } : {}),
            ...(!d.state_id ? { state_id: 'Choose a state.' } : {}),
            ...(d.email && !/^\S+@\S+\.\S+$/.test(d.email) ? { email: 'Enter a valid email address.' } : {}),
        }),
    });
    const lgas = useLgas(urls.lgas, SHOW_LGA ? form.data.state_id : null, editing?.lgas);
    const set = (k, v) => {
        form.set(k, v);
        if (SHOW_LGA && k === 'state_id') form.set('lga_id', '');
    };

    const typeTitle = editing ? userTypes.find((t) => t.id === form.data.user_type)?.title ?? editing.type : userTypes.find((t) => t.id === form.data.user_type)?.title;
    const canChangeType = editing?.can_change_type && userTypes.some((t) => t.id === editing.type_id);
    const counts = useMemo(() => Object.fromEntries(userTypes.map((t) => [t.title, users.filter((u) => u.type === t.title).length])), [userTypes, users]);
    const rows = type === 'all' ? users : users.filter((u) => (staffView ? u.category : u.type) === type);
    const teaching = users.filter((u) => u.category === 'teaching').length;
    const opts = (list) => list.map((o) => ({ value: o.id, label: o.name }));

    return (
        <>
            <Head title={whats} />
            <div className={cn('mx-auto flex w-full flex-col gap-6', tab === 'create' ? 'max-w-4xl' : 'max-w-7xl')}>
                <ModuleHeader crumbs={['People', whats]} title={whats} />
                <ModuleTabs value={tab} onChange={(t) => (editing && t === 'list' ? router.visit(urls.index) : setTab(t))} createLabel={what} listLabel={`Show ${whats}`} count={users.length} editing={!!editing} />

                {tab === 'create' ? (
                    <div className="flex flex-col gap-3">
                        <SetupCard
                            title={editing ? `Edit ${editing.name}` : `New ${what}`}
                           
                            icon={UserPlus}
                            onSubmit={form.submit}
                            onReset={form.reset}
                            onCancel={() => (editing ? router.visit(urls.index) : setTab('list'))}
                            submitLabel={editing ? `Save ${what}` : `Create ${what}`}
                            processing={form.processing}
                        >
                            {(!editing || canChangeType) && (
                                <Field label={editing ? 'Role' : 'Type of user'} required error={form.errors.user_type}>
                                    <NativeSelect value={form.data.user_type ?? editing?.type_id ?? ''} onChange={(v) => form.set('user_type', v)} invalid={!!form.errors.user_type}>
                                        <option value="" disabled>
                                            Select type
                                        </option>
                                        {userTypes.filter((t) => !editing || !['parent', 'student', 'super_admin'].includes(t.title)).map((t) => (
                                            <option key={t.id} value={t.id}>
                                                {t.name}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </Field>
                            )}
                            <Field label="Full name" required error={form.errors.name} span={editing ? 2 : 1}>
                                <input className={fieldInput} value={form.data.name} onChange={(e) => form.set('name', e.target.value)} placeholder="e.g., Mercy Asamoah" autoFocus />
                            </Field>
                            <Field label="Gender" required error={form.errors.gender}>
                                <NativeSelect value={form.data.gender} onChange={(v) => form.set('gender', v)} invalid={!!form.errors.gender}>
                                    <option value="" disabled>
                                        Select gender
                                    </option>
                                    <option value="Male">Male</option>
                                    <option value="Female">Female</option>
                                </NativeSelect>
                            </Field>
                            <Field label="Date of birth" error={form.errors.dob}>
                                <DatePicker value={form.data.dob} onChange={(v) => form.set('dob', v)} fromYear={1940} toYear={new Date().getFullYear() - 15} />
                            </Field>
                            <Field label="Date of employment" error={form.errors.emp_date}>
                                <DatePicker value={form.data.emp_date} onChange={(v) => form.set('emp_date', v)} fromYear={1980} />
                            </Field>
                            {typeTitle === 'non_teaching' && (
                                <Field label="Job title" error={form.errors.job_title}>
                                    <ComboInput options={jobTitles} value={form.data.job_title} onChange={(v) => form.set('job_title', v)} placeholder="e.g., Driver, Cook, Security" maxLength={60} />
                                </Field>
                            )}
                            {['teacher', 'academic_head'].includes(typeTitle) && sections.length > 0 && (
                                <Field label="Class teacher of" span={2} error={form.errors.class_sections}>
                                    <div className="flex flex-wrap gap-2">
                                        {sections.map((s) => {
                                            const picked = (form.data.class_sections || '').split(',').filter(Boolean);
                                            const on = picked.includes(s.id);
                                            return (
                                                <label key={s.id} className={cn('flex cursor-pointer items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-sm', on ? 'border-primary bg-primary-soft/60' : 'border-border')}>
                                                    <input type="checkbox" checked={on} onChange={() => form.set('class_sections', (on ? picked.filter((x) => x !== s.id) : [...picked, s.id]).join(','))} />
                                                    {s.label}
                                                </label>
                                            );
                                        })}
                                    </div>
                                </Field>
                            )}
                            {typeTitle && typeTitle !== 'parent' && (
                                <Field label="Clock-in ID" error={form.errors.clock_id}>
                                    <input className={fieldInput} value={form.data.clock_id} onChange={(e) => form.set('clock_id', e.target.value)} placeholder="Number on the clock-in device" maxLength={30} />
                                </Field>
                            )}
                            {typeTitle !== 'parent' && (
                                <Field label="Employment" error={form.errors.employment_type}>
                                    <NativeSelect value={form.data.employment_type} onChange={(v) => form.set('employment_type', v)}>
                                        <option value="">Not set</option>
                                        <option value="full_time">Full time</option>
                                        <option value="part_time">Part time</option>
                                    </NativeSelect>
                                </Field>
                            )}
                            <Field label="Phone" error={form.errors.phone}>
                                <input className={fieldInput} value={form.data.phone} onChange={(e) => form.set('phone', e.target.value)} inputMode="tel" placeholder="e.g., 0241234567" />
                            </Field>
                            <Field label="Other phone" error={form.errors.phone2}>
                                <input className={fieldInput} value={form.data.phone2} onChange={(e) => form.set('phone2', e.target.value)} inputMode="tel" />
                            </Field>
                            <Field label="Email" error={form.errors.email}>
                                <input className={fieldInput} type="email" value={form.data.email} onChange={(e) => form.set('email', e.target.value)} placeholder="name@example.com" />
                            </Field>
                            {editing?.type === 'parent' &&
                                Object.entries(CONTACTS).map(([k, label]) => (
                                    <Field key={k} label={label} error={form.errors[k]}>
                                        <input className={fieldInput} type={k.endsWith('email') ? 'email' : 'text'} value={form.data[k] ?? ''} onChange={(e) => form.set(k, e.target.value)} />
                                    </Field>
                                ))}
                            {!editing && (
                                <Field label="Username" error={form.errors.username}>
                                    <input className={fieldInput} value={form.data.username} onChange={(e) => form.set('username', e.target.value)} />
                                </Field>
                            )}
                            {!editing && (
                                <Field label="Password" error={form.errors.password} hint="Leave blank to use the type of user as the password.">
                                    <div className="relative">
                                        <input className={cn(fieldInput, 'pr-16')} type={showPassword ? 'text' : 'password'} autoComplete="new-password" value={form.data.password} onChange={(e) => form.set('password', e.target.value)} />
                                        <button type="button" onClick={() => setShowPassword((s) => !s)} className="absolute inset-y-0 right-0 px-3 text-xs font-medium text-fg-muted hover:text-fg">
                                            {showPassword ? 'Hide' : 'Show'}
                                        </button>
                                    </div>
                                </Field>
                            )}
                            <Field label="Address" required error={form.errors.address} span={2}>
                                <input className={fieldInput} value={form.data.address} onChange={(e) => form.set('address', e.target.value)} placeholder="House number, street and town" />
                            </Field>
                            <Field label="Nationality" required error={form.errors.nal_id}>
                                <Combobox value={form.data.nal_id} onChange={(v) => form.set('nal_id', v)} options={opts(options.nationals)} placeholder="Choose nationality" creatable invalid={!!form.errors.nal_id} />
                            </Field>
                            <Field label="Blood group" error={form.errors.bg_id}>
                                <Combobox value={form.data.bg_id} onChange={(v) => form.set('bg_id', v)} options={opts(options.blood_groups)} placeholder="Choose blood group" />
                            </Field>
                            <Field label="State" required error={form.errors.state_id}>
                                <Combobox value={form.data.state_id} onChange={(v) => set('state_id', v)} options={opts(options.states)} placeholder="Choose state" creatable invalid={!!form.errors.state_id} />
                            </Field>
                            {SHOW_LGA && (
                            <Field label="LGA" required error={form.errors.lga_id} hint={!form.data.state_id ? 'Choose a state first.' : undefined}>
                                <Combobox value={form.data.lga_id} onChange={(v) => form.set('lga_id', v)} options={opts(lgas.list)} loading={lgas.loading} disabled={!form.data.state_id} placeholder="Choose LGA" creatable invalid={!!form.errors.lga_id} />
                            </Field>
                            )}
                            <Field label="Passport photo" error={photoError || form.errors.photo} span={2}>
                                <PhotoUploader value={form.data.photo} onChange={(f) => form.set('photo', f)} currentUrl={editing?.photo} name={form.data.name} onError={setPhotoError} />
                            </Field>
                            {editing?.is_staff && <SignatureField url={editing.signature_url} initial={editing.signature} />}
                        </SetupCard>
                    </div>
                ) : (
                    <>
                        <Segmented
                            value={type}
                            onChange={setType}
                            options={
                                staffView
                                    ? [
                                          { value: 'all', label: `All staff (${users.length})` },
                                          { value: 'teaching', label: `Teaching (${teaching})` },
                                          { value: 'non_teaching', label: `Non-teaching (${users.length - teaching})` },
                                      ]
                                    : [
                                          { value: 'all', label: `All (${users.length})` },
                                          ...userTypes.filter((t) => counts[t.title]).map((t) => ({ value: t.title, label: `${t.name}s (${counts[t.title]})` })),
                                      ]
                            }
                        />
                        <RegistryCard
                            key={type}
                            title={`Manage ${whats}`}
                            rows={rows}
                            exportName={staffView ? 'staff' : 'users'}
                            searchText={(r) => `${r.name} ${r.username ?? ''} ${r.email ?? ''} ${r.phone ?? ''} ${r.type_name} ${r.job_title ?? ''} ${(r.class_teacher ?? []).join(' ')} ${(r.subjects ?? []).join(' ')}`}
                            columns={[
                                {
                                    key: 'name',
                                    header: 'Name',
                                    sort: (r) => r.name,
                                    exportValue: (r) => r.name,
                                    cell: (r) => (
                                        <button type="button" onClick={() => router.visit(r.urls.show)} className="flex items-center gap-3 text-left">
                                            <Avatar src={r.photo} name={r.name} size="md" />
                                            <div className="min-w-0">
                                                <div className="truncate font-semibold hover:text-primary">{r.name}</div>
                                                <div className="truncate text-xs text-fg-muted">{r.username}</div>
                                            </div>
                                        </button>
                                    ),
                                },
                                ...(staffView
                                    ? [
                                          {
                                              key: 'role',
                                              header: 'Role',
                                              sort: (r) => r.job_title || r.type_name,
                                              exportValue: (r) => (r.job_title ? `${r.type_name} (${r.job_title})` : r.type_name),
                                              cell: (r) => (
                                                  <div className="min-w-0">
                                                      <span className="rounded bg-subtle px-2 py-0.5 text-xs font-semibold">{r.category === 'teaching' ? 'Teaching' : 'Non-teaching'}</span>
                                                      <div className="mt-1 text-xs text-fg-muted">{r.job_title || r.type_name}</div>
                                                  </div>
                                              ),
                                          },
                                          {
                                              key: 'class_teacher',
                                              header: 'Class teacher of',
                                              sort: (r) => r.class_teacher.join(', '),
                                              exportValue: (r) => r.class_teacher.join(', '),
                                              cell: (r) => (r.class_teacher.length ? <span className="font-medium">{r.class_teacher.join(', ')}</span> : <span className="text-fg-subtle">—</span>),
                                          },
                                          {
                                              key: 'subjects',
                                              header: 'Subjects taught',
                                              exportValue: (r) => r.subjects.join('; '),
                                              cell: (r) =>
                                                  r.subjects.length ? (
                                                      <div className="flex flex-col gap-0.5 text-xs">
                                                          {r.subjects.map((s) => (
                                                              <span key={s}>{s}</span>
                                                          ))}
                                                      </div>
                                                  ) : (
                                                      <span className="text-fg-subtle">—</span>
                                                  ),
                                          },
                                          {
                                              key: 'employment',
                                              header: 'Employment',
                                              sort: (r) => r.employment ?? '',
                                              exportValue: (r) => EMPLOYMENT[r.employment] ?? '',
                                              cell: (r) => (r.employment ? <span className="rounded bg-subtle px-2 py-0.5 text-xs font-semibold">{EMPLOYMENT[r.employment]}</span> : <span className="text-fg-subtle">—</span>),
                                          },
                                      ]
                                    : [{ key: 'type', header: 'Type', sort: (r) => r.type_name, exportValue: (r) => r.type_name, cell: (r) => <span className="rounded bg-subtle px-2 py-0.5 text-xs font-semibold">{r.type_name}</span> }]),
                                { key: 'phone', header: 'Phone', sort: (r) => r.phone ?? '', exportValue: (r) => r.phone, cell: (r) => <span className="tabular">{r.phone || '—'}</span> },
                                { key: 'email', header: 'Email', sort: (r) => r.email ?? '', exportValue: (r) => r.email, cell: (r) => r.email || <span className="text-fg-subtle">—</span> },
                                {
                                    key: 'action',
                                    header: 'Action',
                                    headerClassName: 'text-right',
                                    className: 'text-right',
                                    cell: (r) => (
                                        <div className="flex justify-end gap-0.5">
                                            <RowIconButton icon={Eye} title="View profile" onClick={() => router.visit(r.urls.show)} />
                                            {r.urls.edit && <RowIconButton icon={Pencil} title="Edit" onClick={() => router.visit(r.urls.edit)} />}
                                            {r.urls.reset_pass && (
                                                <RowIconButton
                                                    icon={KeyRound}
                                                    title="Reset password"
                                                    onClick={() => resetPassword({ name: r.name, url: r.urls.reset_pass })}
                                                />
                                            )}
                                            {r.urls.destroy && (
                                                <RowIconButton
                                                    icon={Trash2}
                                                    title="Delete"
                                                    tone="danger"
                                                    onClick={() => confirm({ title: `Delete ${r.name}?`, description: 'The account and its records will be removed. This cannot be undone.', confirmLabel: 'Delete user', method: 'delete', url: r.urls.destroy })}
                                                />
                                            )}
                                        </div>
                                    ),
                                },
                            ]}
                        />
                    </>
                )}
            </div>
            {confirmDialog}
            {resetDialog}
        </>
    );
}

UsersIndex.layout = withAppLayout;

/** LGAs of the chosen state, loaded when the state changes. */
function useLgas(url, stateId, initial) {
    const [list, setList] = useState(initial ?? []);
    const [loading, setLoading] = useState(false);
    const first = useRef(true);
    useEffect(() => {
        if (first.current && initial) {
            first.current = false;
            return undefined;
        }
        first.current = false;
        if (!stateId || String(stateId).startsWith('new:')) {
            setList([]);
            return undefined;
        }
        let cancelled = false;
        setLoading(true);
        http.get(url.replace(':id', stateId))
            .then(({ data }) => !cancelled && setList(data))
            .catch(() => !cancelled && toast.error('Could not load the LGAs. Check your connection.'))
            .finally(() => !cancelled && setLoading(false));
        return () => {
            cancelled = true;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [stateId]);
    return { list, loading };
}

/** A staff member's signature for report cards, saved as soon as it is chosen. */
function SignatureField({ url, initial }) {
    const [sig, setSig] = useState(initial);
    const [busy, setBusy] = useState(false);
    const input = useRef(null);

    const upload = async (file) => {
        if (!file) return;
        setBusy(true);
        const r = await submitForm(url, { signature: file });
        setBusy(false);
        if (input.current) input.current.value = '';
        if (!r.ok) return toast.error(r.errors?.signature ?? r.message);
        setSig(r.data.signature);
        toast.success(r.message);
    };
    const remove = async () => {
        setBusy(true);
        const r = await submitForm(url, {}, { method: 'delete' });
        setBusy(false);
        r.ok ? (setSig(null), toast.success(r.message)) : toast.error(r.message);
    };

    return (
        <Field label="Signature" span={2}>
            <div className="flex flex-wrap items-center gap-3">
                <div className="flex h-20 w-64 items-center justify-center rounded-lg border border-border bg-white px-3">
                    {sig ? <img src={sig} alt="Signature" className="max-h-16 max-w-full object-contain" /> : <span className="text-sm text-fg-subtle">None</span>}
                </div>
                <input ref={input} type="file" accept="image/*" className="hidden" onChange={(e) => upload(e.target.files?.[0])} />
                <Button type="button" variant="secondary" loading={busy} onClick={() => input.current?.click()}>
                    {sig ? 'Change' : 'Upload'}
                </Button>
                {sig && (
                    <Button type="button" variant="ghost" disabled={busy} onClick={remove}>
                        Remove
                    </Button>
                )}
            </div>
        </Field>
    );
}
