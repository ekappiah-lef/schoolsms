import { useEffect, useState } from 'react';
import { fieldInput } from '@/components/app/module';
import { cn } from '@/lib/utils';

const OTHER = '__other';

/**
 * A remark picked from the report design's list (groups: [{ label, items: [...] }]); "Other…" lets the
 * person write their own. With no list it is a plain text box, as before.
 */
export function ChoiceInput({ value, onChange, groups = [], multiline = false, disabled = false, maxLength }) {
    const items = groups.flatMap((g) => g.items);
    const [other, setOther] = useState(() => !!value && !items.includes(value));
    useEffect(() => {
        if (value && !items.includes(value)) setOther(true);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [value]);

    const box = multiline ? (
        <textarea className={cn(fieldInput, 'h-16 py-2')} value={value} maxLength={maxLength} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
    ) : (
        <input className={fieldInput} value={value} maxLength={maxLength} disabled={disabled} onChange={(e) => onChange(e.target.value)} />
    );
    if (!items.length) return box;

    const pick = (v) => {
        if (v === OTHER) {
            setOther(true);
            if (items.includes(value)) onChange('');
            return;
        }
        setOther(false);
        onChange(v);
    };

    return (
        <div className="flex flex-col gap-2">
            <select className={cn(fieldInput, 'h-10')} value={other ? OTHER : value || ''} disabled={disabled} onChange={(e) => pick(e.target.value)}>
                <option value="">Select…</option>
                {groups.map((g, i) =>
                    g.label ? (
                        <optgroup key={i} label={g.label}>
                            {g.items.map((o) => (
                                <option key={o} value={o}>
                                    {o}
                                </option>
                            ))}
                        </optgroup>
                    ) : (
                        g.items.map((o) => (
                            <option key={o} value={o}>
                                {o}
                            </option>
                        ))
                    ),
                )}
                <option value={OTHER}>Other…</option>
            </select>
            {other && box}
        </div>
    );
}
