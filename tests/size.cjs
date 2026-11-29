const fs = require('node:fs');
const zlib = require('node:zlib');
let total = 0;
for (const file of ['assets/consent.js', 'assets/consent.css']) {
    const bytes = fs.readFileSync(file); const compressed = zlib.gzipSync(bytes).length;
    total += compressed; console.log(`${file}: ${bytes.length} bytes; gzip ${compressed} bytes`);
}
console.log(`Total gzip: ${total} / 15360 bytes`);
if (total > 15360) process.exitCode = 1;
