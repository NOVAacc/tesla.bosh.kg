import test from 'node:test';
import assert from 'node:assert/strict';
import { ingest } from './charge24-stream-worker.mjs';
const now=1797320666000;
const row=(id,updatedAt=now,more={})=>({id,updatedAt,name:id,connectors:[],...more});
const frame=(...documents)=>({type:'next',payload:{data:{streamPoint:{documents}}}});
test('partial packets preserve other points and reject older updates',()=>{
 const cache=new Map();
 ingest(frame(row('1'),row('2')),cache,now);
 ingest(frame(row('1',now-1,{name:'old'})),cache,now);
 assert.equal(cache.size,2);
 assert.equal(cache.get('1').row.name,'1');
});
test('deleted point blocks out-of-order resurrection',()=>{
 const cache=new Map();
 ingest(frame(row('1',now,{deleted:true})),cache,now);
 ingest(frame(row('1',now-1)),cache,now);
 assert.equal(cache.get('1').row.deleted,true);
});
test('stale and future records are excluded',()=>{
 const cache=new Map();
 ingest(frame(row('1',now-360001),row('2',now+30001),row('3')),cache,now);
 assert.deepEqual([...cache.keys()],['3']);
 ingest(frame(),cache,now+360001);
 assert.equal(cache.size,0);
});
test('GraphQL errors and malformed packets reject',()=>{
 assert.throws(()=>ingest({type:'next',payload:{errors:[{}]}},new Map(),now));
 assert.throws(()=>ingest({type:'next'},new Map(),now));
});
