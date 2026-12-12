'use strict';

const assert = require('assert');
const { CRDTEngine, LSEQAllocator, comparePos, computeDiff } = require('../public/assets/js/crdt_lseq.js');

// 1. Concurrent inserts at index 0 by Alice & Bob converge regardless of delivery order
{
  const alice = new CRDTEngine('Alice', 4);
  const bob = new CRDTEngine('Bob', 4);

  const opsA = [
    alice.localInsert('A', 0),
    alice.localInsert('B', 1),
  ];
  const opsB = [
    bob.localInsert('1', 0),
    bob.localInsert('2', 1),
  ];

  // Reverse delivery order on Charlie
  const charlie = new CRDTEngine('Charlie', 4);
  bob.applyRemoteOp(opsA[0]);
  bob.applyRemoteOp(opsA[1]);

  alice.applyRemoteOp(opsB[1]); // out of order
  alice.applyRemoteOp(opsB[0]);

  charlie.applyRemoteOp(opsB[0]);
  charlie.applyRemoteOp(opsA[1]);
  charlie.applyRemoteOp(opsB[1]);
  charlie.applyRemoteOp(opsA[0]);

  assert.strictEqual(alice.getText(), bob.getText(), 'Alice and Bob must converge');
  assert.strictEqual(alice.getText(), charlie.getText(), 'Charlie must converge with out-of-order ops');
  assert.strictEqual(alice.getText().length, 4);
}

// 2. Duplicate / Tombstone delete idempotency
{
  const alice = new CRDTEngine('Alice', 4);
  const bob = new CRDTEngine('Bob', 4);

  const ins1 = alice.localInsert('X', 0);
  const ins2 = alice.localInsert('Y', 1);
  bob.applyRemoteOp(ins1);
  bob.applyRemoteOp(ins2);

  const delA = alice.localDelete(0);
  const delB = bob.localDelete(0);

  // Apply duplicate & cross deletes
  assert.strictEqual(alice.applyRemoteOp(ins1), false, 'Duplicate insert must be ignored');
  assert.strictEqual(alice.applyRemoteOp(delB), false, 'Concurrent delete on already deleted atom must be ignored');
  assert.strictEqual(bob.applyRemoteOp(delA), false, 'Symmetric concurrent delete ignored');

  assert.strictEqual(alice.getText(), 'Y');
  assert.strictEqual(bob.getText(), 'Y');
}

// 3. Base snapshot seeding + subsequent concurrent edits + computeDiff
{
  const seed = 'def hello():\n    print("Hi")';
  const a = new CRDTEngine('Alice', 4);
  const b = new CRDTEngine('Bob', 4);
  a.loadBaseSnapshot(seed);
  b.loadBaseSnapshot(seed);
  assert.strictEqual(a.getText(), seed);
  assert.strictEqual(b.getText(), seed);

  const opA = a.localInsert('!', seed.length - 2);
  const opB = b.localDelete(4); // delete 'h' in hello

  const resB = b.applyRemoteOpWithInfo(opA);
  const resA = a.applyRemoteOpWithInfo(opB);
  assert.strictEqual(resB.applied, true);
  assert.strictEqual(resA.applied, true);
  assert.strictEqual(a.getText(), b.getText(), 'Seeded engines must converge after edits');

  const diff = computeDiff('hello world', 'hello CodeSync world');
  assert.strictEqual(diff.index, 6);
  assert.strictEqual(diff.deleteCount, 0);
  assert.strictEqual(diff.insertText, 'CodeSync ');
}

// 4. Deep depth > 30 must not overflow 32-bit signed int & LSEQ-hash prepend convergence
{
  const alloc = new LSEQAllocator(4, 10);
  for (let d = 0; d <= 40; d++) {
    const mv = alloc.maxVal(d);
    assert.ok(mv > 0, `maxVal(${d}) must be strictly positive, got ${mv}`);
  }
  assert.strictEqual(alloc.maxVal(35), 2 ** 30);

  const deepLeft = new Array(36).fill(0);
  const deepRight = new Array(35).fill(0).concat([1]);
  const mid = alloc.allocateBetween(deepLeft, deepRight);
  assert.strictEqual(comparePos(deepLeft, mid), -1);
  assert.strictEqual(comparePos(mid, deepRight), -1);

  // Reverse prepend stress test (150 chars inserted at index 0)
  const p1 = new CRDTEngine('Prep1', 4);
  const p2 = new CRDTEngine('Prep2', 4);
  const ops = [];
  let maxDepth = 0;
  for (let i = 0; i < 150; i++) {
    const op = p1.localInsert(String.fromCharCode(65 + (i % 26)), 0);
    if (op.atom.pos.length > maxDepth) maxDepth = op.atom.pos.length;
    ops.push(op);
  }
  ops.slice().reverse().forEach((op) => p2.applyRemoteOp(op));
  assert.strictEqual(p1.getText(), p2.getText());
  assert.strictEqual(p1.getText().length, 150);
  assert.ok(maxDepth < 50, `Expected bounded depth under LSEQ-hash, got ${maxDepth}`);
}

console.log('[OK] All JS CRDT LSEQ unit tests passed!');
