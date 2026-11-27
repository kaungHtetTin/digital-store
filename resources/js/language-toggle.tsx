import React from 'react';

export function LanguageToggle({locale,onChange,label,disabled=false,busy=false}:{locale:string,onChange:(locale:string)=>void,label:string,disabled?:boolean,busy?:boolean}){
 const isMyanmar=locale==='my';
 return <button type="button" role="switch" className="language-toggle" aria-label={label} aria-checked={isMyanmar} aria-busy={busy} disabled={disabled||busy} onClick={()=>onChange(isMyanmar?'en':'my')}><span lang="en" aria-hidden="true">English</span><span lang="my" aria-hidden="true">မြန်မာ</span></button>;
}
