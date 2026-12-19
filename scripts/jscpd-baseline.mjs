#!/usr/bin/env node
// Copy-paste check against a baseline (make duplication; aus my-entertainment entity-api übernommen): the clones that were there when the
// baseline was written stay green, every new clone is red and names its two places. Instead of a threshold — a share
// lets a new clone through as long as an old one goes away, and it never says where.
//
// A clone is identified without line numbers, so code moving around a file does not make it new: by its format, the
// pair of files and a fingerprint of its text (each line trimmed, blank lines dropped). A clone whose text changes
// counts as new. Baseline entries that no longer occur are reported (not red); --update drops them.
//
// Usage (jscpd on the PATH, its settings in the config file, which must not set a threshold):
//   node scripts/jscpd-baseline.mjs                write nothing, exit 1 on a new clone
//   node scripts/jscpd-baseline.mjs --update       rewrite the baseline from the clones found now (only to drop
//                                                  entries that are gone, or for an accepted clone — say why in the
//                                                  commit)
// Options: --config <file> (default .jscpd.json), --baseline <file> (default jscpd-baseline.json).
//
// Plain JavaScript on Node's standard library only, so any repo whose dev container has jscpd can take it over
// unchanged with a baseline file of its own (my-entertainment: entity-hub, entity-api, image-service; php-service-kit). The baseline is written
// by this script; keep formatters off it (here .prettierignore).
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

function option(name, fallback) {
  const index = process.argv.indexOf(name);
  return index > 0 && process.argv[index + 1] ? process.argv[index + 1] : fallback;
}

const update = process.argv.includes('--update');
const configFile = option('--config', '.jscpd.json');
const baselineFile = option('--baseline', 'jscpd-baseline.json');

function findClones() {
  const output = mkdtempSync(join(tmpdir(), 'jscpd-'));
  try {
    const run = spawnSync(
      'jscpd',
      ['--config', configFile, '--reporters', 'json', '--output', output, '--silent'],
      { stdio: ['ignore', 'inherit', 'inherit'] },
    );
    if (run.error) throw run.error;
    if (run.status !== 0) throw new Error(`jscpd ended with exit ${run.status}`);
    return JSON.parse(readFileSync(join(output, 'jscpd-report.json'), 'utf8')).duplicates ?? [];
  } finally {
    rmSync(output, { recursive: true, force: true });
  }
}

function fingerprint(fragment) {
  const text = fragment
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line !== '')
    .join('\n');
  return `sha256:${createHash('sha256').update(text).digest('hex')}`;
}

/** The identity of a clone, without line numbers. */
function identity(clone) {
  const files = [clone.firstFile.name, clone.secondFile.name].sort();
  return { format: clone.format, files, fingerprint: fingerprint(clone.fragment ?? '') };
}

const keyOf = (entry) => `${entry.format}|${entry.files.join('|')}|${entry.fingerprint}`;

function place(file) {
  return `${file.name}:${file.startLoc?.line ?? file.start}-${file.endLoc?.line ?? file.end}`;
}

function readBaseline() {
  if (!existsSync(baselineFile)) return [];
  return JSON.parse(readFileSync(baselineFile, 'utf8')).clones ?? [];
}

function writeBaseline(clones) {
  const entries = clones.map(identity).sort((a, b) => keyOf(a).localeCompare(keyOf(b)));
  const document = {
    about:
      'Clones accepted when the duplication check came in (scripts/jscpd-baseline.mjs): identified by format, the ' +
      'two files and a fingerprint of the text, no line numbers. A clone not listed here fails make duplication.',
    clones: entries,
  };
  writeFileSync(baselineFile, `${JSON.stringify(document, null, 2)}\n`);
  console.log(`${baselineFile}: ${entries.length} clone(s) written`);
}

/** How often each identity may occur: the baseline as a multiset. */
function allowance(entries) {
  const counts = new Map();
  for (const entry of entries) counts.set(keyOf(entry), (counts.get(keyOf(entry)) ?? 0) + 1);
  return counts;
}

function check(clones) {
  const remaining = allowance(readBaseline());
  const fresh = [];
  for (const clone of clones) {
    const key = keyOf(identity(clone));
    const left = remaining.get(key) ?? 0;
    if (left > 0) remaining.set(key, left - 1);
    else fresh.push(clone);
  }
  const gone = [...remaining.values()].reduce((sum, left) => sum + left, 0);
  if (gone > 0) {
    console.log(`${gone} clone(s) of ${baselineFile} no longer occur — drop them with --update`);
  }
  if (fresh.length === 0) {
    console.log(`duplication: ${clones.length} clone(s), none new against ${baselineFile}`);
    return 0;
  }
  for (const clone of fresh) {
    console.error(
      `new clone (${clone.format}, ${clone.lines} lines): ${place(clone.firstFile)} = ${place(clone.secondFile)}`,
    );
  }
  console.error(
    `duplication: ${fresh.length} new clone(s) — remove the copy (shared code instead)`,
  );
  return 1;
}

const clones = findClones();
if (update) writeBaseline(clones);
else process.exitCode = check(clones);
