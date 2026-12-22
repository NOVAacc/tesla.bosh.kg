/* Shared, dependency-free business-map geometry for Web and Capacitor. */
(function(root){
 'use strict';
 const icons=Object.freeze({
  'ev-service':'M14.7 6.3a5 5 0 0 0-6.5 6.5l-5.1 5.1a2 2 0 0 0 2.8 2.8l5.1-5.1a5 5 0 0 0 6.5-6.5l-3 3-2.8-2.8 3-3Z',
  'parts':'M12 2v3m0 14v3M2 12h3m14 0h3M5 5l2 2m10 10 2 2M19 5l-2 2M7 17l-2 2M12 5a7 7 0 1 0 0 14 7 7 0 0 0 0-14Zm0 4a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z',
  'tire-service':'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm0 6a4 4 0 1 0 0 8 4 4 0 0 0 0-8Zm0-6v6m0 8v6M2 12h6m8 0h6',
  'software':'M5 4h14v12H5ZM2 20l3-4m17 4-3-4M2 20h20M9 9l-2 2 2 2m6-4 2 2-2 2',
  'charging-accessories':'M9 3v5m6-5v5M7 8h10v3a5 5 0 0 1-10 0V8Zm5 8v5',
  'dealership':'M3 17v-6l3-6h12l3 6v6H3Zm0-6h18M5 17v3m14-3v3M7 14h1m8 0h1'
 });
 const layerOf=category=>['charging-accessories','dealership'].includes(category)?'shops':'services';
 // Assign neighboring projected points to a stable, fixed representative.
 // Spatial hashing avoids pairwise scans for dense cities.
 function cluster(points,radius){
  const cells=new Map(),groups=[];
  const key=(x,y)=>x+':'+y;
  for(const point of points){
   const x=Math.floor(point.x/radius),y=Math.floor(point.y/radius);
   let best=null,distance=radius*radius;
   for(let dx=-1;dx<=1;dx++)for(let dy=-1;dy<=1;dy++){
    const candidates=cells.get(key(x+dx,y+dy))||[];
    for(const group of candidates){
     const d=(point.x-group.x)**2+(point.y-group.y)**2;
     if(d<distance){distance=d;best=group;}
    }
   }
   if(best)best.items.push(point.item);
   else{
    const group={x:point.x,y:point.y,items:[point.item]};
    groups.push(group);
    const cell=key(x,y);
    if(!cells.has(cell))cells.set(cell,[]);
    cells.get(cell).push(group);
   }
  }
  return groups;
 }
 function visibleLabels(rects,obstacles=[]){
  // Grid of occupied rectangles, including every business icon.
  const cells=new Map(),size=96;
  function bins(rect){
   const keys=[];
   for(let x=Math.floor(rect.left/size);x<=Math.floor(rect.right/size);x++)
    for(let y=Math.floor(rect.top/size);y<=Math.floor(rect.bottom/size);y++)keys.push(x+':'+y);
   return keys;
  }
  function insert(rect){for(const key of bins(rect)){if(!cells.has(key))cells.set(key,[]);cells.get(key).push(rect)}}
  const intersects=(a,b)=>a.left<b.right&&a.right>b.left&&a.top<b.bottom&&a.bottom>b.top;
  for(const rect of obstacles)insert(rect);
  const accepted=new Set();
  for(const rect of rects){
   if(bins(rect).some(key=>(cells.get(key)||[]).some(other=>intersects(rect,other))))continue;
   accepted.add(rect.id);insert(rect);
  }
  return accepted;
 }
 root.BoshBusinessMap=Object.freeze({icons,layerOf,cluster,visibleLabels});
})(globalThis);
