/**
 * How many of an item there are. Kept in the item's `meta.quantity`, where Storefront's
 * orders have it too; an item without one is a single piece.
 */
export function quantityOf(entity) {
    const quantity = Math.floor(Number(entity?.meta?.quantity));
    return Number.isFinite(quantity) && quantity > 0 ? quantity : 1;
}

export function setQuantity(entity, value) {
    const quantity = Math.max(1, Math.floor(Number(value)) || 1);
    const meta = { ...(entity.meta && !Array.isArray(entity.meta) ? entity.meta : {}), quantity };
    if (typeof entity.set === 'function') {
        entity.set('meta', meta);
    } else {
        entity.meta = meta;
    }
}

const TO_KG = { g: 0.001, kg: 1, lb: 0.45359237, oz: 0.028349523125 };

/** An item's weight in kg, all its pieces together. */
export function itemKg(entity) {
    const weight = Number(entity?.weight);
    return Number.isFinite(weight) && weight > 0 ? weight * (TO_KG[entity.weight_unit] ?? 1) * quantityOf(entity) : 0;
}

/** Pieces, weight and declared value of some items, and a line that says the first two. */
export function itemTotals(entities) {
    const items = [...(entities ?? [])];
    const count = items.reduce((sum, entity) => sum + quantityOf(entity), 0);
    const kg = items.reduce((sum, entity) => sum + itemKg(entity), 0);
    const value = items.reduce((sum, entity) => sum + (Number(entity.declared_value) || 0) * quantityOf(entity), 0);
    const kgLine = kg > 0 ? `${Number(kg.toFixed(1)).toLocaleString()} kg` : null;
    const countLine = `${count} ${count === 1 ? 'item' : 'items'}`;
    return { count, kg, value, kgLine, countLine, line: [countLine, kgLine].filter(Boolean).join(' · ') };
}
