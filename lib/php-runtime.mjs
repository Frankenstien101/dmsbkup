import {PHP,loadPHPRuntime} from '@php-wasm/universal';
import {getPHPLoaderModule} from '@php-wasm/node-8-3';
import {readFile} from 'node:fs/promises';

// Each invocation gets its own PHP filesystem and SQL transaction state.
// Existing PHP handlers remain the only implementation of business processing.
export async function runBusinessHandler(input,session){
  const php=new PHP(await loadPHPRuntime(await getPHPLoaderModule()));
  try{
    const manifest=JSON.parse(await readFile(new URL('../handlers/manifest.json',import.meta.url),'utf8'));
    for(const {file} of manifest){
      php.mkdirTree('/app/'+file.slice(0,file.lastIndexOf('/')));
      php.writeFile('/app/'+file,await readFile(new URL('../handlers/'+file,import.meta.url)));
    }
    php.writeFile('/app/bridge.php',await readFile(new URL('./pdo-bridge.php',import.meta.url)));
    php.writeFile('/app/orders-compat.php',await readFile(new URL('./orders-compat.php',import.meta.url)));
    php.writeFile('/app/dispatch.php',await readFile(new URL('./dispatch.php',import.meta.url)));
    php.writeFile('/request.json',JSON.stringify(input));
    php.onMessage(message=>session.message(message));
    const response=await php.run({scriptPath:'/app/dispatch.php'});
    if(response.errors||response.exitCode)throw Error('Backup business handler failed.');
    const result=JSON.parse(response.text);
    if(!result.ok){const error=Error(result.message);error.status=result.status||422;throw error;}
    return result;
  }finally{await session.rollback();php.exit();}
}
