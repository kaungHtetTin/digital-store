import React,{useEffect,useRef,useState} from 'react';
import {UploadCloud} from 'lucide-react';
import {Action,api,Field,FormValidation,Tr,useApp} from './lib';
import {UploadProgress} from './upload-progress';

export function ImageUpload({endpoint,label,url,onComplete,showSavedPreview=true}:{endpoint:string,label:string,url?:string|null,showSavedPreview?:boolean,onComplete:(url:string|null)=>Promise<any>}){
 const [file,setFile]=useState<File|null>(null),[fileError,setFileError]=useState(''),[preview,setPreview]=useState<string|null>(null),[busy,setBusy]=useState(false),input=useRef<HTMLInputElement>(null),{notify,t}=useApp();
 const [upload,setUpload]=useState<number|null|undefined>(undefined),active=useRef(true),scope=useRef(endpoint);
 scope.current=endpoint;
 useEffect(()=>{active.current=true;return()=>{active.current=false}},[]);
 useEffect(()=>{setFile(null);setFileError('');setUpload(undefined);setBusy(false);if(input.current)input.current.value=''},[endpoint]);
 useEffect(()=>{if(!file){setPreview(null);return}const objectUrl=URL.createObjectURL(file);setPreview(objectUrl);return()=>URL.revokeObjectURL(objectUrl)},[file]);
 const clear=()=>{setFile(null);setFileError('');if(input.current)input.current.value=''};
 const choose=(selected:File|null)=>{if(selected&&(selected.size>5*1024*1024||!['image/png','image/jpeg','image/webp'].includes(selected.type))){clear();setFileError('Choose a JPEG, PNG or WebP image up to 5 MB.');notify('Choose a JPEG, PNG or WebP image up to 5 MB.','error');return}setFileError('');setFile(selected)};
 const save=async(method:string)=>{setBusy(true);try{let body:FormData|undefined;if(method==='POST'){if(!file)return;body=new FormData();body.append('image',file)}const result=await api(endpoint,method,body,body?{onUploadProgress:value=>{if(active.current&&scope.current===endpoint)setUpload(value)}}:{});if(method==='DELETE'&&result?.url!==null)throw new Error('The server did not confirm image removal. Review the saved image before trying again.');if(method==='POST'&&typeof result?.url!=='string')throw new Error('The server did not confirm the image upload. Review the saved image before trying again.');if(!active.current||scope.current!==endpoint)return;clear();setUpload(undefined);notify(method==='DELETE'?'Saved image removed.':'Image saved securely.');try{await onComplete(result.url??null)}catch{throw new Error('Image change confirmed, but records could not refresh. Review the saved image before making another change.')}}catch(error){if(active.current&&scope.current===endpoint)throw error}finally{if(active.current&&scope.current===endpoint){setBusy(false);setUpload(undefined)}}};
 return <FormValidation key={endpoint}><div className="asset-upload"><Field name="image" label={label} error={fileError||undefined}><input ref={input} type="file" accept="image/png,image/jpeg,image/webp" disabled={busy} onChange={e=>choose(e.target.files?.[0]??null)}/></Field>
  {(preview||(url&&showSavedPreview))&&<figure className="asset-preview-frame"><img src={preview||url!} className="asset-preview" alt={preview?t('Selected image preview'):t(label)}/><figcaption><Tr>{preview?'Preview: upload to save': 'Saved image'}</Tr></figcaption></figure>}
  <UploadProgress value={upload}/><div className="card-actions"><Action className="button secondary small" disabled={!file||busy} onClick={()=>save('POST')}><UploadCloud size={16}/><Tr>Upload image</Tr></Action>{file&&<button type="button" className="text-button" disabled={busy} onClick={clear}><Tr>Discard selection</Tr></button>}{url&&<Action className="text-button danger-text" disabled={busy} onClick={()=>save('DELETE')}><Tr>Remove saved image</Tr></Action>}</div><small><Tr>JPEG, PNG or WebP. Up to 5 MB. Images are validated and re-encoded.</Tr></small>
 </div></FormValidation>
}

