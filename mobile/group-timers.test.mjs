import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';

const html = readFileSync(new URL('../public/index.html', import.meta.url),'utf8');
const code = ['activeWaitsStation','activeWaitsRemaining','syncActiveWaits','syncConnectorActivity']
  .map(name => html.split('function '+name+'(')[1].split('\n}')[0])
  .map((body,i) => 'function '+['activeWaitsStation','activeWaitsRemaining','syncActiveWaits','syncConnectorActivity'][i]+'('+body+'\n}').join('\n');

for (const count of [0,1,2,3,10,11]) test('Live Activity with '+count+' waits', async () => {
  const calls=[];
  const ctx={stations:[{id:'group',name:'Site',devices:[{id:'s1'}]}],
    connectorActivity:{sync: x=>calls.push(x)},connectorActivityQueue:Promise.resolve(),
    activeWaitsRevision:0,renderActiveWaits(){},console,Date:{now:()=>100000},
    data:{serverTime:50,active:Array.from({length:count+1},(_,id)=>({
      id,stationId:'s'+id,type:'CCS2',expiresAt:50+id*600
    })).reverse()}};
  vm.runInNewContext(code+'\nsyncConnectorActivity(data);syncConnectorActivity({});',ctx);
  await ctx.connectorActivityQueue;
  assert.equal(calls[0].waits.length,Math.min(10,count));
  assert.equal(calls[1].waits.length,0);
  if (count) assert.equal(calls[0].station,'Site');
  calls[0].waits.forEach((item,i)=>{
    assert.equal(item.id,String(i+1));
    assert.equal(item.expiresAt,100+(i+1)*600);
  });
});
