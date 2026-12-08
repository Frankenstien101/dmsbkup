import {readFile} from 'node:fs/promises';
import {createHash} from 'node:crypto';
const manifest=JSON.parse(await readFile(new URL('../handlers/manifest.json',import.meta.url),'utf8'));
for(const {file,sha256} of manifest){
  const bytes=await readFile(new URL('../handlers/'+file,import.meta.url));
  if(createHash('sha256').update(bytes).digest('hex')!==sha256)throw Error('Business handler changed: '+file);
}
await import('../api/sync.mjs');
console.log('Vercel Node.js entry point and business-handler checksums verified.');
