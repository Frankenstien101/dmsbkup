import {spawnSync} from 'node:child_process';
import {mkdir,writeFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';
const root=fileURLToPath(new URL('../..',import.meta.url));
const tracked=['mobile dms/backend/api.php','mobile dms/frontend/App.tsx','mobile dms/frontend/src/connectivity.ts','mobile dms/frontend/src/data.ts'];
const added=['mobile dms/backend/backup_identity.php','mobile dms/frontend/src/backup-sync-policy.ts','mobile dms/tools/backup-sync-policy.test.mjs'];
const diff=spawnSync('git',['diff','--',...tracked],{cwd:root,encoding:'utf8'});
if(diff.status!==0)throw Error(diff.stderr);
let patch=diff.stdout;
for(const file of added){
  const result=spawnSync('git',['diff','--no-index','--','NUL',file],{cwd:root,encoding:'utf8'});
  if(result.status!==1)throw Error(result.stderr||'Missing integration file: '+file);
  patch+=result.stdout;
}
await mkdir(new URL('../integration',import.meta.url),{recursive:true});
await writeFile(new URL('../integration/mobile-fallback.patch',import.meta.url),patch);
console.log('Prepared mobile integration saved separately from the Vercel API.');
