// Tests of smoke.js itself, with lyn-php's answers (run by tests/SharedSmokeTest.php): nothing is wrong with them, whole
// or with fewer features, and what is wrong is found. One line of JSON for each case.
//
//   node smoke-cases.js answers.json without-a-database.json with-an-empty-one.json [the names of cases]
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const { smoke, ACTIONS, TEXTS, FEATURES } = require('./smoke.js');
const open = require(process.env.LYN_TEST_DOM || './dom.js').open;

const read = file => JSON.parse(fs.readFileSync(file, 'utf8'));
const [answersFile, nothingFile, emptyFile, ...only] = process.argv.slice(2);
const copy = () => read(answersFile);
const doc = fs.readFileSync(path.join(__dirname, '../../docs/studio-api.md'), 'utf8');

const same = (wanted, got, what) => { if (JSON.stringify(wanted) !== JSON.stringify(got)) throw new Error(`${what}: ${JSON.stringify(got, null, 1)} instead of ${JSON.stringify(wanted)}`); };
const run = answers => smoke(answers, { open });
async function fine(answers, what, atLeast = 1) {
  const { problems, views } = await run(answers);
  same([], problems, what);
  if (views < atLeast) throw new Error(`${what}: only ${views} views`);
  return views;
}
// `change` makes one thing wrong, and that is what is said
async function finds(change, wanted) {
  const answers = copy();
  change(answers);
  const { problems } = await run(answers);
  if (!problems.some(p => wanted.test(p))) throw new Error(`${change} isn't found: ${JSON.stringify(problems)}`);
}
// The answers of a port that has only these features: the others' actions aren't there
function port(side, features) {
  const all = copy()[side];
  const answers = Object.fromEntries(Object.entries(all).filter(([asked]) => {
    const needs = ACTIONS[side][asked.split('?')[0]] || [];
    return !needs.length || needs.some(f => features.includes(f));
  }));
  answers[side === 'studio' ? 'overview' : 'schema'].features = features;
  return { [side]: answers };
}

const cases = {
  async everything() { await fine(copy(), 'the answers of an app with everything', 80); },

  async nothing() {
    await fine(read(nothingFile), 'an app without a database', 30);
    await fine(read(emptyFile), 'an app with an empty database', 30);
  },

  async fewerFeatures() {
    for (const [side, features] of [['studio', copy().studio.overview.features], ['admin', copy().admin.schema.features]]) {
      for (const feature of features) {
        if (feature !== 'db.connections') await fine(port(side, [feature]), `${side} with ${feature} alone`); // (a choice in the others)
        await fine(port(side, features.filter(f => f !== feature)), `${side} without ${feature}`, 10);
      }
      await fine(port(side, side === 'studio' ? [features[0]] : []), `${side} with next to nothing`);
    }
  },

  async everyMissingAnswerIsFound() {
    for (const side of ['studio', 'admin']) {
      for (const asked of Object.keys(copy()[side])) {
        const action = asked.split('?')[0];
        if (action === 'dev-login' || asked === 'rbac/inspect?userId=2&check=cards.view') continue; // (the sign-in page's, and asked only by a click)
        const answers = { [side]: copy()[side] };
        for (const key of Object.keys(answers[side])) if (key.split('?')[0] === action) delete answers[side][key];
        const { problems } = await run(answers);
        if (!problems.some(p => p.includes(`no answer for ${action}`))) throw new Error(`${asked} was missing: ${JSON.stringify(problems)}`);
      }
    }
  },

  async whatIsWrongIsFound() {
    await finds(a => { a.studio.queue.jobs = 5; }, /^studio db\/queue: a script error/);
    await finds(a => { a.studio['db/tables'].tables[0].name = { a: 1 }; }, /^studio db\/tables.*\[object Object\]/);
    await finds(a => { delete a.studio.overview.lastCompile.durationMs; }, /^studio overview\/summary: says "undefined"/);
    await finds(a => { a.studio.routes.pages = null; }, /^studio routes/);
    await finds(a => { a.studio.schedules.tasks[0].lastRun.durationMs = {}; }, /^studio activity\/schedules.*\[object Object\]/);
    await finds(a => { a.studio.graph.components = 5; }, /^studio graph/);
    await finds(a => { a.studio.diagnostics = { error: 'It broke' }; }, /^studio diagnostics: the answer for diagnostics is an error: It broke/);
    await finds(a => { a.studio.overview.features.push('activity.mails'); }, /features has "activity\.mails"/);
    await finds(a => { delete a.studio.overview.text.mailEmpty; }, /text\.mailEmpty is missing/);
    await finds(a => { delete a.admin.schema.text.rbacDbWarn; }, /text\.rbacDbWarn is missing/);
    await finds(a => { a.admin.schema.items[0].title = {}; }, /^admin .*\[object Object\]/);
    await finds(a => { delete a.admin.rbac.roles[0].permissions; }, /^admin rbac\/roles/);
    await finds(a => { a.admin.docs.sections = []; }, /docs has no sections/);
    same(['studio the page: features has no section to open'], (await run(port('studio', ['db.connections']))).problems, 'nothing to open');
    same(['the answers are {studio: {"<action>": answer}, admin: {...}}: neither is there'], (await run({})).problems, 'no answers');
  },

  // What an app has may be called anything
  async wordsOfTheAppAreFine() {
    const answers = copy();
    answers.studio.mail.messages[0].subject = 'undefined is not null, NaN or [object Object]';
    answers.studio['db/tables'].tables[0].columns[0].name = 'null';
    answers.studio.queue.failed[0].error_message = 'Cannot read undefined';
    answers.admin.rbac.roles[0].name = 'null and void';
    await fine(answers, 'odd words of the app');
  },

  async theContractsActionsFeaturesAndTexts() {
    const reads = doc.match(/^### Actions\n([^]*?)^### /m)[1].match(/^\| `[a-z/]+` \| (read|studio call) \|/gm).map(l => l.split('`')[1]);
    same(reads.sort(), Object.keys(ACTIONS.studio).sort(), "Studio's read actions");
    same(doc.match(/Names \(tab\.section\):\n\s+`([^`]+)`/)[1].split(/\s+/).sort(), [...FEATURES].sort(), "Studio's features");
    const keys = (from, to) => [...doc.split(from)[1].split(to)[0].matchAll(/^\| `(\w+)` \|/gm)].map(m => m[1]);
    same([...keys('| Key | Where | lyn-php |', 'The exact lyn-php texts'), 'workflowsEmpty', 'tracesEmpty'].sort(), Object.values(TEXTS.studio).flat().sort(), "Studio's texts");
    same(keys('| Key | Where | Kind |', '### `features` (Admin)').sort(), Object.values(TEXTS.admin).flat().sort(), "Admin's texts");
  },
};

(async () => {
  for (const [name, test] of Object.entries(cases)) {
    if (only.length && !only.includes(name)) continue;
    let message = null;
    try { await test(); } catch (e) { message = (e && e.stack) || String(e); }
    console.log(JSON.stringify({ name, ok: message === null, message }));
  }
})();
