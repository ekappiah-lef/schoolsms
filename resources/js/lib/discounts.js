/** Which item a school fee line is, however it is typed (the same rule as FeeDiscount::itemKey). */
export function feeItemKey(name) {
    const n = String(name).toUpperCase().replace(/[^A-Z]/g, '');
    if (/^(PTA|PARENTTEACHER)/.test(n)) return 'pta';
    const words = { TUITION: 'tuition', EXTRACURRICULAR: 'extracurricular', MEDIC: 'medical', TOILETR: 'toiletries', MAINTENANCE: 'maintenance', MOCK: 'mock' };
    return words[Object.keys(words).find((w) => n.includes(w))] ?? 'admission';
}

const off = (discount, key, amount) => Math.round(amount * (discount?.rates?.[key] ?? 0)) / 100;

/** What it takes off a service or shop item. One already priced for staff children is not reduced again. */
export function discountOnService(discount, key, label, amount) {
    return discount?.staff && /staff/i.test(label) ? 0 : off(discount, key, amount);
}

/** What a discount type takes off one school fee ({ amount, items }). */
export function discountOnFee(discount, fee) {
    if (!discount) return 0;
    if (discount.kind === 'fixed') {
        const tuition = fee.items.length ? fee.items.filter((i) => feeItemKey(i.name) === 'tuition').reduce((t, i) => t + i.amount, 0) : fee.amount;
        return Math.min(discount.amount, tuition);
    }
    if (!fee.items.length) return off(discount, 'tuition', fee.amount);
    return Math.round(fee.items.reduce((t, i) => t + off(discount, feeItemKey(i.name), i.amount), 0) * 100) / 100;
}
