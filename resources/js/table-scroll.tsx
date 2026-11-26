import React,{useId,useLayoutEffect,useRef,useState} from 'react';
import {useApp} from './lib';

export function TableScroll({label,children}:{label:string,children:React.ReactNode}){
 const {t}=useApp(),root=useRef<HTMLDivElement>(null),hint=useId(),[overflow,setOverflow]=useState(false);
 useLayoutEffect(()=>{
  const element=root.current;if(!element)return;
  const measure=()=>setOverflow(element.scrollWidth>element.clientWidth+1);
  measure();const observer=new ResizeObserver(measure);observer.observe(element);
  const table=element.querySelector('table');if(table)observer.observe(table);
  return()=>observer.disconnect();
 },[children]);
 return <div ref={root} className="table-scroll" role="region" aria-label={t(label)} aria-describedby={overflow?hint:undefined} tabIndex={overflow?0:undefined}>
  {overflow&&<span id={hint} className="sr-only">{t('Use the left and right arrow keys to scroll through all columns.')}</span>}{children}
 </div>;
}
