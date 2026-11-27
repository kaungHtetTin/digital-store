import {useCallback,useEffect,useRef,useState} from 'react';
import {api,Row} from './lib';

export function useQueryResource(path:string|null,retainOnRefresh=false){
 const current=useRef(path),sequence=useRef(0),mounted=useRef(true);
 current.current=path;
 const [state,setState]=useState<{path:string|null,data:Row|null,error:string,loading:boolean}>({path:null,data:null,error:'',loading:false});
 const reload=useCallback(async()=>{
  if(!path||!mounted.current||current.current!==path)return;
  const request=++sequence.current;
  setState(previous=>({path,data:retainOnRefresh&&previous.path===path?previous.data:null,error:'',loading:true}));
  try{
   const data=await api(path);
   if(mounted.current&&request===sequence.current&&current.current===path)setState({path,data,error:'',loading:false});
   return data;
  }catch(reason){
   if(mounted.current&&request===sequence.current&&current.current===path){
    setState({path,data:null,error:(reason as Error).message,loading:false});
    throw reason;
   }
  }
 },[path,retainOnRefresh]);
 useEffect(()=>{mounted.current=true;reload().catch(()=>{});return()=>{mounted.current=false;sequence.current++}},[reload]);
 const updateData=useCallback((update:(data:Row)=>Row)=>{
  if(!mounted.current||current.current!==path)return;
  setState(previous=>previous.path===path&&previous.data?{...previous,data:update(previous.data)}:previous);
 },[path]);
 const matches=state.path===path,loading=Boolean(path)&&(!matches||state.loading);
 return {data:matches&&(!loading||retainOnRefresh)?state.data:null,error:matches?state.error:'',loading,reload,updateData};
}
