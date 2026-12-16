'use strict';

// Incremental SHA-256 using the compression steps from FIPS 180-4.
class UploadSHA256 {
    static constants = new Uint32Array([
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
        0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
        0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
        0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
        0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
        0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
    ]);

    constructor() {
        this.state = new Uint32Array([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
            0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]);
        this.schedule = new Uint32Array(64);
        this.pending = new Uint8Array(64);
        this.pendingView = new DataView(this.pending.buffer);
        this.used = 0;
        this.bytes = 0;
    }

    update(data) {
        const view = new DataView(data.buffer, data.byteOffset, data.byteLength);
        let offset = 0;
        this.bytes += data.length;
        if (this.used) {
            const count = Math.min(64 - this.used, data.length);
            this.pending.set(data.subarray(0, count), this.used);
            this.used += count;
            offset += count;
            if (this.used < 64) return;
            this.block(this.pendingView, 0);
            this.used = 0;
        }
        for (; offset + 64 <= data.length; offset += 64) this.block(view, offset);
        this.used = data.length - offset;
        if (this.used) this.pending.set(data.subarray(offset), 0);
    }

    block(view, offset) {
        const w = this.schedule;
        const k = UploadSHA256.constants;
        for (let i = 0; i < 16; i++) w[i] = view.getUint32(offset + i * 4);
        for (let i = 16; i < 64; i++) {
            const first = w[i - 15];
            const second = w[i - 2];
            const spread1 = (first >>> 7 | first << 25) ^ (first >>> 18 | first << 14) ^ (first >>> 3);
            const spread2 = (second >>> 17 | second << 15) ^ (second >>> 19 | second << 13) ^ (second >>> 10);
            w[i] = w[i - 16] + spread1 + w[i - 7] + spread2;
        }
        const state = this.state;
        let a = state[0], b = state[1], c = state[2], d = state[3];
        let e = state[4], f = state[5], g = state[6], h = state[7];
        for (let i = 0; i < 64; i++) {
            const upperE = (e >>> 6 | e << 26) ^ (e >>> 11 | e << 21) ^ (e >>> 25 | e << 7);
            const upperA = (a >>> 2 | a << 30) ^ (a >>> 13 | a << 19) ^ (a >>> 22 | a << 10);
            const choose = (e & f) ^ (~e & g);
            const majority = (a & b) ^ (a & c) ^ (b & c);
            const first = (h + upperE + choose + k[i] + w[i]) | 0;
            const second = (upperA + majority) | 0;
            h = g; g = f; f = e; e = (d + first) | 0;
            d = c; c = b; b = a; a = (first + second) | 0;
        }
        this.state[0] += a; this.state[1] += b; this.state[2] += c; this.state[3] += d;
        this.state[4] += e; this.state[5] += f; this.state[6] += g; this.state[7] += h;
    }

    hex() {
        this.pending.fill(0, this.used);
        this.pending[this.used] = 128;
        if (this.used >= 56) {
            this.block(this.pendingView, 0);
            this.pending.fill(0);
        }
        this.pendingView.setUint32(56, Math.floor(this.bytes / 0x20000000));
        this.pendingView.setUint32(60, this.bytes * 8);
        this.block(this.pendingView, 0);
        return Array.from(this.state, word => word.toString(16).padStart(8, '0')).join('');
    }
}
