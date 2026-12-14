import test from 'node:test';
import assert from 'node:assert/strict';
import {replayCharge24} from './charge24-replay.mjs';
const catalog = {stations:[1,2].map(id=>({operator:'Charge24',id:'charge24:'+id,connectors:[{id:'1',status:'AVAILABLE'}]}))};
const point = {id:1,updatedAt:100,status:'active',isOpen:true,connectors:[{connectorId:1,status:'Available'}]};
const run = (docs,t=101)=>replayCharge24(catalog,docs,t,10);
test('Only observed ports get availability',()=>{
  assert.deepEqual(run([point]).counts,{AVAILABLE:1,UNKNOWN:1});
  assert.equal(run([{...point,id:3}]).counts.UNKNOWN,2);
});
test('Duplicate does not renew TTL; future data ignored',()=>{
  assert.equal(run([point,point],110).counts.UNKNOWN,2);
  assert.equal(run([point],99).counts.UNKNOWN,2);
});
test('Newer offline, deleted or incomplete snapshots override old availability',()=>{
  for (const patch of [{status:'off'},{deleted:true},{connectors:[]},{isOpen:false}]) {
    const result=run([{...point,...patch,updatedAt:101},point]);
    assert.equal(result.stats.older,1);
    assert.equal(result.counts.AVAILABLE,undefined);
  }
});
test('Conflicting states at equal timestamps invalidate availability',()=>{
  assert.equal(run([point,{...point,status:'off'},point]).counts.UNKNOWN,2);
});
