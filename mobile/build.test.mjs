import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp,mkdir,writeFile,readdir,rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { build,assets } from './build.mjs';
test('bundle contains only allowlisted files',async()=>{
 const root=await mkdtemp(join(tmpdir(),'bosh-mobile-'));
 try{const source=join(root,'public'),output=join(root,'dist');
 await mkdir(join(source,'icons'),{recursive:true});
 for(const asset of assets)await writeFile(join(source,asset),'fixture');
 await writeFile(join(source,'root.php'),'not for mobile');
 await build(source,output);
 assert.deepEqual((await readdir(output)).sort(),['app.js','icons','index.html','leaflet','model.js','style.css']);
 assert.deepEqual((await readdir(join(output,'icons'))).sort(),assets.map(x=>x.split('/')[1]).sort());
 }finally{await rm(root,{recursive:true,force:true});}
});