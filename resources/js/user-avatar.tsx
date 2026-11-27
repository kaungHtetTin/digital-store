import React,{useState} from 'react';
import {Row} from './lib';

export function UserAvatar({user,className=''}:{user:Row,className?:string}){
 const [failedUrl,setFailedUrl]=useState<string|null>(null);
 const url=typeof user.avatar_url==='string'&&user.avatar_url!==failedUrl?user.avatar_url:null;
 return <span className={'avatar '+className} aria-hidden="true">{url?<img src={url} alt="" referrerPolicy="no-referrer" onError={()=>setFailedUrl(url)}/>:Array.from(String(user.name||'?'))[0].toUpperCase()}</span>;
}
