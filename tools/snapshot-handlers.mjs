import {readFile,writeFile,mkdir} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {fileURLToPath} from 'node:url';
import path from 'node:path';

const root=path.resolve(fileURLToPath(new URL('../..',import.meta.url)));
const target=path.resolve(fileURLToPath(new URL('../handlers',import.meta.url)));
const files=[
  'DB/seller_code.php',
  ...['orders','catalog','transaction_date','van','remittances','stores','store_images','config','relocations','store_requests']
    .map(name=>`mobile dms/backend/${name}.php`),
];
const manifest=[];
for(const name of files){
  const data=Buffer.from((await readFile(path.join(root,name),'utf8')).replace(/\r\n/g,'\n'));
  await mkdir(path.dirname(path.join(target,name)),{recursive:true});
  await writeFile(path.join(target,name),data);
  manifest.push({file:name,sha256:createHash('sha256').update(data).digest('hex')});
}
await writeFile(path.join(target,'manifest.json'),JSON.stringify(manifest,null,2)+'\n');
console.log(`Copied ${manifest.length} existing business handlers without credentials.`);
