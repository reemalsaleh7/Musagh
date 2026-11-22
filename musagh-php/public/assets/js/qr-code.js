/*
 * Small QR code generator (ISO/IEC 18004), made for this project so that pairing links never leave the
 * computer: no external QR service and no third-party library.
 *
 *   QrCode.svg(text)     an <svg> element (black on white, with the required quiet zone)
 *   QrCode.matrix(text)  the modules as an array of rows of true (dark) / false (light)
 *
 * Supports what the pairing link needs: byte mode (UTF-8), error correction level M (about 15% of the code
 * may be damaged), versions 1 to 10 (up to 213 bytes), automatic mask choice.
 */

const QrCode = (function () {
  // Error correction level M, versions 1-10: [EC codewords per block, [number of blocks, data codewords per block], ...]
  const BLOCKS_M = [
    null,
    [10, [1, 16]], [16, [1, 28]], [26, [1, 44]], [18, [2, 32]], [24, [2, 43]],
    [16, [4, 27]], [18, [4, 31]], [22, [2, 38], [2, 39]], [22, [3, 36], [2, 37]], [26, [4, 43], [1, 44]],
  ];
  const ALIGNMENT = [null, [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];
  const FORMAT_BITS_M = 0;   // Level M is "00" in the format information

  /* ---------- Reed-Solomon over GF(256), polynomial 0x11D ---------- */

  function multiply(x, y) {
    let z = 0;
    for (let i = 7; i >= 0; i--) {
      z = (z << 1) ^ ((z >>> 7) * 0x11d);
      z ^= ((y >>> i) & 1) * x;
    }
    return z;
  }

  function divisor(degree) {
    const result = new Array(degree).fill(0);
    result[degree - 1] = 1;
    let root = 1;
    for (let i = 0; i < degree; i++) {
      for (let j = 0; j < degree; j++) {
        result[j] = multiply(result[j], root);
        if (j + 1 < degree) result[j] ^= result[j + 1];
      }
      root = multiply(root, 0x02);
    }
    return result;
  }

  function remainder(data, generator) {
    const result = new Array(generator.length).fill(0);
    data.forEach(function (byte) {
      const factor = byte ^ result.shift();
      result.push(0);
      generator.forEach(function (coefficient, i) { result[i] ^= multiply(coefficient, factor); });
    });
    return result;
  }

  /* ---------- Data codewords ---------- */

  function dataCapacity(version) {
    return BLOCKS_M[version].slice(1).reduce(function (sum, group) { return sum + group[0] * group[1]; }, 0);
  }

  function encodeData(bytes, version) {
    const bits = [];
    const push = function (value, length) { for (let i = length - 1; i >= 0; i--) bits.push((value >>> i) & 1); };
    push(0x4, 4);                                  // Byte mode
    push(bytes.length, version <= 9 ? 8 : 16);     // Character count
    bytes.forEach(function (byte) { push(byte, 8); });
    const capacityBits = dataCapacity(version) * 8;
    push(0, Math.min(4, capacityBits - bits.length));   // Terminator
    while (bits.length % 8 !== 0) bits.push(0);
    const codewords = [];
    for (let i = 0; i < bits.length; i += 8) codewords.push(parseInt(bits.slice(i, i + 8).join(""), 2));
    for (let pad = 0xec; codewords.length < dataCapacity(version); pad ^= 0xec ^ 0x11) codewords.push(pad);
    return codewords;
  }

  /** Splits the data into blocks, adds error correction, and interleaves them. */
  function addErrorCorrection(data, version) {
    const [ecLength, ...groups] = BLOCKS_M[version];
    const generator = divisor(ecLength);
    const dataBlocks = [];
    const ecBlocks = [];
    let offset = 0;
    groups.forEach(function (group) {
      for (let b = 0; b < group[0]; b++) {
        const block = data.slice(offset, offset + group[1]);
        offset += group[1];
        dataBlocks.push(block);
        ecBlocks.push(remainder(block, generator));
      }
    });
    const result = [];
    const longest = Math.max.apply(null, dataBlocks.map(function (block) { return block.length; }));
    for (let i = 0; i < longest; i++) dataBlocks.forEach(function (block) { if (i < block.length) result.push(block[i]); });
    for (let i = 0; i < ecLength; i++) ecBlocks.forEach(function (block) { result.push(block[i]); });
    return result;
  }

  /* ---------- Module placement ---------- */

  function build(codewords, version, mask) {
    const size = version * 4 + 17;
    const modules = [];
    const reserved = [];
    for (let y = 0; y < size; y++) { modules.push(new Array(size).fill(false)); reserved.push(new Array(size).fill(false)); }
    const set = function (x, y, dark) { modules[y][x] = dark; reserved[y][x] = true; };

    for (let i = 0; i < size; i++) { set(6, i, i % 2 === 0); set(i, 6, i % 2 === 0); }   // Timing patterns
    [[3, 3], [size - 4, 3], [3, size - 4]].forEach(function (centre) {                  // Finder patterns + separators
      for (let dy = -4; dy <= 4; dy++) {
        for (let dx = -4; dx <= 4; dx++) {
          const x = centre[0] + dx;
          const y = centre[1] + dy;
          const distance = Math.max(Math.abs(dx), Math.abs(dy));
          if (x >= 0 && x < size && y >= 0 && y < size) set(x, y, distance !== 2 && distance !== 4);
        }
      }
    });
    const positions = ALIGNMENT[version];                                                  // Alignment patterns
    const last = positions.length - 1;
    positions.forEach(function (cy, i) {
      positions.forEach(function (cx, j) {
        if ((i === 0 && j === 0) || (i === 0 && j === last) || (i === last && j === 0)) return;
        for (let dy = -2; dy <= 2; dy++) {
          for (let dx = -2; dx <= 2; dx++) set(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
        }
      });
    });
    drawFormat(set, size, mask);
    if (version >= 7) drawVersion(set, size, version);

    // Data bits in the zig-zag order (two columns at a time, from the bottom right)
    let bit = 0;
    for (let right = size - 1; right >= 1; right -= 2) {
      if (right === 6) right = 5;
      for (let vertical = 0; vertical < size; vertical++) {
        for (let j = 0; j < 2; j++) {
          const x = right - j;
          const upward = ((right + 1) & 2) === 0;
          const y = upward ? size - 1 - vertical : vertical;
          if (!reserved[y][x] && bit < codewords.length * 8) {
            modules[y][x] = ((codewords[bit >>> 3] >>> (7 - (bit & 7))) & 1) === 1;
            bit++;
          }
        }
      }
    }
    for (let y = 0; y < size; y++) {
      for (let x = 0; x < size; x++) {
        if (!reserved[y][x] && maskBit(mask, x, y)) modules[y][x] = !modules[y][x];
      }
    }
    return modules;
  }

  function drawFormat(set, size, mask) {
    const data = (FORMAT_BITS_M << 3) | mask;
    let rem = data;
    for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
    const bits = ((data << 10) | rem) ^ 0x5412;
    const bitAt = function (i) { return ((bits >>> i) & 1) === 1; };
    for (let i = 0; i <= 5; i++) set(8, i, bitAt(i));
    set(8, 7, bitAt(6));
    set(8, 8, bitAt(7));
    set(7, 8, bitAt(8));
    for (let i = 9; i < 15; i++) set(14 - i, 8, bitAt(i));
    for (let i = 0; i < 8; i++) set(size - 1 - i, 8, bitAt(i));
    for (let i = 8; i < 15; i++) set(8, size - 15 + i, bitAt(i));
    set(8, size - 8, true);   // Always-dark module
  }

  function drawVersion(set, size, version) {
    let rem = version;
    for (let i = 0; i < 12; i++) rem = (rem << 1) ^ ((rem >>> 11) * 0x1f25);
    const bits = (version << 12) | rem;
    for (let i = 0; i < 18; i++) {
      const dark = ((bits >>> i) & 1) === 1;
      const a = size - 11 + (i % 3);
      const b = Math.floor(i / 3);
      set(a, b, dark);
      set(b, a, dark);
    }
  }

  function maskBit(mask, x, y) {
    switch (mask) {
      case 0: return (x + y) % 2 === 0;
      case 1: return y % 2 === 0;
      case 2: return x % 3 === 0;
      case 3: return (x + y) % 3 === 0;
      case 4: return (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0;
      case 5: return ((x * y) % 2) + ((x * y) % 3) === 0;
      case 6: return (((x * y) % 2) + ((x * y) % 3)) % 2 === 0;
      default: return (((x + y) % 2) + ((x * y) % 3)) % 2 === 0;
    }
  }

  /* ---------- Mask choice (the standard penalty rules) ---------- */

  function penalty(modules) {
    const size = modules.length;
    let score = 0;
    const lines = [];
    for (let i = 0; i < size; i++) {
      lines.push(modules[i]);
      lines.push(modules.map(function (row) { return row[i]; }));
    }
    lines.forEach(function (line) {
      let run = 1;
      for (let i = 1; i <= size; i++) {
        if (i < size && line[i] === line[i - 1]) { run++; continue; }
        if (run >= 5) score += run - 2;   // Rule 1: five or more of the same colour in a row
        run = 1;
      }
      const text = line.map(function (dark) { return dark ? "1" : "0"; }).join("");
      const finderLike = /(?=(10111010000|00001011101))/g;   // Rule 3: patterns that look like finder patterns
      while (finderLike.exec(text) !== null) { score += 40; finderLike.lastIndex++; }
    });
    let dark = 0;
    for (let y = 0; y < size; y++) {
      for (let x = 0; x < size; x++) {
        if (modules[y][x]) dark++;
        if (x < size - 1 && y < size - 1) {   // Rule 2: 2x2 blocks of one colour
          const c = modules[y][x];
          if (modules[y][x + 1] === c && modules[y + 1][x] === c && modules[y + 1][x + 1] === c) score += 3;
        }
      }
    }
    score += Math.floor(Math.abs(dark * 20 - size * size * 10) / (size * size)) * 10;   // Rule 4: balance
    return score;
  }

  function matrix(text) {
    const bytes = Array.from(new TextEncoder().encode(text));
    let version = 1;
    while (version <= 10 && 4 + (version <= 9 ? 8 : 16) + bytes.length * 8 > dataCapacity(version) * 8) version++;
    if (version > 10) throw new Error("Text too long for a QR code");
    const codewords = addErrorCorrection(encodeData(bytes, version), version);
    let best = null;
    let bestScore = Infinity;
    for (let mask = 0; mask < 8; mask++) {
      const candidate = build(codewords, version, mask);
      const score = penalty(candidate);
      if (score < bestScore) { best = candidate; bestScore = score; }
    }
    return best;
  }

  function svg(text) {
    const modules = matrix(text);
    const quiet = 4;
    const total = modules.length + quiet * 2;
    let path = "";
    modules.forEach(function (row, y) {
      row.forEach(function (dark, x) { if (dark) path += "M" + (x + quiet) + " " + (y + quiet) + "h1v1h-1z"; });
    });
    const ns = "http://www.w3.org/2000/svg";
    const image = document.createElementNS(ns, "svg");
    image.setAttribute("viewBox", "0 0 " + total + " " + total);
    image.setAttribute("shape-rendering", "crispEdges");
    image.setAttribute("role", "img");
    const background = document.createElementNS(ns, "rect");
    background.setAttribute("width", String(total));
    background.setAttribute("height", String(total));
    background.setAttribute("fill", "#ffffff");
    const shape = document.createElementNS(ns, "path");
    shape.setAttribute("d", path);
    shape.setAttribute("fill", "#000000");
    image.append(background, shape);
    return image;
  }

  return { svg: svg, matrix: matrix };
})();
