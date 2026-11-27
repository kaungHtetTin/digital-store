import React from 'react';
import {useApp} from './lib';
import {LanguageToggle} from './language-toggle';

export function GuestLanguage(){
 const {boot,t,changeGuestLanguage,languageBusy,notify}=useApp();
 if(boot.user)return null;
 return <div className="language-picker"><span>{t('Language')}</span><LanguageToggle label={t('Guest language')} locale={boot.locale??'en'} busy={languageBusy} onChange={locale=>changeGuestLanguage(locale).catch((error:Error)=>notify(error.message,'error'))}/></div>;
}
