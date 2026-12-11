import { Head } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { withAppLayout } from '@/layouts/AppLayout';
import { ModuleHeader } from '@/components/app/module';
import { EmptyState, Panel } from '@/components/app/page';
import { Button } from '@/components/ui/button';
import { PeriodFilter } from '@/components/fees/period-picker';
import { downloadCsv } from '@/lib/use-visit-state';
import { cn, formatMoney } from '@/lib/utils';

/**
 * Trading for the chosen terms: uniforms, books and other stock bought from suppliers and sold to
 * students (in the shop or on their bills). Sales less purchases, billed and received; stock on hand.
 */
export default function Trading({ selection, trading: t, urls }) {
    const money = (v) => (v === null || v === undefined ? '' : formatMoney(v));
    const neg = (v) => (v < 0 ? 'text-danger-fg' : '');

    const exportCsv = () =>
        downloadCsv(
            `trading-${selection.label}.csv`,
            [
                { label: 'Item', value: (r) => r.name },
                { label: 'Category', value: (r) => r.category },
                { label: 'Price', value: (r) => r.price },
                { label: 'Sold', value: (r) => r.sold },
                { label: 'Sales', value: (r) => r.sales },
                { label: 'Bought', value: (r) => r.bought },
                { label: 'Cost', value: (r) => r.cost },
                { label: 'In stock', value: (r) => r.stock },
                { label: 'Last cost each', value: (r) => r.unit_cost ?? '' },
                { label: 'Stock value', value: (r) => r.value ?? '' },
            ],
            t.items,
        );

    return (
        <>
            <Head title="Trading" />
            <div className="mx-auto flex w-full max-w-6xl flex-col gap-6">
                <ModuleHeader crumbs={['Finance', 'Trading']} title="Trading" session={selection.label} aside={<PeriodFilter selection={selection} url={urls.self} />} />

                <Panel title="Trading account" flush>
                    <table className="w-full text-sm">
                        <thead>
                            <tr className="border-b border-border bg-canvas text-left text-2xs font-semibold uppercase text-fg-muted">
                                <th className="h-9 px-5" />
                                <th className="h-9 w-44 px-3 text-right">Billed</th>
                                <th className="h-9 w-44 px-5 text-right">Received / paid</th>
                            </tr>
                        </thead>
                        <tbody className="tabular">
                            {t.lines.map((l) => (
                                <tr key={l.name} className="border-b border-border">
                                    <td className="px-5 py-2 pl-8">{l.name}</td>
                                    <td className="px-3 py-2 text-right">{money(l.billed)}</td>
                                    <td className="px-5 py-2 text-right">{money(l.received)}</td>
                                </tr>
                            ))}
                            <tr className="border-b border-border font-semibold">
                                <td className="px-5 py-2">Total sales</td>
                                <td className="px-3 py-2 text-right">{money(t.sales.billed)}</td>
                                <td className="px-5 py-2 text-right">{money(t.sales.received)}</td>
                            </tr>
                            <tr className="border-b border-border">
                                <td className="px-5 py-2 pl-8">Less purchases</td>
                                <td className="px-3 py-2 text-right">{money(t.purchases)}</td>
                                <td className="px-5 py-2 text-right">{money(t.purchases)}</td>
                            </tr>
                        </tbody>
                        <tfoot className="tabular">
                            <tr className="border-t-2 border-fg font-semibold">
                                <td className="px-5 py-3">Trading result</td>
                                <td className={cn('px-3 py-3 text-right', neg(t.result.billed))}>{money(t.result.billed)}</td>
                                <td className={cn('px-5 py-3 text-right', neg(t.result.received))}>{money(t.result.received)}</td>
                            </tr>
                            <tr className="border-t border-border">
                                <td className="px-5 py-2.5 text-fg-muted">Stock on hand at cost</td>
                                <td />
                                <td className="px-5 py-2.5 text-right">{money(t.stock_value)}</td>
                            </tr>
                        </tfoot>
                    </table>
                </Panel>

                <Panel
                    title="Shop items"
                    actions={
                        <Button size="sm" variant="ghost" onClick={exportCsv}>
                            <Download />
                            CSV
                        </Button>
                    }
                    flush
                >
                    {t.items.length ? (
                        <div className="overflow-x-auto">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b border-border bg-canvas text-left text-2xs font-semibold uppercase text-fg-muted">
                                        <th className="h-9 px-5">Item</th>
                                        <th className="h-9 px-3 text-right">Price</th>
                                        <th className="h-9 px-3 text-right">Sold</th>
                                        <th className="h-9 px-3 text-right">Sales</th>
                                        <th className="h-9 px-3 text-right">Bought</th>
                                        <th className="h-9 px-3 text-right">Cost</th>
                                        <th className="h-9 px-3 text-right">In stock</th>
                                        <th className="h-9 px-3 text-right">Last cost each</th>
                                        <th className="h-9 px-5 text-right">Stock value</th>
                                    </tr>
                                </thead>
                                <tbody className="tabular">
                                    {t.items.map((r) => (
                                        <tr key={r.name} className="border-b border-border">
                                            <td className="px-5 py-2">
                                                <div className="font-medium">{r.name}</div>
                                                <div className="text-xs text-fg-muted">{r.category}</div>
                                            </td>
                                            <td className="px-3 py-2 text-right">{money(r.price)}</td>
                                            <td className="px-3 py-2 text-right">{r.sold || ''}</td>
                                            <td className="px-3 py-2 text-right">{r.sales ? money(r.sales) : ''}</td>
                                            <td className="px-3 py-2 text-right">{r.bought || ''}</td>
                                            <td className="px-3 py-2 text-right">{r.cost ? money(r.cost) : ''}</td>
                                            <td className="px-3 py-2 text-right">{r.stock}</td>
                                            <td className="px-3 py-2 text-right">{money(r.unit_cost)}</td>
                                            <td className="px-5 py-2 text-right">{money(r.value)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <EmptyState compact title="No shop items" />
                    )}
                </Panel>
            </div>
        </>
    );
}

Trading.layout = withAppLayout;
