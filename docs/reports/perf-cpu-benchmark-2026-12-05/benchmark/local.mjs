import { readFileSync } from 'node:fs';
console.log(await (0, eval)(readFileSync(process.argv[2], 'utf8')));
