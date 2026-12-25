// A dialog lies over the page: a field in it must not share its id with one behind it, or its name and the keyboard go to the wrong one. Run: node tests/ids.mjs
import { readFileSync, readdirSync } from 'node:fs';
const src = new URL('../src/', import.meta.url);
const owners = new Map();
for (const file of readdirSync(src).filter((one) => one.endsWith('.tsx'))) {
    const text = readFileSync(new URL(file, src), 'utf8');
    const ids = [...text.matchAll(/\bid='(fleetx-[a-z-]+)'/g)].map((found) => found[1]);
    // The filters above the list build theirs from these names.
    if (file === 'Filters.tsx') ids.push('fleetx-node', 'fleetx-game', 'fleetx-label');
    for (const id of ids) owners.set(id, (owners.get(id) ?? new Set()).add(file));
}
const twice = [...owners].filter(([, files]) => files.size > 1);
for (const [id, files] of twice) console.log(`WRONG ${id} is used in ${[...files].join(' and ')}`);
console.log(`${owners.size} asked, ${twice.length} wrong`);
process.exit(twice.length ? 1 : 0);
