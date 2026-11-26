import React from 'react';
import {Field,Row,Tr} from './lib';

export function ProductTranslations({value,onChange}:{value:Row|null|undefined,onChange:(value:Row|null)=>void}){
 const translated=value?.my??{};
 const update=(key:string,text:string)=>onChange({my:{...translated,[key]:text}});
 return <section className="product-translations"><h3><Tr>Myanmar product content</Tr></h3><p className="muted"><Tr>Blank translations use the default English content. Duration labels do not change billing terms.</Tr></p>
  <Field name="translations.my.name" label="Myanmar product name"><input lang="my" maxLength={150} value={translated.name??''} onChange={event=>update('name',event.target.value)}/></Field>
  <Field name="translations.my.description" label="Myanmar description"><textarea lang="my" rows={4} maxLength={10000} value={translated.description??''} onChange={event=>update('description',event.target.value)}/></Field>
  <Field name="translations.my.duration" label="Myanmar duration label"><input lang="my" maxLength={50} value={translated.duration??''} onChange={event=>update('duration',event.target.value)}/></Field>
  <button type="button" className="text-button" onClick={()=>onChange(null)}><Tr>Clear Myanmar content</Tr></button><p className="muted"><Tr>Save the product to apply translation changes.</Tr></p>
 </section>;
}
