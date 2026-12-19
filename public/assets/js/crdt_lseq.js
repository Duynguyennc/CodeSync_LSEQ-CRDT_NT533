/**
 * CodeSync Browser-Side Sequence CRDT Engine (LSEQ Boundary+ Allocation)
 * Ported directly from NT533 Distributed Computing Systems Core/crdt_core.py
 * Works identically in both Browser (window.CodeSyncCRDT) and Node.js (module.exports).
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.CodeSyncCRDT = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  function comparePos(posA, posB) {
    const len = Math.min(posA.length, posB.length);
    for (let i = 0; i < len; i++) {
      if (posA[i] < posB[i]) return -1;
      if (posA[i] > posB[i]) return 1;
    }
    if (posA.length < posB.length) return -1;
    if (posA.length > posB.length) return 1;
    return 0;
  }

  function compareAtom(a, b) {
    const posCmp = comparePos(a.pos, b.pos);
    if (posCmp !== 0) return posCmp;
    if (a.site_id < b.site_id) return -1;
    if (a.site_id > b.site_id) return 1;
    if (a.clock < b.clock) return -1;
    if (a.clock > b.clock) return 1;
    return 0;
  }

  function sameAtomId(a, b) {
    return (
      comparePos(a.pos, b.pos) === 0 &&
      a.site_id === b.site_id &&
      a.clock === b.clock
    );
  }

  function prefixEqual(a, b, depth) {
    for (let i = 0; i < depth; i++) {
      const va = i < a.length ? a[i] : 0;
      const vb = i < b.length ? b[i] : 0;
      if (va !== vb) return false;
    }
    return true;
  }

  function hashString32(str) {
    let hash = 2166136261;
    const s = String(str || '');
    for (let i = 0; i < s.length; i++) {
      hash ^= s.charCodeAt(i);
      hash = Math.imul(hash, 16777619);
    }
    return hash >>> 0;
  }

  class LSEQAllocator {
    constructor(baseBit = 4, step = 10) {
      this.baseBit = baseBit;
      this.step = step;
      this.START_POS = [0];
      this.END_POS = [2 ** baseBit]; // 16
    }

    maxVal(depth) {
      return 2 ** Math.min(30, this.baseBit + depth);
    }

    _strategyForPrefix(prefix, depth) {
      if (depth === 0) return '+';
      let hash = 2166136261;
      for (let i = 0; i < prefix.length; i++) {
        hash ^= prefix[i] & 0xffffffff;
        hash = Math.imul(hash, 16777619);
      }
      hash ^= depth;
      hash = Math.imul(hash, 16777619);
      return (hash >>> 0) % 2 === 0 ? '+' : '-';
    }

    allocateBetween(leftPos, rightPos, preferredStrategy = null) {
      let depth = 0;
      const prefix = [];

      while (true) {
        const maxD = this.maxVal(depth);
        const lVal = depth < leftPos.length ? leftPos[depth] : 0;

        let rVal;
        if (depth < rightPos.length && prefixEqual(leftPos, rightPos, depth)) {
          rVal = rightPos[depth];
        } else {
          rVal = maxD;
        }

        const diff = rVal - lVal;
        if (diff > 1) {
          const stepVal = Math.min(this.step, diff - 1);
          const strategy = preferredStrategy || this._strategyForPrefix(prefix, depth);
          const offset = Math.floor(Math.random() * stepVal) + 1;
          const newVal = strategy === '+' ? lVal + offset : rVal - offset;
          return prefix.concat([newVal]);
        }
        prefix.push(lVal);
        depth += 1;
      }
    }

    /**
     * Cap phat nhanh con rieng cho mot chuoi go lien tiep (Burst-Scoped Sub-tree Allocation)
     * giup giam thieu hien tuong xen ke ky tu (Interleaving) khi nhieu client go dong thoi tai 1 vi tri.
     */
    allocateBurstAnchor(leftPos, rightPos, siteId) {
      const basePos = this.allocateBetween(leftPos, rightPos);
      if (basePos.length >= 32) {
        return { pos: basePos, ceiling: null };
      }
      const laneMax1 = this.maxVal(basePos.length);
      const bucket1 = 1 + (hashString32(siteId) % (laneMax1 - 2));

      if (basePos.length <= 30) {
        const laneMax2 = this.maxVal(basePos.length + 1);
        const bucket2 = 1 + (hashString32(`${siteId}:lane2`) % (laneMax2 - 2));
        return {
          pos: basePos.concat([bucket1, bucket2]),
          ceiling: basePos.concat([bucket1, bucket2 + 1]),
        };
      }

      return {
        pos: basePos.concat([bucket1]),
        ceiling: basePos.concat([bucket1 + 1]),
      };
    }

    /**
     * Chia deu toa do cho base snapshot de moi client khoi tao giong het nhau (Deterministic)
     */
    allocateDeterministicArray(count) {
      if (count <= 0) return [];
      const positions = [];
      let depth = 0;
      while (this.maxVal(depth) <= count + 1 && this.baseBit + depth < 30) {
        depth += 1;
      }
      const maxD = this.maxVal(depth);
      const stride = Math.max(1, Math.floor((maxD - 1) / (count + 1)));

      for (let i = 0; i < count; i++) {
        const prefix = new Array(depth).fill(0);
        const val = (i + 1) * stride;
        if (val < maxD) {
          prefix.push(val);
          positions.push(prefix);
        } else {
          // Fallback neu van ban rat dai
          const prev = positions[positions.length - 1] || this.START_POS;
          positions.push(this._deterministicMid(prev, this.END_POS));
        }
      }
      return positions;
    }

    _deterministicMid(leftPos, rightPos) {
      let depth = 0;
      const prefix = [];
      while (true) {
        const maxD = this.maxVal(depth);
        const lVal = depth < leftPos.length ? leftPos[depth] : 0;
        const rVal =
          depth < rightPos.length && prefixEqual(leftPos, rightPos, depth)
            ? rightPos[depth]
            : maxD;
        const diff = rVal - lVal;
        if (diff > 1) {
          return prefix.concat([lVal + 1]);
        }
        prefix.push(lVal);
        depth += 1;
      }
    }
  }

  class CRDTEngine {
    constructor(siteId, baseBit = 4) {
      this.siteId = String(siteId);
      this.clock = 0;
      this.allocator = new LSEQAllocator(baseBit, 10);

      this.sentinelStart = {
        pos: this.allocator.START_POS.slice(),
        site_id: '',
        clock: 0,
        value: '',
        is_deleted: true,
      };
      this.sentinelEnd = {
        pos: this.allocator.END_POS.slice(),
        site_id: '',
        clock: 0,
        value: '',
        is_deleted: true,
      };
      this.atoms = [this.sentinelStart, this.sentinelEnd];
      this._lastLocalInsertPos = null;
      this._burstCeilingPos = null;
    }

    /**
     * Nap noi dung goc (Snapshot tu MySQL hoac Relay) mot cach tat dinh (Deterministic)
     * de moi client trong phong deu co cung toa do Atom ban dau.
     */
    loadBaseSnapshot(text) {
      const normalized = String(text || '').replace(/\r\n/g, '\n');
      this.atoms = [this.sentinelStart, this.sentinelEnd];
      this._lastLocalInsertPos = null;
      this._burstCeilingPos = null;
      if (!normalized.length) return;

      const positions = this.allocator.allocateDeterministicArray(normalized.length);
      const middle = [];
      for (let i = 0; i < normalized.length; i++) {
        middle.push({
          pos: positions[i],
          site_id: '__base__',
          clock: i + 1,
          value: normalized[i],
          is_deleted: false,
        });
      }
      this.atoms = [this.sentinelStart].concat(middle, [this.sentinelEnd]);
    }

    _getVisibleAtoms() {
      const res = [];
      for (let i = 1; i < this.atoms.length - 1; i++) {
        if (!this.atoms[i].is_deleted) {
          res.push(this.atoms[i]);
        }
      }
      return res;
    }

    _bisectLeft(targetAtom) {
      let lo = 0;
      let hi = this.atoms.length;
      while (lo < hi) {
        const mid = (lo + hi) >> 1;
        if (compareAtom(this.atoms[mid], targetAtom) < 0) {
          lo = mid + 1;
        } else {
          hi = mid;
        }
      }
      return lo;
    }

    localInsert(char, visualIndex) {
      this.clock += 1;
      const visible = this._getVisibleAtoms();

      let leftPos;
      let rightPos;
      if (visualIndex <= 0) {
        leftPos = this.sentinelStart.pos;
        rightPos = visible.length > 0 ? visible[0].pos : this.sentinelEnd.pos;
      } else if (visualIndex >= visible.length) {
        leftPos = visible[visible.length - 1].pos;
        rightPos = this.sentinelEnd.pos;
      } else {
        leftPos = visible[visualIndex - 1].pos;
        rightPos = visible[visualIndex].pos;
      }

      let newPos;
      const isContinuingBurst =
        this._lastLocalInsertPos !== null &&
        this._burstCeilingPos !== null &&
        comparePos(leftPos, this._lastLocalInsertPos) === 0 &&
        comparePos(leftPos, this._burstCeilingPos) < 0;

      if (isContinuingBurst) {
        const effectiveRightPos =
          comparePos(this._burstCeilingPos, rightPos) < 0
            ? this._burstCeilingPos
            : rightPos;
        newPos = this.allocator.allocateBetween(leftPos, effectiveRightPos, '+');
      } else {
        const anchor = this.allocator.allocateBurstAnchor(leftPos, rightPos, this.siteId);
        newPos = anchor.pos;
        this._burstCeilingPos = anchor.ceiling;
      }

      this._lastLocalInsertPos = newPos.slice();

      const newAtom = {
        pos: newPos,
        site_id: this.siteId,
        clock: this.clock,
        value: char,
        is_deleted: false,
      };

      const idx = this._bisectLeft(newAtom);
      this.atoms.splice(idx, 0, newAtom);

      return {
        action: 'insert',
        client_id: this.siteId,
        atom: {
          pos: newAtom.pos.slice(),
          clock: newAtom.clock,
          value: newAtom.value,
        },
      };
    }

    localDelete(visualIndex) {
      const visible = this._getVisibleAtoms();
      if (visualIndex < 0 || visualIndex >= visible.length) {
        return null;
      }

      const targetAtom = visible[visualIndex];
      targetAtom.is_deleted = true;
      this.clock += 1;
      this._lastLocalInsertPos = null;
      this._burstCeilingPos = null;

      return {
        action: 'delete',
        client_id: this.siteId,
        target: {
          pos: targetAtom.pos.slice(),
          origin_client: targetAtom.site_id,
          clock: targetAtom.clock,
        },
      };
    }

    applyRemoteOpWithInfo(op) {
      if (!op || !op.action) {
        return { applied: false, action: 'unknown', visible_index: -1 };
      }

      if (op.action === 'insert') {
        const atomData = op.atom;
        const newAtom = {
          pos: atomData.pos.slice(),
          site_id: String(op.client_id),
          clock: Number(atomData.clock),
          value: String(atomData.value),
          is_deleted: false,
        };

        const idx = this._bisectLeft(newAtom);
        if (idx < this.atoms.length && sameAtomId(this.atoms[idx], newAtom)) {
          return { applied: false, action: 'insert', visible_index: -1 };
        }

        this.atoms.splice(idx, 0, newAtom);
        let visibleIndex = 0;
        for (let i = 1; i < idx; i++) {
          if (!this.atoms[i].is_deleted) visibleIndex += 1;
        }
        return { applied: true, action: 'insert', visible_index: visibleIndex };
      }

      if (op.action === 'delete') {
        const target = op.target;
        const searchAtom = {
          pos: target.pos,
          site_id: String(target.origin_client),
          clock: Number(target.clock),
        };
        const idx = this._bisectLeft(searchAtom);
        if (idx >= 1 && idx < this.atoms.length - 1 && sameAtomId(this.atoms[idx], searchAtom)) {
          const atom = this.atoms[idx];
          if (atom.is_deleted) {
            return { applied: false, action: 'delete', visible_index: -1 };
          }
          let visibleIndex = 0;
          for (let i = 1; i < idx; i++) {
            if (!this.atoms[i].is_deleted) visibleIndex += 1;
          }
          atom.is_deleted = true;
          return { applied: true, action: 'delete', visible_index: visibleIndex };
        }
        return { applied: false, action: 'delete', visible_index: -1 };
      }

      return { applied: false, action: String(op.action), visible_index: -1 };
    }

    applyRemoteOp(op) {
      return Boolean(this.applyRemoteOpWithInfo(op).applied);
    }

    getText() {
      const visible = this._getVisibleAtoms();
      let out = '';
      for (let i = 0; i < visible.length; i++) {
        out += visible[i].value;
      }
      return out;
    }

    getDebugState() {
      const list = [];
      for (let i = 1; i < this.atoms.length - 1; i++) {
        const a = this.atoms[i];
        list.push({
          pos: a.pos.slice(),
          site_id: a.site_id,
          clock: a.clock,
          value: a.value,
          is_deleted: a.is_deleted,
        });
      }
      return list;
    }
  }

  function computeDiff(oldText, newText) {
    let prefixLen = 0;
    const minLen = Math.min(oldText.length, newText.length);
    while (prefixLen < minLen && oldText[prefixLen] === newText[prefixLen]) {
      prefixLen += 1;
    }

    let oldSuffix = oldText.length - 1;
    let newSuffix = newText.length - 1;
    while (
      oldSuffix >= prefixLen &&
      newSuffix >= prefixLen &&
      oldText[oldSuffix] === newText[newSuffix]
    ) {
      oldSuffix -= 1;
      newSuffix -= 1;
    }

    return {
      index: prefixLen,
      deleteCount: oldSuffix - prefixLen + 1,
      insertText: newText.slice(prefixLen, newSuffix + 1),
    };
  }

  return {
    CRDTEngine,
    LSEQAllocator,
    comparePos,
    compareAtom,
    computeDiff,
  };
});
