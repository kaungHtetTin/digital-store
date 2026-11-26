export function uploadRequest(url:string,method:string,body:FormData,headers:Record<string,string>,progress:(value:number|null)=>void):Promise<Response>{
 return new Promise((resolve,reject)=>{
  const request=new XMLHttpRequest();
  request.open(method,url);request.withCredentials=true;
  Object.entries(headers).forEach(([name,value])=>request.setRequestHeader(name,value));
  request.upload.onprogress=event=>progress(event.lengthComputable&&event.total>0?Math.min(100,Math.floor(event.loaded/event.total*100)):null);
  request.upload.onload=()=>progress(100);
  request.onerror=()=>reject(new Error('The upload could not be confirmed. Reconnect and retry the same request.'));
  request.onabort=()=>reject(new Error('The upload was interrupted. Check its history before starting another request.'));
  request.ontimeout=()=>reject(new Error('The upload timed out. Check its history before starting another request.'));
  request.onload=()=>{
   if(!request.status){reject(new Error('The upload could not be confirmed. Reconnect and retry the same request.'));return}
   resolve(new Response([204,205,304].includes(request.status)?null:request.responseText,{status:request.status}));
  };
  progress(0);request.send(body);
 });
}
