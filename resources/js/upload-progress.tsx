import React from 'react';
import {useApp} from './lib';

export function UploadProgress({value}:{value:number|null|undefined}){
 const {t}=useApp();
 if(value===undefined)return null;
 return <div className="upload-progress"><progress max={100} value={value??undefined} aria-label={t('Upload progress')}/><small role="status" aria-live="polite">{t(value===100?'Upload complete. Waiting for server confirmation…':value===null?'Uploading…':'Uploading… {percent}%',{percent:value??0})}</small></div>;
}
