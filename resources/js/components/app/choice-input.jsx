import { ComboInput } from '@/components/app/combo-input';

/**
 * A remark picked from the report design's list (groups: [{ label, items: [...] }]); anything else can be typed.
 * With no list it is a plain text box, as before.
 */
export function ChoiceInput({ value, onChange, groups = [], multiline = false, disabled = false, maxLength }) {
    return <ComboInput value={value} onChange={onChange} groups={groups ?? []} multiline={multiline} disabled={disabled} maxLength={maxLength} />;
}
