import test from 'node:test';
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {runInNewContext} from 'node:vm';

const source=await readFile(new URL('../public/app-update.js',import.meta.url),'utf8');
const url='https://charge.bosh.kg/BoshCharge-3.apk';
async function launch({site=true,build=2,overrides={},lang='ru',storage=new Map()}={}){
  const state={};
  const plugin={
    installed:async()=>({versionCode:build,version:'2'}),
    browse:async args=>{state.opened=args.url;}
  };
  const apk={enabled:true,version:'1.0',versionCode:3,url,mode:'required',minimum_version:'1.0',...overrides};
  const platform={native:true,fetchData:async path=>{
    state.path=path;
    return {ok:true,json:async()=>({apk,android:{...apk,version:'3.0'}})};
  }};
  const document={
    querySelector:s=>s.startsWith('meta')?{content:'2'}:null,
    getElementById:()=>null,addEventListener(){},body:{append(){}},
    createElement:()=>({
      style:{},setAttribute(){},addEventListener(k,f){this[k+'Handler']=f;},
      append(...children){this.children=[...(this.children||[]),...children];},
      showModal(){state.dialog=this;},close(){state.closed=true;}
    })
  };
  const Capacitor={getPlatform:()=>'android',isPluginAvailable:()=>site,Plugins:{BoshSiteApk:plugin}};
  runInNewContext(source,{URL,document,navigator:{language:lang},window:{TeslaMapPlatform:platform,Capacitor},
    localStorage:{getItem:k=>storage.get(k),setItem:(k,v)=>storage.set(k,v)}});
  await new Promise(resolve=>setImmediate(resolve));
  return state;
}
test('Site uses installed code and allows postponement per code',async()=>{
  const storage=new Map();
  const state=await launch({storage});
  assert.equal(state.path,'/api/app-update.php?channel=apk');
  state.dialog.children[4].clickHandler();
  assert.ok(state.closed);
  assert.equal((await launch({storage})).dialog,undefined);
  assert.ok((await launch({storage,overrides:{versionCode:4}})).dialog);
});
test('Only user action opens the site browser',async()=>{
  const state=await launch({lang:'ky-KG'});
  const button=state.dialog.children[3];
  assert.equal(button.textContent,'Жаңыртуу');
  assert.equal(state.opened,undefined);
  await button.clickHandler();
  assert.equal(state.opened,url);
});
test('Play ignores site data and rejects APK instead of a store link',async()=>{
  const state=await launch({site:false});
  assert.equal(state.path,'/api/app-update.php');
  assert.equal(state.dialog,undefined);
});
test('No prompt for disabled, stale or untrusted releases',async()=>{
  for(const overrides of [{enabled:false},{versionCode:1},{versionCode:2},{versionCode:'3'},
    {url:'https://charge.bosh.kg.example/BoshCharge.apk'},{url:'http://charge.bosh.kg/BoshCharge.apk'}])
    assert.equal((await launch({overrides})).dialog,undefined);
});
