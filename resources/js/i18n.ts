let my:Record<string,string>|null=null;
let languageLoading:Promise<void>|null=null;

export async function ensureLanguage(locale:string):Promise<void>{
 if(locale!=='my'||my)return;
 languageLoading??=import('./my-translations').then(module=>{my=module.default}).catch(()=>{languageLoading=null;throw new Error('Unable to load this language. Reconnect and try again.')});
 await languageLoading;
}

export const translate=(text:string,locale='en',values:Record<string,string|number>={})=>{
 const template=locale==='my'&&my&&Object.prototype.hasOwnProperty.call(my,text)?my[text]:text;
 return template.replace(/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g,(token,key:string)=>Object.prototype.hasOwnProperty.call(values,key)?String(values[key]):token);
};
