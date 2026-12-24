export const addonTotal = (lines = []) => lines.reduce((total, line) => total + Number(line.unit_price) * Number(line.quantity), 0);
export const addonSelection = (lines = []) => lines.map(({ service_id, quantity }) => ({ service_id, quantity: Number(quantity) }));
