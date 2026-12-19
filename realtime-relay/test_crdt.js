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

// 5. Burst-scoped sub-tree allocation prevents character interleaving on concurrent offline typing
{
  for (let round = 0; round < 30; round++) {
    const alice = new CRDTEngine(`Alice_${round}`, 4);
    const bob = new CRDTEngine(`Bob_${round}`, 4);

    // Seed shared prefix "hello huy"
    const seedOps = [];
    const baseText = 'hello huy';
    for (let i = 0; i < baseText.length; i++) {
      const op = alice.localInsert(baseText[i], i);
      seedOps.push(op);
      bob.applyRemoteOp(op);
    }
    assert.strictEqual(alice.getText(), baseText);
    assert.strictEqual(bob.getText(), baseText);

    // Offline concurrent bursts at the exact same position (index 9)
    const aliceSuffix = ' hieu nha';
    const bobSuffix = ' duc nha';
    const aliceOps = [];
    const bobOps = [];

    for (let i = 0; i < aliceSuffix.length; i++) {
      const op = alice.localInsert(aliceSuffix[i], baseText.length + i);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      aliceOps.push(op);
    }
    for (let i = 0; i < bobSuffix.length; i++) {
      const op = bob.localInsert(bobSuffix[i], baseText.length + i);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      bobOps.push(op);
    }

    // Reconnect and exchange operations
    bobOps.forEach((op) => alice.applyRemoteOp(op));
    aliceOps.forEach((op) => bob.applyRemoteOp(op));

    assert.strictEqual(alice.getText(), bob.getText(), 'Both clients must converge');
    const finalText = alice.getText();
    const expectedA = 'hello huy hieu nha duc nha';
    const expectedB = 'hello huy duc nha hieu nha';
    assert.ok(
      finalText === expectedA || finalText === expectedB,
      `Round ${round}: expected non-interleaved phrase, got "${finalText}"`
    );
  }
}

// 6. Hieu scenario regression: mid-line edit/replace + concurrent offline append
{
  for (let round = 0; round < 50; round++) {
    // Subcase A: Online Client B inserts "hoang " before "huy" and appends " nenha",
    // while Offline Client A appends " hieu nhe ae" at the end of "hello huy".
    const a1 = new CRDTEngine(`HieuA_${round}`, 4);
    const b1 = new CRDTEngine(`HieuB_${round}`, 4);
    const base = 'hello huy';
    for (let i = 0; i < base.length; i++) {
      const op = a1.localInsert(base[i], i);
      b1.applyRemoteOp(op);
    }

    const offlineOps1 = [];
    for (const ch of ' hieu nhe ae') {
      const op = a1.localInsert(ch, a1.getText().length);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      offlineOps1.push(op);
    }

    const onlineOps1 = [];
    const insPrefix = 'hoang ';
    for (let i = 0; i < insPrefix.length; i++) {
      const op = b1.localInsert(insPrefix[i], 6 + i);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      onlineOps1.push(op);
    }
    for (const ch of ' nenha') {
      const op = b1.localInsert(ch, b1.getText().length);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      onlineOps1.push(op);
    }

    onlineOps1.forEach((op) => a1.applyRemoteOp(op));
    offlineOps1.forEach((op) => b1.applyRemoteOp(op));
    assert.strictEqual(a1.getText(), b1.getText());
    const text1 = a1.getText();
    assert.ok(
      text1 === 'hello hoang huy hieu nhe ae nenha' ||
        text1 === 'hello hoang huy nenha hieu nhe ae',
      `Subcase A Round ${round}: unexpected "${text1}"`
    );

    // Subcase B: Online Client B deletes "uy" and types "oang huy nenha",
    // while Offline Client A appends " hieu nhe ae".
    const a2 = new CRDTEngine(`HieuA2_${round}`, 4);
    const b2 = new CRDTEngine(`HieuB2_${round}`, 4);
    for (let i = 0; i < base.length; i++) {
      const op = a2.localInsert(base[i], i);
      b2.applyRemoteOp(op);
    }

    const offlineOps2 = [];
    for (const ch of ' hieu nhe ae') {
      const op = a2.localInsert(ch, a2.getText().length);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      offlineOps2.push(op);
    }

    const onlineOps2 = [];
    onlineOps2.push(b2.localDelete(7));
    onlineOps2.push(b2.localDelete(7));
    const retype = 'oang huy nenha';
    for (let i = 0; i < retype.length; i++) {
      const op = b2.localInsert(retype[i], 7 + i);
      assert.ok(op.atom.pos.length <= 64, 'pos length must fit relay validator');
      onlineOps2.push(op);
    }

    onlineOps2.forEach((op) => a2.applyRemoteOp(op));
    offlineOps2.forEach((op) => b2.applyRemoteOp(op));
    assert.strictEqual(a2.getText(), b2.getText());
    const text2 = a2.getText();
    assert.ok(
      text2 === 'hello hoang huy nenha hieu nhe ae' ||
        text2 === 'hello h hieu nhe aeoang huy nenha',
      `Subcase B Round ${round}: unexpected "${text2}"`
    );
  }
}

console.log('[OK] All JS CRDT LSEQ unit tests passed!');
