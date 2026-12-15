// Use only a server endpoint and credentials explicitly provisioned by Charge24.
// Node >=22. No browser session tokens, challenge handling or token renewal.
import { mkdir, writeFile, rename, unlink } from 'node:fs/promises';
import { join } from 'node:path';
import { homedir } from 'node:os';
import { randomUUID } from 'node:crypto';
const env=process.env;
const query=`subscription onStream($headers: PointInputHeaders) {
 streamPoint(headers:$headers) {
  documents { id name status isOpen lat lng deleted updatedAt
   locationGroup { id name address data { latitude longitude } }
   data { latitude longitude address tariffPower tariffPrice countryCode }
   connectors { connectorId status data { name percentage } }
  } checkpoint { id updatedAt }
 }
}`;
const rows=new Map();
const ttl=360000;
export function ingest(frame, records=rows, now=Date.now()){
 if(frame?.type!=='next'||frame.payload?.errors?.length)throw Error('Stream data rejected');
 const docs=frame.payload?.data?.streamPoint?.documents;
 if(!Array.isArray(docs))throw Error('Invalid stream payload');
 for(const row of docs){
  if(typeof row?.id!=='string'||!row.id||!Number.isFinite(row.updatedAt)||row.updatedAt>now+30000)continue;
  if(row.deleted!==true&&(!Array.isArray(row.connectors)||typeof row.name!=='string'))continue;
  if((records.get(row.id)?.row.updatedAt??-1)>=row.updatedAt)continue;
  records.set(row.id,{row,observedAt:now});
 }
 for(const [id,record] of records)if(now-record.observedAt>ttl||now-record.row.updatedAt>ttl)records.delete(id);
 return [...records.values()];
}
async function run(){
 if(env.CHARGE24_STREAM_ENABLED!=='1')throw Error('Stream not enabled');
 const url=new URL(env.CHARGE24_STREAM_URL||'');
 if(url.protocol!=='wss:'||url.username||url.password||url.hash||url.search)throw Error('Invalid approved stream URL');
 const authorization=env.CHARGE24_STREAM_AUTHORIZATION;
 if(!authorization||/[\x00-\x1f\x7f]/.test(authorization))throw Error('Operator-issued authorization required');
 const values=(env.CHARGE24_STREAM_BOUNDS||'').split(',').map(v=>v.trim());
 if(values.length!==4||values.some(v=>!v||!Number.isFinite(Number(v))))throw Error('Approved bounds required');
 const [minLat,maxLat,minLng,maxLng]=values.map(Number);
 if(minLat < -90||maxLat>90||minLng < -180||maxLng>180||minLat>=maxLat||minLng>=maxLng)throw Error('Invalid bounds');
 const dir=join(homedir(),'.tesla-station-cache');
 await mkdir(dir,{recursive:true,mode:0o700});
 const file=join(dir,'charge24-stream.json');
 const id=randomUUID();
 const socket=new WebSocket(url,'graphql-transport-ws');
 let acknowledged=false,failed=false,queue=Promise.resolve();
 const stop=()=>{failed=true;clearTimeout(timeout);process.exitCode=1;socket.close();};
 const timeout=setTimeout(stop,15000);
 async function persist(records){
  const tmp=file+'.'+randomUUID()+'.tmp';
  try{await writeFile(tmp,JSON.stringify({version:1,records}),{mode:0o600,flag:'wx'});await rename(tmp,file);}
  finally{await unlink(tmp).catch(()=>{});}
 }
 socket.addEventListener('open',()=>socket.send(JSON.stringify({type:'connection_init'})));
 socket.addEventListener('message',event=>{
  queue=queue.then(async()=>{
   if(failed)return;
   const frame=JSON.parse(typeof event.data==='string'?event.data:await event.data.text());
   if(frame.type==='ping'){socket.send(JSON.stringify({type:'pong',payload:frame.payload}));return;}
   if(frame.type==='connection_ack'&&!acknowledged){
    acknowledged=true;clearTimeout(timeout);
    socket.send(JSON.stringify({id,type:'subscribe',payload:{query,variables:{headers:{Authorization:authorization,MinLatitude:values[0],MaxLatitude:values[1],MinLongitude:values[2],MaxLongitude:values[3]}}}}));
    return;
   }
   if(frame.id!==id)return;
   if(frame.type==='next'){await persist(ingest(frame));return;}
   if(frame.type==='error'||frame.type==='complete')throw Error('Subscription rejected or ended');
  }).catch(()=>{console.error('Charge24 stream stopped; verify approved access');stop();});
 });
 socket.addEventListener('error',()=>{console.error('Charge24 stream connection failed');stop();});
 socket.addEventListener('close',()=>{clearTimeout(timeout);process.exitCode=1;});
}
if(process.argv[1]&&import.meta.url===new URL('file:'+process.argv[1]).href){
 run().catch(()=>{console.error('Charge24 stream configuration or connection failed');process.exitCode=1;});
}
