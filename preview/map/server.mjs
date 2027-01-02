import http from 'node:http';
import fs from 'node:fs';
import {groupSites,normalizeAll} from '../../spark.mjs';

const file=new URL('./kg.pmtiles',import.meta.url);
const html=fs.readFileSync(new URL('./index.html',import.meta.url));
const rows=JSON.parse(fs.readFileSync(new URL('../../data/spark-snapshot.json',import.meta.url)));
const sites=JSON.stringify({type:'FeatureCollection',features:groupSites(normalizeAll(rows))
 .filter(s=>Number.isFinite(+s.lng)&&Number.isFinite(+s.lat))
 .map(s=>({type:'Feature',properties:{name:s.name},geometry:{type:'Point',coordinates:[+s.lng,+s.lat]}}))});

export function serve(req,res){
 const path=req.url.split('?')[0];
 if(!['GET','HEAD'].includes(req.method))return res.writeHead(405).end();
 if(path==='/')return res.writeHead(200,{'Content-Type':'text/html; charset=utf-8'}).end(html);
 if(path==='/sites.json')return res.writeHead(200,{'Content-Type':'application/json'}).end(sites);
 if(path!=='/kg.pmtiles'||!fs.existsSync(file))return res.writeHead(404).end();
 const {size,mtimeMs}=fs.statSync(file);
 const headers={'Content-Type':'application/octet-stream','Accept-Ranges':'bytes','ETag':'"'+size+'-'+Math.floor(mtimeMs)+'"'};
 if(req.method==='HEAD')return res.writeHead(200,{...headers,'Content-Length':size}).end();
 const match=/^bytes=(\d+)-(\d*)$/.exec(req.headers.range||'');
 const start=Number(match?.[1]),end=Math.min(Number(match?.[2]||size-1),size-1);
 if(!match||start>end||start>=size)return res.writeHead(416,{'Content-Range':'bytes */'+size}).end();
 res.writeHead(206,{...headers,'Content-Length':end-start+1,'Content-Range':'bytes '+start+'-'+end+'/'+size});
 const stream=fs.createReadStream(file,{start,end});
 res.once('close',()=>stream.destroy());
 stream.on('error',()=>res.destroy()).pipe(res);
}
http.createServer(serve).listen(8787,'127.0.0.1',()=>{
 console.log('http://127.0.0.1:8787/'+(fs.existsSync(file)?'':'?demo'));
});
