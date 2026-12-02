import { mkdir, readFile, writeFile, rm, copyFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { resolve, dirname } from 'node:path';
const root = dirname(fileURLToPath(import.meta.url));
export const assets = ['icons/icon-180.png','icons/icon-192.png','icons/icon-512.png'];
export async function build(source = resolve(root,'../public'), output = resolve(root,'dist')) {
  await rm(output,{recursive:true,force:true});
  await mkdir(output,{recursive:true});
  for (const asset of assets) {
    await mkdir(dirname(resolve(output,asset)),{recursive:true});
    await copyFile(resolve(source,asset),resolve(output,asset));
  }
  for (const file of ['index.html','app.js','style.css']) {
    await writeFile(resolve(output,file),await readFile(resolve(root,'src',file)));
  }
}
if(process.argv[1] && resolve(process.argv[1])===fileURLToPath(import.meta.url)) await build();
