// Run only inside the disposable site APK build, after the last Capacitor sync.
import {readFile, writeFile, copyFile} from 'node:fs/promises';

const dir='android/app/src/main/java/kg/bosh/tesla/';
const activity=dir+'MainActivity.java';
const java=await readFile(activity,'utf8');
const anchor='super.onCreate(savedInstanceState);';
if(java.split(anchor).length!==2 || java.includes('BoshSiteApkPlugin')) throw Error('Unexpected Android activity');
await copyFile('site-apk/BoshSiteApkPlugin.java',dir+'BoshSiteApkPlugin.java');
await writeFile(activity,java.replace(anchor,'registerPlugin(BoshSiteApkPlugin.class);\n        '+anchor));
