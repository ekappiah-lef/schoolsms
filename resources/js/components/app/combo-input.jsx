import { useRef, useState } from 'react';
import * as PopoverPrimitive from '@radix-ui/react-popover';
import { ChevronDown, PenLine } from 'lucide-react';
import { fieldInput } from '@/components/app/module';
import { cn } from '@/lib/utils';

/**
 * A text box with a short, scrolling list to pick from (groups: [{ label, items }] or options: [...]).
 * Anything else can still be typed; `own` adds a "Write your own" choice. Typed text never joins the list.
 */
export function ComboInput({ value = '', onChange, options, groups, multiline = false, placeholder, maxLength, disabled = false, invalid, own = false, className }) {
    const [open, setOpen] = useState(false);
    const [filter, setFilter] = useState(false);
    const [writing, setWriting] = useState(false); // writing their own: no suggestions while typing
    const anchor = useRef(null);
    const touchY = useRef(0);
    const locked = () => !!anchor.current?.closest('[role=dialog]');
    const all = groups ?? [{ label: '', items: options ?? [] }];
    const q = String(value ?? '').trim().toLowerCase();
    const shown = all
        .map((g) => ({ ...g, items: filter && q ? g.items.filter((i) => i.toLowerCase().includes(q)) : g.items }))
        .filter((g) => g.items.length);
    const has = all.some((g) => g.items.length);

    const type = (v) => {
        onChange(v);
        setFilter(true);
        setOpen(!writing);
    };
    const pick = (v) => {
        onChange(v);
        setWriting(false);
        setOpen(false);
    };
    const writeOwn = () => {
        setWriting(true);
        setOpen(false);
        const el = anchor.current?.querySelector('input, textarea');
        el?.focus();
        el?.select();
    };
    const toggle = () => {
        if (disabled) return;
        setFilter(false);
        setOpen((o) => !o);
    };
    const box = multiline ? (
        <textarea
            className={cn(fieldInput, 'h-16 py-2 pr-9', className)}
            value={value ?? ''}
            maxLength={maxLength}
            disabled={disabled}
            placeholder={placeholder}
            aria-invalid={invalid || undefined}
            onChange={(e) => type(e.target.value)}
        />
    ) : (
        <input
            className={cn(fieldInput, has && 'pr-9', className)}
            value={value ?? ''}
            maxLength={maxLength}
            disabled={disabled}
            placeholder={placeholder}
            aria-invalid={invalid || undefined}
            onChange={(e) => type(e.target.value)}
            onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}
        />
    );
    if (!has) return box;

    return (
        <PopoverPrimitive.Root open={open && shown.length > 0} onOpenChange={setOpen}>
            <PopoverPrimitive.Anchor asChild>
                <div ref={anchor} className="relative">
                    {box}
                    <button
                        type="button"
                        tabIndex={-1}
                        aria-label="Show the list"
                        disabled={disabled}
                        onClick={toggle}
                        className={cn('absolute right-1 flex size-8 items-center justify-center rounded-md text-fg-subtle hover:text-fg', multiline ? 'top-1' : 'top-1/2 -translate-y-1/2')}
                    >
                        <ChevronDown className="size-4" />
                    </button>
                </div>
            </PopoverPrimitive.Anchor>
            <PopoverPrimitive.Portal>
                <PopoverPrimitive.Content
                    align="start"
                    sideOffset={4}
                    onOpenAutoFocus={(e) => e.preventDefault()}
                    onInteractOutside={(e) => anchor.current?.contains(e.target) && e.preventDefault()}
                    // Inside a pop-up window the page's scroll lock swallows the wheel, so the list scrolls itself.
                    onWheel={(e) => locked() && (e.currentTarget.scrollTop += e.deltaY)}
                    onTouchStart={(e) => (touchY.current = e.touches[0].clientY)}
                    onTouchMove={(e) => {
                        if (!locked()) return;
                        const y = e.touches[0].clientY;
                        e.currentTarget.scrollTop += touchY.current - y;
                        touchY.current = y;
                    }}
                    className="z-[60] max-h-60 w-[var(--radix-popover-trigger-width)] min-w-48 overflow-y-auto rounded-lg border border-border bg-surface p-1 shadow-lg data-[state=open]:animate-pop-in"
                >
                    {own && (
                        <button
                            type="button"
                            onClick={writeOwn}
                            className="mb-1 flex w-full items-center gap-2 rounded-md border-b border-border px-2 py-2 text-left text-sm font-medium text-primary hover:bg-subtle"
                        >
                            <PenLine className="size-4" />
                            Write your own
                        </button>
                    )}
                    {shown.map((g, gi) => (
                        <div key={gi}>
                            {g.label && <div className="px-2 pb-1 pt-2 text-xs font-semibold uppercase tracking-wide text-fg-subtle">{g.label}</div>}
                            {g.items.map((o) => (
                                <button
                                    key={o}
                                    type="button"
                                    onClick={() => pick(o)}
                                    className={cn('block w-full rounded-md px-2 py-1.5 text-left text-sm hover:bg-subtle', o === value && 'font-medium text-primary')}
                                >
                                    {o}
                                </button>
                            ))}
                        </div>
                    ))}
                </PopoverPrimitive.Content>
            </PopoverPrimitive.Portal>
        </PopoverPrimitive.Root>
    );
}
