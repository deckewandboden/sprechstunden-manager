'use strict';
const {PNG}=require('pngjs');
function pixelDifference(reference,actual){
 const a=PNG.sync.read(reference),b=PNG.sync.read(actual);
 if(a.width!==b.width||a.height!==b.height)return {status:'DIFFERENT_SIZE',reference:[a.width,a.height],actual:[b.width,b.height]};
 let changed=0,absolute=0;const bands=Array(10).fill(0);
 for(let i=0;i<a.data.length;i+=4){
   let different=false;for(let j=0;j<4;j++){const v=Math.abs(a.data[i+j]-b.data[i+j]);different||=v!==0;absolute+=v;}
   if(different){changed++;bands[Math.min(9,Math.floor(Math.floor(i/4/a.width)*10/a.height))]++;}
 }
 return {status:changed?'DIFFERENT':'IDENTICAL',pixels:a.width*a.height,changed,percent:Math.round(changed/(a.width*a.height)*10000)/100,meanAbsoluteChannelDifference:Math.round(absolute/a.data.length*1000)/1000,bands};
}
module.exports=pixelDifference;
