import http from 'node:http';
import {Readable,Transform,PassThrough} from 'node:stream';
import {pipeline} from 'node:stream/promises';
import {createGzip,gzipSync} from 'node:zlib';

const records=new Map(),limit=8*1024*1024,large=32*1024*1024;
const listen=server=>new Promise(resolve=>server.listen(0,'127.0.0.1',()=>resolve(server.address().port)));
const json=(response,body)=>{response.setHeader('Content-Type','application/json');response.end(JSON.stringify(body))};
const target=http.createServer((request,response)=>{
 const token=new URL(request.url,'http://fixture').pathname.split('/').at(-1),record=records.get(token);
 if(record){record.targetRequests++;record.targetSawBuyerKey=!!request.headers['x-buyer-key']}
 request.resume();json(response,{success:true,orders:[]});
});
const targetPort=await listen(target);
const server=http.createServer(async(request,response)=>{
 const url=new URL(request.url,'http://fixture');
 if(url.pathname.startsWith('/stats/')){json(response,records.get(url.pathname.split('/').at(-1))??{});return}
 const [,mode,token]=url.pathname.split('/'),endpoint=url.pathname.split('/').at(-1);
 const previous=records.get(token),record={requests:(previous?.requests??0)+1,wireBytes:0,decodedProduced:0,targetRequests:previous?.targetRequests??0,targetSawBuyerKey:previous?.targetSawBuyerKey??false,finished:false,closed:false};records.set(token,record);
 request.resume();response.on('finish',()=>record.finished=true);response.on('close',()=>record.closed=true);
 if(mode==='redirect'){response.writeHead(302,{Location:'http://127.0.0.1:'+targetPort+'/target/'+token});response.end();return}
 let body=endpoint==='products'?{success:true,walletCurrency:'VND',products:[{productId:'transport-product',name:'Transport product',productType:'account',price:{amount:50000,currency:'VND'},availability:{available:5},promotions:[]}]}:endpoint==='orders'?{success:true,orders:[]}:endpoint==='purchase'?{success:true,order:{orderCode:'TRANSPORT-'+token.slice(0,8),status:'completed'},payment:{amount:50000,currency:'VND'},delivery:{accounts:[{user:'fixture@example.invalid',password:'TRANSPORT-PRIVATE-CREDENTIAL'}]}}:{success:true,walletCurrency:'VND',balance:12345,privateEcho:'PRIVATE-UPSTREAM-ECHO'};
 if(mode==='normal'){json(response,body);return}
 if(mode==='gzip-small'){const encoded=gzipSync(Buffer.from(JSON.stringify(body)));response.writeHead(200,{'Content-Type':'application/json','Content-Encoding':'gzip','Content-Length':String(encoded.length)});record.wireBytes=encoded.length;response.end(encoded);return}
 const size=mode==='exact'?limit:large,prefix=Buffer.from(JSON.stringify(body).slice(0,-1)+',"padding":"'),suffix=Buffer.from('"}');
 const headers={'Content-Type':'application/json'};
 if(mode==='header'||mode==='exact')headers['Content-Length']=String(size);
 if(mode==='gzip')headers['Content-Encoding']='gzip';
 if(mode==='rate-limit'){headers['Retry-After']='120';response.writeHead(429,headers)}else response.writeHead(200,headers);
 const chunk=Buffer.alloc(65536,32);
 async function* content(){record.decodedProduced+=prefix.length;yield prefix;let remaining=size-prefix.length-suffix.length;while(remaining>0){const next=chunk.subarray(0,Math.min(chunk.length,remaining));remaining-=next.length;record.decodedProduced+=next.length;yield next}record.decodedProduced+=suffix.length;yield suffix}
 const counter=new Transform({transform(chunk,encoding,callback){record.wireBytes+=chunk.length;callback(null,chunk)}});
 try{await pipeline(Readable.from(content()),mode==='gzip'?createGzip():new PassThrough(),counter,response)}catch{record.closed=true}
});
const port=await listen(server);
process.stdout.write(JSON.stringify({port,targetPort})+'\n');
const stop=()=>{server.close();target.close();server.closeAllConnections();target.closeAllConnections()};
process.on('SIGTERM',stop);process.on('SIGINT',stop);
