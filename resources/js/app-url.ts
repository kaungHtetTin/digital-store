export const appBasePath=(document.querySelector<HTMLMetaElement>('meta[name="app-base-path"]')?.content??'').replace(/\/$/,'');
export const appUrl=(path:string)=>appBasePath+'/'+path.replace(/^\//,'');
