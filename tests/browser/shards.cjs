// The whole browser matrix run in parts (accessibility.cjs --shard=i/n): are the parts
// together the whole, and did they all pass?
//
//   node tests/browser/shards.cjs <folder> [--of=6]
//
// Reads every browser-report.json under <folder> (one per part; CI downloads each part's
// report into a folder of its own) and checks that:
//   - there is one report for each part 1 to n, of one n (--of, when given, must agree);
//   - no theme, mode and width cell was run by two parts, and together they are every
//     cell of the whole matrix;
//   - every part ran the same page states, so the renders add up to page states x cells;
//   - no part has findings.
// It prints one line per part and the totals. Exit codes: 0 every part is there and
// passed, 1 a part is missing, doubled or has findings, 2 no reports or a bad option.
// It needs Node.js only (no npm install).

'use strict';

const fs = require('node:fs');
const path = require('node:path');

const argv = process.argv.slice(2);
const folder = argv.find((a) => !a.startsWith('--'));
const ofArg = (argv.find((a) => a.startsWith('--of=')) || '').slice(5);
if (!folder) {
  console.error('Usage: node tests/browser/shards.cjs <folder> [--of=6]');
  process.exit(2);
}

function reports(dir) {
  const found = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) found.push(...reports(full));
    else if (entry.name === 'browser-report.json') found.push(full);
  }
  return found;
}

const files = fs.existsSync(folder) ? reports(folder) : [];
if (files.length === 0) {
  console.error(`FAIL: no browser-report.json under ${folder}.`);
  process.exit(2);
}

const problems = [];
const parts = files.map((file) => {
  const report = JSON.parse(fs.readFileSync(file, 'utf8'));
  return { file, meta: report.meta, findings: (report.byRule || []).reduce((n, r) => n + r.instances, 0) };
});

const whole = parts.filter((p) => !p.meta.shard);
if (whole.length) problems.push(`${whole.length} report(s) of a run that was not in parts: ${whole.map((p) => p.file).join(', ')}`);
const shards = parts.filter((p) => p.meta.shard).sort((a, b) => a.meta.shard.index - b.meta.shard.index);

const ofs = new Set(shards.map((p) => p.meta.shard.of));
if (ofArg) ofs.add(Number(ofArg));
const of = Math.max(0, ...ofs);
if (ofs.size > 1) problems.push(`the parts disagree on how many there are: ${[...ofs].join(', ')}`);

const seenIndex = new Map();
const seenCell = new Map();
let renders = 0;
const pages = new Set();
const allCells = new Set();
for (const p of shards) {
  const { index, cells } = p.meta.shard;
  if (seenIndex.has(index)) problems.push(`part ${index} is there twice`);
  seenIndex.set(index, p);
  for (const c of cells) {
    if (seenCell.has(c)) problems.push(`the cell ${c} was run by part ${seenCell.get(c)} and part ${index}`);
    seenCell.set(c, index);
  }
  renders += p.meta.renders;
  pages.add(p.meta.pages);
  allCells.add(p.meta.shard.allCells);
  if (p.meta.renders !== p.meta.pages * cells.length) problems.push(`part ${index}: ${p.meta.renders} renders, not ${p.meta.pages} page states x ${cells.length} cells`);
  if (p.meta.result !== 'PASS' || p.findings > 0) problems.push(`part ${index}: ${p.findings} finding(s) (${p.meta.result})`);
  console.log(`Part ${index} of ${p.meta.shard.of}: ${p.meta.result}, ${p.meta.renders} renders (${p.meta.pages} page states x ${cells.length} cells, ${cells[0]} to ${cells[cells.length - 1]}), ${p.meta.minutes} minutes, ${p.findings} finding(s).`);
}
for (let i = 1; i <= of; i++) if (!seenIndex.has(i)) problems.push(`part ${i} of ${of} has no report (it did not finish, or its report was not kept)`);
if (pages.size > 1) problems.push(`the parts ran different numbers of page states: ${[...pages].join(', ')}`);
if (allCells.size > 1) problems.push(`the parts disagree on the whole matrix's size: ${[...allCells].join(', ')} cells`);
const total = [...allCells][0];
if (seenCell.size !== total) problems.push(`the parts ran ${seenCell.size} of the ${total} cells`);

console.log(`Together: ${shards.length} part(s), ${seenCell.size} of ${total} cells, each once; ${renders} renders (${[...pages].join(', ')} page states x ${total} cells = ${[...pages][0] * total}).`);
if (problems.length) {
  for (const p of problems) console.log(`  problem: ${p}`);
  console.log(`FAIL: the whole browser matrix, in ${of} parts.`);
  process.exit(1);
}
console.log(`PASS: the whole browser matrix, in ${of} parts: ${renders} renders, 0 findings.`);
