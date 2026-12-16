'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const root = process.argv[2] || path.resolve(__dirname, '..');
const code = fs.readFileSync(path.join(root, 'downloadFileManager/assets/js/upload-hash.js'), 'utf8');
const Hasher = vm.runInNewContext(code + '\nUploadSHA256');

function check(data, slices) {
    const hasher = new Hasher();
    const independent = crypto.createHash('sha256');
    let offset = 0;
    for (const length of slices) {
        const chunk = data.subarray(offset, offset + length);
        hasher.update(chunk);
        independent.update(chunk);
        offset += chunk.length;
    }
    assert.equal(offset, data.length);
    assert.equal(hasher.hex(), independent.digest('hex'));
}

for (const length of [0, 1, 55, 56, 63, 64, 65, 127, 128, 4097, 1048576]) {
    const sample = crypto.randomBytes(length);
    check(sample, [length]);
    check(sample, [1, 17, 47, 128, length]);
}
const unicode = Buffer.from('فیلم‌باز 🎬\u0000 SHA-256', 'utf8');
check(unicode, [5, 1, 10, unicode.length]);

// Verify the 64-bit bit-length encoding without reporting a multi-GiB file digest.
for (const offset of [2 ** 29 - 1, 2 ** 29, 2 ** 32, 2 ** 32 + 65, 2 ** 40]) {
    const state = new Hasher();
    state.bytes = offset;
    let encoded;
    state.block = view => { encoded = (BigInt(view.getUint32(56)) << 32n) | BigInt(view.getUint32(60)); };
    state.hex();
    assert.equal(encoded, BigInt(offset) * 8n);
}

function checkStream(filename, limit) {
    const stream = fs.openSync(filename, 'r');
    const buffer = Buffer.alloc(1048576);
    const hasher = new Hasher();
    const independent = crypto.createHash('sha256');
    let offset = 0;
    try {
        while (offset < limit) {
            const count = fs.readSync(stream, buffer, 0, Math.min(buffer.length, limit - offset), offset);
            assert.ok(count > 0);
            const bytes = buffer.subarray(0, count);
            hasher.update(bytes);
            independent.update(bytes);
            offset += count;
        }
    } finally {
        fs.closeSync(stream);
    }
    const digest = hasher.hex();
    assert.equal(digest, independent.digest('hex'));
    return {bytes: offset, sha256: digest};
}

const acceptance = process.argv[3];
console.log(JSON.stringify({vectors: 23, counters: 5, files: acceptance
    ? [checkStream(acceptance, 50 * 1048576), checkStream(acceptance, 200 * 1048576)] : []}));
