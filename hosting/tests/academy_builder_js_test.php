<?php
declare(strict_types=1);

/* M4-10: the SHA-256 the builder page works out before an upload is the real one, at every awkward length. Needs node. */
exec('node --version 2>&1', $v, $code);
if ($code !== 0) { echo "academy builder script: NOT_RUN (no node)\n"; exit(0); }
$work = tempnam(sys_get_temp_dir(), 'abjs');
file_put_contents($work, <<<'JS'
const fs = require('fs'), vm = require('vm'), crypto = require('crypto');
// Like a real form with a field named «action»: the property is the field, only the attribute is the address.
const el = { action: {}, getAttribute: (name) => (name === 'action' ? './?x' : null), elements: {}, addEventListener() {}, querySelector: () => ({}), dataset: {} };
const box = { document: { querySelector: () => el }, window: {}, console };
vm.runInNewContext(fs.readFileSync(process.argv[2], 'utf8'), box);
if (/form\.action\b(?!:)/.test(fs.readFileSync(process.argv[2], 'utf8').replace(/\/\/.*$/gm, ''))) { console.log('BAD form.action'); process.exit(1); }
(async () => {
  for (const n of [0, 1, 55, 56, 57, 63, 64, 65, 119, 120, 128, 1000, 4194303, 4194304, 4194305, 9000001]) {
    const bytes = crypto.randomBytes(n);
    const got = await box.window.madarBuilderSha256(new Blob([bytes]), () => {});
    if (got !== crypto.createHash('sha256').update(bytes).digest('hex')) { console.log('BAD ' + n); process.exit(1); }
  }
  console.log('GOOD ' + (el.hidden === false));
})();
JS);
exec('node ' . escapeshellarg($work) . ' ' . escapeshellarg(__DIR__ . '/../admin/academy-builder.js') . ' 2>&1', $out, $code);
unlink($work);
if ($code !== 0 || end($out) !== 'GOOD true') throw new RuntimeException('FAILED: ' . implode("\n", $out));
echo "academy builder script: SHA-256 agrees at 16 lengths\n";
